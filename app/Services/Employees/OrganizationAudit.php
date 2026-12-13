<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;

class OrganizationAudit
{
    /** @param array<string, mixed>|null $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        User $actor,
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $before = null,
        ?array $after = null,
        ?string $ipAddress = null,
        ?string $actorRole = null,
    ): void {
        // M7: chained insert (tamper-evident); falls back to a plain
        // insert on pre-migration databases without the hash columns.
        AuditHashChain::insertChained([
            'actor_user_id' => $actor->getKey(),
            'actor_role' => $this->actorRole($actor, $actorRole),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'ip_address' => $ipAddress,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function actorRole(User $actor, ?string $role): ?string
    {
        $role ??= app()->bound('request')
            ? app('request')->attributes->get('workspace.role_name')
            : null;
        $role = is_string($role) ? trim($role) : '';

        if ($role === '') {
            $role = (string) ($actor->getRoleNames()->first() ?? '');
        }

        return $role === '' ? null : mb_substr($role, 0, 64);
    }

    /** @param array<string, mixed>|null $after */
    public function recordSystem(string $action, string $entityType, ?int $entityId, ?array $after = null): void
    {
        AuditHashChain::insertChained([
            'actor_user_id' => null,
            'actor_role' => 'system',
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_state' => null,
            'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'ip_address' => null,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
