<?php

namespace Modules\Helpdesk\Listeners;

use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\UserTenantRole;
use Modules\Helpdesk\Events\TicketCreated;
use Modules\Helpdesk\Models\Ticket;
use Modules\Helpdesk\Models\TicketCategory;

class AssignTicketToAgent
{
    public function handle(TicketCreated $event): void
    {
        $ticket = $event->ticket;

        $current = $ticket->getConnection()->transaction(function () use ($ticket): ?Ticket {
            $current = $ticket->newQuery()
                ->withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $ticket->tenant_id)
                ->whereKey($ticket->getKey())
                ->lockForUpdate()
                ->first();

            if ($current === null) {
                return null;
            }

            $category = $current->ticket_category_id === null ? null : TicketCategory::withoutTenantScope()
                ->where('tenant_id', $current->tenant_id)
                ->find($current->ticket_category_id);

            $openedAt = $current->created_at ?? now();
            $meta = $current->meta ?? [];
            $meta['sla_due_at'] ??= $openedAt->copy()
                ->addHours(max(1, (int) ($category?->resolution_hours ?? 24)))
                ->toIso8601String();
            $meta['sla_response_due_at'] ??= $openedAt->copy()
                ->addHours(max(1, (int) ($category?->response_hours ?? 4)))
                ->toIso8601String();

            $current->meta = $meta;
            $current->assigned_to_user_id ??= $this->resolveAssignee((int) $current->tenant_id, $category);

            if ($current->isDirty()) {
                $current->save();
            }

            return $current;
        });

        if ($current !== null) {
            $ticket->forceFill([
                'assigned_to_user_id' => $current->assigned_to_user_id,
                'meta' => $current->meta,
            ]);
        }
    }

    protected function resolveAssignee(int $tenantId, ?TicketCategory $category): ?int
    {
        $eligible = UserTenantRole::withoutTenantScope()
            ->active()
            ->where('tenant_id', $tenantId)
            ->whereHas('user', fn (Builder $query): Builder => $query->where('status', 'active'));

        $preferredId = $category?->default_assignee_user_id;
        if ($preferredId !== null && (clone $eligible)->where('user_id', $preferredId)->exists()) {
            return (int) $preferredId;
        }

        $candidate = Ticket::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['open', 'in_progress'])
            ->whereIn('assigned_to_user_id', $eligible->select('user_id'))
            ->when($category?->getKey(), fn (Builder $query, int $categoryId): Builder => $query->where('ticket_category_id', $categoryId))
            ->selectRaw('assigned_to_user_id, COUNT(*) as open_count')
            ->groupBy('assigned_to_user_id')
            ->orderBy('open_count')
            ->orderBy('assigned_to_user_id')
            ->first();

        return $candidate === null ? null : (int) $candidate->assigned_to_user_id;
    }
}
