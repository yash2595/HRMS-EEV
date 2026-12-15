<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AuthenticationSecurityAudit
{
    public function record(User $user, string $action, ?string $reason = null): void
    {
        // M7: chained insert (tamper-evident); plain insert fallback on
        // pre-migration databases without the hash columns.
        AuditHashChain::insertChained([
            'actor_user_id' => $user->id,
            'action' => $action,
            'entity_type' => 'user',
            'entity_id' => $user->id,
            'reason' => $reason,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }

    /** @param array<string, mixed> $decision */
    public function recordLoginLocationDecision(User $user, ?Employee $employee, Request $request, array $decision): void
    {
        $after = [
            'server_now_utc' => $decision['server_now_utc'] ?? CarbonImmutable::now('UTC')->toIso8601String(),
            'window_state' => $decision['window_state'] ?? 'unknown',
            'reason_code' => $decision['reason_code'] ?? 'unknown',
            'allowed' => (bool) ($decision['allowed'] ?? false),
            'location_required' => (bool) ($decision['location_required'] ?? false),
            'distance_meters' => isset($decision['distance_meters']) ? round((float) $decision['distance_meters'], 1) : null,
            'boundary_distance_meters' => isset($decision['boundary_distance_meters']) ? round((float) $decision['boundary_distance_meters'], 1) : null,
            'radius_meters' => isset($decision['radius_meters']) ? (int) $decision['radius_meters'] : null,
            'accuracy_meters' => isset($decision['accuracy_meters']) ? round((float) $decision['accuracy_meters'], 1) : null,
            'device' => mb_substr((string) $request->userAgent(), 0, 255),
        ];

        $row = [
            'actor_user_id' => $user->getKey(),
            'action' => 'auth.login_location_decision',
            'entity_type' => 'employee',
            'entity_id' => $employee?->getKey(),
            'reason' => (string) ($decision['reason_code'] ?? 'unknown'),
            'before_state' => null,
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'occurred_at_utc' => CarbonImmutable::parse($after['server_now_utc'])->utc(),
        ];

        if (RequestMemo::hasColumn('audit_logs', 'actor_role')) {
            $row['actor_role'] = (string) ($user->getRoleNames()->first() ?? '');
        }
        if (RequestMemo::hasColumn('audit_logs', 'ip_address')) {
            $row['ip_address'] = $request->ip();
        }

        // M7: chained insert (tamper-evident); plain insert fallback on
        // pre-migration databases without the hash columns.
        AuditHashChain::insertChained($row);
    }
}
