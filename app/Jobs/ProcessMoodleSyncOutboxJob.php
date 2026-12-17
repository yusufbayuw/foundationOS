<?php

namespace App\Jobs;

use App\Integrations\Moodle\Exceptions\MoodleIntegrationException;
use App\Integrations\Moodle\Exceptions\MoodleReadonlySkipException;
use App\Integrations\Moodle\MoodleOutboxService;
use App\Integrations\Moodle\MoodleSyncRetry;
use App\Integrations\Moodle\MoodleSyncService;
use App\Models\MoodleSyncOutbox;
use App\Queue\Middleware\WithTenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Campus\Models\Course;
use Throwable;

class ProcessMoodleSyncOutboxJob implements ShouldQueue
{
    use Queueable;

    /** Retain compatibility with jobs serialized before row-derived context. */
    public int|string|null $tenantId = null;

    public int $tries;

    public function __construct(public int $outboxId)
    {
        $this->onQueue((string) config('moodle.queue', 'moodle-sync'));
        $this->tries = max(1, (int) config('moodle.max_attempts', 7));
    }

    public function handle(MoodleSyncService $syncService, MoodleSyncRetry $retry): void
    {
        if (! config('moodle.enabled', false)) {
            return;
        }

        $outbox = MoodleSyncOutbox::tryClaim($this->outboxId);

        if (! $outbox) {
            return;
        }

        try {
            $this->validateContext($outbox);

            (new WithTenantContext($outbox->tenant_id, bindNullTenant: true))
                ->handle($this, function () use ($syncService, $outbox): void {
                    $syncService->syncOutboxItem($outbox);
                });

            $outbox->forceFill([
                'status' => MoodleSyncOutbox::STATUS_SYNCED,
                'synced_at' => now(),
                'next_retry_at' => null,
                'last_error' => null,
            ])->save();
        } catch (MoodleReadonlySkipException) {
            $outbox->forceFill([
                'status' => MoodleSyncOutbox::STATUS_SKIPPED,
                'last_error' => 'MOODLE_SYNC_READONLY=true',
                'synced_at' => null,
                'next_retry_at' => null,
            ])->save();
        } catch (Throwable $exception) {
            $attempts = (int) $outbox->attempts + 1;
            $maxAttempts = max(1, (int) config('moodle.max_attempts', 7));
            $isTerminal = $attempts >= $maxAttempts;

            $outbox->forceFill([
                'attempts' => $attempts,
                'status' => $isTerminal ? MoodleSyncOutbox::STATUS_FAILED : MoodleSyncOutbox::STATUS_PENDING,
                'next_retry_at' => $isTerminal ? null : $retry->nextRetryAt($attempts),
                'last_error' => mb_substr($exception->getMessage(), 0, 65000),
            ])->save();

            if ($isTerminal) {
                report($exception);
            }
        }
    }

    private function validateContext(MoodleSyncOutbox $outbox): void
    {
        $tenantId = $outbox->tenant_id;
        $isGlobalUser = $outbox->entity_type === MoodleOutboxService::ENTITY_USER;

        if ($isGlobalUser && ($tenantId !== null || ! in_array($outbox->action, [
            MoodleOutboxService::ACTION_UPSERT,
            MoodleOutboxService::ACTION_DEACTIVATE,
        ], true))) {
            throw new MoodleIntegrationException("Moodle outbox {$outbox->id} has an invalid global user operation.");
        }

        if (! $isGlobalUser && (int) $tenantId < 1) {
            throw new MoodleIntegrationException("Moodle outbox {$outbox->id} requires a tenant.");
        }

        $payloadTenantId = $outbox->payload['tenant_id'] ?? null;

        if ($payloadTenantId !== null &&
            ((! is_int($payloadTenantId) && ! is_string($payloadTenantId)) || (string) $payloadTenantId !== (string) $tenantId)) {
            throw new MoodleIntegrationException("Moodle outbox {$outbox->id} has a mismatched tenant.");
        }

        if ($outbox->entity_type === MoodleOutboxService::ENTITY_COURSE &&
            $outbox->action === MoodleOutboxService::ACTION_DEACTIVATE) {
            // A scoped lookup miss must not send a known foreign course through the missing-course path.
            $course = Course::withoutTenantScope()->withTrashed()->find($outbox->entity_id, ['id', 'tenant_id']);

            if ($course && (string) $course->tenant_id !== (string) $tenantId) {
                throw new MoodleIntegrationException("Moodle outbox {$outbox->id} references a course outside its tenant.");
            }
        }
    }
}
