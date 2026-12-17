<?php

namespace Tests\Queue;

use App\Integrations\Moodle\MoodleClient;
use App\Integrations\Moodle\MoodleSyncRetry;
use App\Integrations\Moodle\MoodleSyncService;
use App\Jobs\ProcessMoodleSyncOutboxJob;
use App\Models\MoodleSyncOutbox;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Modules\Campus\Models\Course;
use Modules\Campus\Models\Faculty;
use Modules\Campus\Models\StudyProgram;
use RuntimeException;
use Tests\Concerns\CreatesTenantForTests;
use Tests\TestCase;

class MoodleOutboxAtomicClaimTest extends TestCase
{
    use CreatesTenantForTests;
    use LazilyRefreshDatabase;

    public function test_try_claim_only_allows_one_worker(): void
    {
        ['tenant' => $tenant] = $this->makeTenantContext();

        $row = MoodleSyncOutbox::query()->create([
            'entity_type' => 'user',
            'entity_id' => 1,
            'tenant_id' => $tenant->id,
            'action' => 'upsert',
            'payload' => ['id' => 1],
            'dedupe_key' => 'claim-test-1',
            'status' => MoodleSyncOutbox::STATUS_PENDING,
        ]);

        $first = MoodleSyncOutbox::tryClaim($row->id);
        $second = MoodleSyncOutbox::tryClaim($row->id);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(MoodleSyncOutbox::STATUS_PROCESSING, $first->fresh()->status);
    }

    public function test_sweeper_resets_stale_processing_rows(): void
    {
        ['tenant' => $tenant] = $this->makeTenantContext();

        $row = MoodleSyncOutbox::query()->create([
            'entity_type' => 'user',
            'entity_id' => 2,
            'tenant_id' => $tenant->id,
            'action' => 'upsert',
            'payload' => ['id' => 2],
            'dedupe_key' => 'claim-test-2',
            'status' => MoodleSyncOutbox::STATUS_PROCESSING,
        ]);

        $row->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        $this->artisan('fos:moodle:sweep-stale-processing', ['--minutes' => 30])
            ->assertSuccessful();

        $this->assertSame(MoodleSyncOutbox::STATUS_PENDING, $row->fresh()->status);
    }

    public function test_job_skips_when_row_already_claimed(): void
    {
        ['tenant' => $tenant] = $this->makeTenantContext();

        config()->set('moodle.enabled', true);
        Queue::fake();

        $row = MoodleSyncOutbox::query()->create([
            'entity_type' => 'user',
            'entity_id' => 3,
            'tenant_id' => $tenant->id,
            'action' => 'upsert',
            'payload' => ['id' => 3],
            'dedupe_key' => 'claim-test-3',
            'status' => MoodleSyncOutbox::STATUS_PROCESSING,
        ]);

        $job = new ProcessMoodleSyncOutboxJob($row->id);
        $job->handle(
            app(MoodleSyncService::class),
            app(MoodleSyncRetry::class),
        );

        $this->assertSame(MoodleSyncOutbox::STATUS_PROCESSING, $row->fresh()->status);
    }

    public function test_worker_uses_each_row_context_and_restores_the_previous_team_after_success_and_failure(): void
    {
        ['tenant' => $first] = $this->makeTenantContext();
        ['tenant' => $second] = $this->makeTenantContext();
        $firstCourse = $this->courseFor($first->id);
        $secondCourse = $this->courseFor($second->id);
        $firstRow = $this->outboxRow('course', $firstCourse->id, $first->id, 'deactivate');
        $secondRow = $this->outboxRow('course', $secondCourse->id, $second->id, 'deactivate');
        $context = app(CurrentTenant::class);
        $client = $this->createMock(MoodleClient::class);
        $calls = [];

        $client->expects($this->exactly(3))->method('call')
            ->willReturnCallback(function (string $function) use (&$calls, $context, $second): array {
                $calls[] = [$function, $context->id(), getPermissionsTeamId()];

                if ($context->id() === $second->id) {
                    throw new RuntimeException('Synthetic Moodle failure');
                }

                return $function === 'core_course_get_courses_by_field'
                    ? ['courses' => [['id' => 1001]]]
                    : [];
            });

        $this->instance(MoodleClient::class, $client);
        config(['moodle.enabled' => true, 'moodle.readonly' => false]);

        $job = new ProcessMoodleSyncOutboxJob($firstRow->id);
        $job->tenantId = $second->id;
        $restoredJob = unserialize(serialize($job));

        $previousTeam = getPermissionsTeamId();

        try {
            setPermissionsTeamId($second->id);
            $context->forTenant($second->id, function () use ($restoredJob, $second, $context): void {
                Bus::dispatchSync($restoredJob);
                Bus::dispatchSync($restoredJob);

                $this->assertSame($second->id, $context->id());
                $this->assertSame($second->id, getPermissionsTeamId());
            });

            setPermissionsTeamId($first->id);
            $context->forTenant($first->id, function () use ($secondRow, $first, $context): void {
                Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($secondRow->id));

                $this->assertSame($first->id, $context->id());
                $this->assertSame($first->id, getPermissionsTeamId());
            });
        } finally {
            setPermissionsTeamId($previousTeam);
        }

