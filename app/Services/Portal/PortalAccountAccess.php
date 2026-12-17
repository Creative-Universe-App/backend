<?php

namespace App\Services\Portal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalAccountAccess
{
    public const HRD_ASSESSMENT = 'assessment.hrd';

    public const RETAIL_BRANDING_VIEW = 'retail.branding.view';

    public function pendingCreativeApplications(bool $includeVerifiedDoran = false): Builder
    {
        return DB::table('creative_approval_requests')
            ->join('onboarding_states', 'onboarding_states.user_id', '=', 'creative_approval_requests.user_id')
            ->join('users', 'users.id', '=', 'onboarding_states.user_id')
            ->join('departments', 'departments.id', '=', 'users.department_id')
            ->where('departments.code', 'creative')->where('creative_approval_requests.status', 'pending')->where('onboarding_states.status', 'pending')
            ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                ->where('provider', 'doran')
                ->when(! $includeVerifiedDoran, fn (Builder $identities) => $identities->where('provider_subject', 'like', 'sandbox:%')));
    }

    public function canOrderOdcs(string $role): bool
    {
        return in_array($role, ['member', 'admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true);
    }

    public function canManage(string $actor, string $target): bool
    {
        return match ($actor) {
            'admin' => in_array($target, ['member', ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS], true),
            'manager' => in_array($target, ['spv', ...CreativeRoleGroups::CREATIVE_AGENTS], true),
            'spv' => in_array($target, CreativeRoleGroups::CREATIVE_AGENTS, true),
            default => false,
        };
    }

    public function assignableCreativeRoles(string $actor): array
    {
        return match ($actor) {
            'admin' => [...CreativeRoleGroups::CREATIVE_AGENTS, ...CreativeRoleGroups::CREATIVE_LEADERS],
            'manager', 'spv' => CreativeRoleGroups::CREATIVE_AGENTS,
            default => [],
        };
    }

    public function hasCreativeMembership(int $user, string $role): bool
    {
        return in_array($role, [...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS], true)
            && DB::table('creative_memberships')->join('users', 'users.id', '=', 'creative_memberships.user_id')
                ->join('departments', 'departments.id', '=', 'users.department_id')
                ->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
                ->where('creative_memberships.user_id', $user)->where('creative_memberships.role', $role)
                ->where('onboarding_states.status', 'completed')->where('departments.code', 'creative')
                ->where('creative_memberships.started_at', '<=', now())->whereNull('creative_memberships.ended_at')->exists();
    }

    public function activeAccounts(): Builder
    {
        $creative = [...CreativeRoleGroups::CREATIVE_AGENTS, ...CreativeRoleGroups::CREATIVE_LEADERS];

        return DB::table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->leftJoin('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->where('user_roles.access_enabled', true)
            ->whereNotExists(DB::table('portal_account_restrictions')->whereColumn('portal_account_restrictions.user_id', 'users.id')
                ->where(fn (Builder $query) => $query->where('status', 'resigned')->orWhereNull('resumes_at')->orWhere('resumes_at', '>', now())))
            ->where(function (Builder $query) use ($creative) {
                $query->where(function (Builder $local) {
                    $local->where('role', 'admin')->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                        ->where('provider', 'local')->where('provider_subject', 'like', 'dev-admin:%'));
                })->orWhere(function (Builder $doran) use ($creative) {
                    $doran->where('onboarding_states.status', 'completed')
                        ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                            ->where('provider', 'doran')->where('provider_subject', 'like', 'sandbox:%'))
                        ->where(fn (Builder $roles) => $roles->where('role', 'member')->orWhere(function (Builder $team) use ($creative) {
                            $team->whereIn('role', $creative)->where('departments.code', 'creative')
                                ->whereExists(DB::table('creative_memberships')->whereColumn('creative_memberships.user_id', 'users.id')
                                    ->whereColumn('creative_memberships.role', 'user_roles.role')->where('started_at', '<=', now())->whereNull('ended_at'));
                        }));
                });
            });
    }

    public function restriction(int $user): ?object
    {
        $query = $this->restrictions($user);
        $row = $query->first();
        if ($row?->status !== 'suspended' || $row->resumes_at === null || $row->resumes_at > now()->toDateTimeString()) {
            return $row;
        }

        return DB::transaction(function () use ($user, $row) {
            $removed = $this->restrictions($user)->where('status', 'suspended')->where('resumes_at', $row->resumes_at)->delete();
            if ($removed === 1) {
                $this->auditAccess($user, null, 'suspended', 'active', null, $row->resumes_at);
            }

            return $this->restrictions($user)->first();
        }, 3);
    }

    public function restrictions(int $user): Builder
    {
        return DB::table('portal_account_restrictions')->where('user_id', $user);
    }

    public function activeHrdGrant(int $user): Builder
    {
        return $this->activePermission($user, self::HRD_ASSESSMENT);
    }

    public function activePermission(int $user, string $permission): Builder
    {
        return DB::table('user_permissions')->where(['user_id' => $user, 'permission' => $permission])->whereNull('ended_at');
    }

    public function canViewRetailBranding(array $current): bool
    {
        return $current['state'] === 'completed' && (in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)
            || $this->activePermission($current['user']->id, self::RETAIL_BRANDING_VIEW)->exists());
    }

    public function auditAccess(int $user, ?int $actor, string $before, string $after, ?string $reason = null, ?string $effective = null): void
    {
        DB::table('account_access_events')->insert([
            'user_id' => $user, 'actor_id' => $actor, 'previous_status' => $before, 'new_status' => $after,
            'reason' => $reason, 'effective_at' => $effective ?? now(), 'created_at' => now(),
        ]);
    }

    public function auditAdministration(int $user, int $actor, string $action, array $changes, ?string $reason = null): int
    {
        return DB::table('account_admin_events')->insertGetId([
            'user_id' => $user, 'actor_id' => $actor, 'action' => $action, 'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public static function requireCompleted(PortalActor $current): PortalActor
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);

        return $current;
    }

    public function managedAccount(PortalActor $actor, int $account, bool $creativePromotion = false): array
    {
        abort_unless($actor->state === PortalAccessState::Completed && in_array($actor->roleValue(), [PortalRole::Admin->value, ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
        abort_if($actor->user->id === $account, 403);
        $target = DB::table('user_roles')->join('users', 'users.id', '=', 'user_roles.user_id')
            ->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->where('users.id', $account)->where('onboarding_states.status', PortalAccessState::Completed->value)
            ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                ->where('provider', 'doran')->where('provider_subject', 'like', 'sandbox:%'))
            ->first(['role', 'access_enabled', 'department_id']);
        abort_if($target === null, 404);
        abort_unless($this->canManage($actor->roleValue(), $target->role) || ($creativePromotion && $target->role === PortalRole::Member->value), 403);

        return [$actor->user->id, $target, $actor->roleValue()];
    }
}
