<?php

namespace Tests\Feature;

use App\Integrations\Moodle\MoodleCampusCatalogSyncService;
use App\Integrations\Moodle\MoodleClient;
use App\Integrations\Moodle\MoodleOutboxService;
use App\Jobs\ProcessMoodleSyncOutboxJob;
use App\Models\MoodleOfferingMapping;
use App\Models\MoodleSyncOutbox;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Modules\Campus\Models\Course;
use Modules\Campus\Models\CourseOffering;
use Modules\Campus\Models\CourseOfferingLecturer;
use Modules\Campus\Models\CoursePrerequisite;
use Modules\Campus\Models\Faculty;
use Modules\Campus\Models\Lecturer;
use Modules\Campus\Models\StudyProgram;
use Modules\Core\Models\AcademicPeriod;
use Modules\Core\Models\AcademicYear;
use Modules\Core\Models\Organization;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoodleCampusCatalogSyncServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('moodle.enabled', true);
    }

    public function test_course_template_mapping_uses_canonical_idnumber(): void
    {
        $ctx = $this->seedCatalogue();
        $course = $ctx['course'];

        $mapping = app(MoodleCampusCatalogSyncService::class)->syncCourseTemplate($course);

        $this->assertSame(MoodleOfferingMapping::KIND_TEMPLATE, $mapping->kind);
        $this->assertSame("fos_template_{$course->tenant_id}_{$course->id}", $mapping->idnumber);
        $this->assertSame((int) $course->id, (int) $mapping->course_id);
        $this->assertNull($mapping->course_offering_id);

        $this->assertSame(1, MoodleSyncOutbox::query()
            ->where('dedupe_key', "campus:template:{$course->tenant_id}:{$course->id}")
            ->count());
    }

    public function test_offering_mapping_uses_fos_offering_idnumber_and_links_template(): void
    {
        $ctx = $this->seedCatalogue();

        $mapping = app(MoodleCampusCatalogSyncService::class)->syncCourseOffering($ctx['offering']);

        $this->assertSame(MoodleOfferingMapping::KIND_OFFERING, $mapping->kind);
        $this->assertSame("fos_offering_{$ctx['offering']->id}", $mapping->idnumber);

        $outbox = MoodleSyncOutbox::query()
            ->where('dedupe_key', "campus:offering:{$ctx['offering']->id}")
            ->first();

        $this->assertNotNull($outbox);
        $payload = $outbox->payload;
        $this->assertSame(
            "fos_template_{$ctx['tenant']->id}_{$ctx['course']->id}",
            $payload['template_idnumber'],
        );
        $this->assertSame($ctx['offering']->class_code, $payload['class_code']);
    }

    public function test_offering_payload_includes_prerequisite_restrictions(): void
    {
        $ctx = $this->seedCatalogue();

        $prereqCourse = Course::query()->create([
            'tenant_id' => $ctx['tenant']->id,
            'study_program_id' => $ctx['program']->id,
            'code' => 'PRE-101',
            'name' => 'Prereq 101',
            'credits' => 3,
            'semester_level' => 1,
            'is_active' => true,
        ]);

        CoursePrerequisite::query()->create([
            'tenant_id' => $ctx['tenant']->id,
            'course_id' => $ctx['course']->id,
            'prerequisite_course_id' => $prereqCourse->id,
            'min_grade' => 70.00,
            'is_strict' => true,
        ]);

        app(MoodleCampusCatalogSyncService::class)->syncCourseOffering($ctx['offering']);

        $outbox = MoodleSyncOutbox::query()
            ->where('dedupe_key', "campus:offering:{$ctx['offering']->id}")
            ->first();

        $restrictions = $outbox->payload['restrictions'] ?? [];
        $this->assertCount(1, $restrictions);
        $this->assertSame(
            "fos_template_{$ctx['tenant']->id}_{$prereqCourse->id}",
            $restrictions[0]['prerequisite_idnumber'],
        );
        $this->assertEqualsWithDelta(70.0, (float) $restrictions[0]['min_grade'], 0.01);
        $this->assertTrue($restrictions[0]['is_strict']);
    }

    public function test_sync_is_idempotent_via_unique_idnumber(): void
    {
        $ctx = $this->seedCatalogue();
        $svc = app(MoodleCampusCatalogSyncService::class);

        $svc->syncCourseTemplate($ctx['course']);
        $svc->syncCourseTemplate($ctx['course']);
        $svc->syncCourseOffering($ctx['offering']);
        $svc->syncCourseOffering($ctx['offering']);

        $this->assertSame(1, MoodleOfferingMapping::query()
            ->where('idnumber', "fos_template_{$ctx['tenant']->id}_{$ctx['course']->id}")
            ->count());
        $this->assertSame(1, MoodleOfferingMapping::query()
            ->where('idnumber', "fos_offering_{$ctx['offering']->id}")
            ->count());
    }

    public function test_offering_worker_rejects_foreign_period_before_sync_and_preserves_no_period_fallback(): void
    {
        config()->set('moodle.enabled', false);
        $active = $this->seedCatalogue();
        $other = $this->seedCatalogue();
        $offering = $active['offering'];
        $offering->forceFill(['academic_period_id' => $other['offering']->academic_period_id])->saveQuietly();

        $client = $this->createMock(MoodleClient::class);
        $calls = [];
        $client->expects($this->exactly(4))->method('call')->willReturnCallback(function (string $function, array $parameters) use (&$calls): array {
            $calls[] = [$function, $parameters];

            return match ($function) {
                'core_course_get_categories' => [['id' => 101]],
                'core_course_get_courses_by_field' => ['courses' => []],
                'core_course_create_courses' => [['id' => 201]],
                default => [],
            };
        });
        $this->instance(MoodleClient::class, $client);
        config(['moodle.enabled' => true, 'moodle.readonly' => false]);

        $queueOffering = fn (string $key): MoodleSyncOutbox => MoodleSyncOutbox::query()->create([
            'entity_type' => MoodleOutboxService::ENTITY_COURSE_OFFERING,
            'entity_id' => $offering->id,
            'tenant_id' => $active['tenant']->id,
            'action' => MoodleOutboxService::ACTION_UPSERT,
            'payload' => [],
            'dedupe_key' => $key,
            'status' => MoodleSyncOutbox::STATUS_PENDING,
        ]);

        $invalid = $queueOffering('offering-foreign-period');
        Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($invalid->id));

        $this->assertSame([], $calls);
        $this->assertSame(1, $invalid->fresh()->attempts);
        $this->assertStringContainsString('academic period outside its tenant', (string) $invalid->fresh()->last_error);

        $offering->forceFill(['academic_period_id' => null])->saveQuietly();
        $withoutPeriod = $queueOffering('offering-no-period');
        Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($withoutPeriod->id));

        $this->assertSame(MoodleSyncOutbox::STATUS_SYNCED, $withoutPeriod->fresh()->status);
        $this->assertSame([
            'core_course_get_categories',
            'core_course_update_categories',
            'core_course_get_courses_by_field',
            'core_course_create_courses',
        ], array_column($calls, 0));
        $this->assertSame(101, $calls[3][1]['courses'][0]['categoryid']);
    }

    public function test_lecturer_assignment_worker_rejects_foreign_records_before_moodle_calls(): void
    {
        config()->set('moodle.enabled', false);
        $active = $this->seedCatalogue();
        $other = $this->seedCatalogue();
        $localLecturer = Lecturer::query()->create([
            'tenant_id' => $active['tenant']->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $foreignLecturer = Lecturer::query()->create([
            'tenant_id' => $other['tenant']->id,
            'user_id' => User::factory()->create()->id,
        ]);

        $assignment = CourseOfferingLecturer::query()->create([
            'tenant_id' => $other['tenant']->id,
            'course_offering_id' => $other['offering']->id,
            'lecturer_id' => $foreignLecturer->id,
            'role' => 'primary',
        ]);
        $localAssignment = CourseOfferingLecturer::query()->create([
            'tenant_id' => $active['tenant']->id,
            'course_offering_id' => $active['offering']->id,
            'lecturer_id' => $foreignLecturer->id,
            'role' => 'primary',
        ]);

        $foreignCourseOffering = $active['offering']->replicate();
        $foreignCourseOffering->forceFill([
            'course_id' => $other['course']->id,
            'class_code' => 'FOREIGN-COURSE',
        ])->saveQuietly();

        $client = $this->createMock(MoodleClient::class);
        $client->expects($this->never())->method('call');
        $this->instance(MoodleClient::class, $client);
        config(['moodle.enabled' => true, 'moodle.readonly' => false]);

        $cases = [
            [$assignment->id, [], 'assignment outside its tenant'],
            [$localAssignment->id, [], 'lecturer outside its tenant'],
            [999999, ['course_offering_id' => $other['offering']->id, 'lecturer_id' => $localLecturer->id], 'offering outside its tenant'],
            [999999, ['course_offering_id' => $active['offering']->id, 'lecturer_id' => $foreignLecturer->id], 'lecturer outside its tenant'],
            [999999, ['course_offering_id' => $foreignCourseOffering->id, 'lecturer_id' => $localLecturer->id], 'offering course outside its tenant'],
        ];

        foreach ($cases as $index => [$assignmentId, $payload, $error]) {
            $outbox = MoodleSyncOutbox::query()->create([
                'entity_type' => MoodleOutboxService::ENTITY_LECTURER_ASSIGNMENT,
                'entity_id' => $assignmentId,
                'tenant_id' => $active['tenant']->id,
                'action' => MoodleOutboxService::ACTION_UNASSIGN,
                'payload' => ['tenant_id' => $active['tenant']->id] + $payload,
                'dedupe_key' => "lecturer-foreign-{$index}",
                'status' => MoodleSyncOutbox::STATUS_PENDING,
            ]);

            Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($outbox->id));

            $this->assertSame(1, $outbox->fresh()->attempts);
            $this->assertStringContainsString($error, (string) $outbox->fresh()->last_error);
        }
    }

    public static function lecturerAssignmentStates(): array
    {
        return ['existing' => [false], 'deleted' => [true]];
    }

    #[DataProvider('lecturerAssignmentStates')]
    public function test_local_lecturer_assignment_can_sync_with_or_without_existing_row(bool $deleted): void
    {
        config()->set('moodle.enabled', false);
        $active = $this->seedCatalogue();
        $lecturer = Lecturer::query()->create([
            'tenant_id' => $active['tenant']->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $assignment = CourseOfferingLecturer::query()->create([
            'tenant_id' => $active['tenant']->id,
            'course_offering_id' => $active['offering']->id,
            'lecturer_id' => $lecturer->id,
            'role' => 'primary',
        ]);
        if ($deleted) {
            $assignment->delete();
        }

        $client = $this->createMock(MoodleClient::class);
        $calls = [];
        $client->expects($this->exactly(4))->method('call')->willReturnCallback(function (string $function, array $parameters) use (&$calls): array {
            $calls[] = [$function, $parameters];

            return match ($function) {
                'core_user_get_users_by_field' => [['id' => 101]],
                'core_course_get_courses_by_field' => ['courses' => [['id' => 201]]],
                default => [],
            };
        });
        $this->instance(MoodleClient::class, $client);
        config(['moodle.enabled' => true, 'moodle.readonly' => false, 'moodle.cohort_sync_enabled' => false]);

        $outbox = MoodleSyncOutbox::query()->create([
            'entity_type' => MoodleOutboxService::ENTITY_LECTURER_ASSIGNMENT,
            'entity_id' => $assignment->id,
            'tenant_id' => $active['tenant']->id,
            'action' => $deleted ? MoodleOutboxService::ACTION_UNASSIGN : MoodleOutboxService::ACTION_ASSIGN,
            'payload' => [
                'tenant_id' => $active['tenant']->id,
                'course_offering_id' => $active['offering']->id,
                'lecturer_id' => $lecturer->id,
            ],
            'dedupe_key' => 'lecturer-local',
            'status' => MoodleSyncOutbox::STATUS_PENDING,
        ]);

        Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($outbox->id));

        $this->assertSame(MoodleSyncOutbox::STATUS_SYNCED, $outbox->fresh()->status);
        $this->assertSame($deleted ? 'enrol_manual_unenrol_users' : 'enrol_manual_enrol_users', $calls[3][0]);
        $this->assertSame(101, $calls[3][1]['enrolments'][0]['userid']);
        $this->assertSame(201, $calls[3][1]['enrolments'][0]['courseid']);
    }

    protected function seedCatalogue(): array
    {
        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => 'campus-sync-test'],
            ['name' => 'Campus Sync', 'included_modules' => ['core', 'campus']],
        );

        $rand = Str::random(4);

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => "cs-{$rand}",
            'name' => 'Campus Sync Tenant',
            'subscription_plan_id' => $plan->id,
        ]);

        $org = Organization::create([
            'tenant_id' => $tenant->id,
            'code' => "cs-org-{$rand}",
            'name' => 'Campus Org',
        ]);

        $year = AcademicYear::create([
            'tenant_id' => $tenant->id,
            'code' => "cy-{$rand}",
            'name' => 'Year',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'is_active' => true,
        ]);

        $period = AcademicPeriod::create([
            'tenant_id' => $tenant->id,
            'academic_year_id' => $year->id,
            'code' => "cp-{$rand}",
            'name' => 'Period',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonths(5)->toDateString(),
            'is_active' => true,
        ]);

        $faculty = Faculty::create([
            'tenant_id' => $tenant->id,
            'organization_id' => $org->id,
            'code' => "fac-{$rand}",
            'name' => 'Faculty',
        ]);

        $program = StudyProgram::create([
            'tenant_id' => $tenant->id,
            'faculty_id' => $faculty->id,
            'code' => "prog-{$rand}",
            'name' => 'Program',
            'degree_level' => 's1',
        ]);

        $course = Course::query()->create([
            'tenant_id' => $tenant->id,
            'study_program_id' => $program->id,
            'code' => "CRS-{$rand}",
            'name' => 'Calculus I',
            'credits' => 3,
            'semester_level' => 1,
            'is_active' => true,
        ]);

        $offering = CourseOffering::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $org->id,
            'course_id' => $course->id,
            'academic_period_id' => $period->id,
            'class_code' => "A-{$rand}",
            'capacity' => 30,
            'delivery_mode' => 'offline',
            'status' => 'active',
        ]);

        return compact('tenant', 'org', 'period', 'program', 'course', 'offering');
    }
}