        $this->assertSame([
            ['core_course_get_courses_by_field', $first->id, $first->id],
            ['core_course_update_courses', $first->id, $first->id],
            ['core_course_get_courses_by_field', $second->id, $second->id],
        ], $calls);
        $this->assertSame(MoodleSyncOutbox::STATUS_SYNCED, $firstRow->fresh()->status);
        $this->assertSame(MoodleSyncOutbox::STATUS_PENDING, $secondRow->fresh()->status);
        $this->assertSame(1, $secondRow->fresh()->attempts);
        $this->assertSame('Synthetic Moodle failure', $secondRow->fresh()->last_error);
    }

    public function test_global_user_context_is_cleared_and_invalid_rows_never_call_moodle(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->makeTenantContext();
        ['tenant' => $other] = $this->makeTenantContext();
        $foreignCourse = $this->courseFor($other->id);
        $global = $this->outboxRow('user', $user->id, null, 'upsert');
        $invalid = [
            $this->outboxRow('user', $user->id, $tenant->id, 'upsert'),
            $this->outboxRow('course', $foreignCourse->id, null, 'upsert'),
            $this->outboxRow('course', $foreignCourse->id, $tenant->id, 'upsert', ['tenant_id' => $other->id]),
            $this->outboxRow('course', $foreignCourse->id, $tenant->id, 'deactivate'),
        ];
        $context = app(CurrentTenant::class);
        $calls = [];
        $client = $this->createMock(MoodleClient::class);
        $client->expects($this->exactly(2))->method('call')
            ->willReturnCallback(function (string $function) use (&$calls, $context): array {
                $calls[] = [$function, $context->id(), getPermissionsTeamId()];

                return $function === 'core_user_get_users_by_field' ? [['id' => 1002]] : [];
            });

        $this->instance(MoodleClient::class, $client);
        config(['moodle.enabled' => true, 'moodle.readonly' => false]);
        $previousTeam = getPermissionsTeamId();

        try {
            setPermissionsTeamId($tenant->id);
            $context->forTenant($tenant->id, function () use ($global, $invalid, $tenant, $context): void {
                Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($global->id));

                foreach ($invalid as $row) {
                    Bus::dispatchSync(new ProcessMoodleSyncOutboxJob($row->id));
                    $this->assertSame(1, $row->fresh()->attempts);
                    $this->assertNotNull($row->fresh()->last_error);
                }

                $this->assertSame($tenant->id, $context->id());
                $this->assertSame($tenant->id, getPermissionsTeamId());
            });
        } finally {
            setPermissionsTeamId($previousTeam);
        }

        $this->assertSame([
            ['core_user_get_users_by_field', null, null],
            ['core_user_update_users', null, null],
        ], $calls);
        $this->assertSame(MoodleSyncOutbox::STATUS_SYNCED, $global->fresh()->status);
    }

    private function courseFor(int $tenantId): Course
    {
        $faculty = Faculty::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'WORKER-FAC',
            'name' => 'Worker Faculty',
        ]);
        $program = StudyProgram::query()->create([
            'tenant_id' => $tenantId,
            'faculty_id' => $faculty->id,
            'code' => 'WORKER-PROG',
            'name' => 'Worker Program',
            'degree_level' => 's1',
        ]);

        return Course::query()->create([
            'tenant_id' => $tenantId,
            'study_program_id' => $program->id,
            'code' => 'WORKER-COURSE',
            'name' => 'Worker Course',
            'credits' => 3,
            'semester_level' => 1,
            'is_active' => true,
        ]);
    }

    private function outboxRow(string $entityType, int $entityId, ?int $tenantId, string $action, array $payload = []): MoodleSyncOutbox
    {
        return MoodleSyncOutbox::query()->create([
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'tenant_id' => $tenantId,
            'action' => $action,
            'payload' => $payload,
            'dedupe_key' => "worker-context:{$entityType}:{$entityId}:{$tenantId}:{$action}",
            'status' => MoodleSyncOutbox::STATUS_PENDING,
        ]);
    }
}
