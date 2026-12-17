<?php

namespace App\Http\Controllers\Portal\Account;

use App\Services\Portal\AccountLifecycleChanges;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AccountLifecycleController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $access, private DeviceSessionRegistry $devices, private AccountLifecycleChanges $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
        $input = $request->validate([
            'q' => ['sometimes', 'required', 'string', 'max:150'],
            'role' => ['sometimes', 'required', Rule::in(['member', ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
            'department_code' => ['sometimes', 'required', 'string', 'max:50'],
            'access_status' => ['sometimes', 'required', Rule::in(['active', 'suspended', 'resigned'])],
        ]);
        $roles = array_values(array_filter(['member', ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS],
            fn (string $role) => $this->access->canManage($current['role'], $role)));
        $accounts = DB::table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->leftJoin('portal_account_restrictions as restrictions', 'restrictions.user_id', '=', 'users.id')
            ->where('onboarding_states.status', 'completed')->whereIn('user_roles.role', $roles)
            ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                ->where('provider', 'doran')->where('provider_subject', 'like', 'sandbox:%'))
            ->when(isset($input['q']), fn (Builder $query) => $query->where(function (Builder $query) use ($input) {
                $query->whereLike('users.name', '%'.$input['q'].'%')->orWhereExists(
                    DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                        ->where('provider', 'doran')->whereLike('username', '%'.$input['q'].'%')
                );
            }))
            ->when(isset($input['role']), fn (Builder $query) => $query->where('user_roles.role', $input['role']))
            ->when(isset($input['department_code']), fn (Builder $query) => $query->where('departments.code', $input['department_code']))
            ->when(isset($input['access_status']), function (Builder $query) use ($input) {
                if ($input['access_status'] === 'resigned') {
                    $query->where('restrictions.status', 'resigned');
                } elseif ($input['access_status'] === 'suspended') {
                    $query->where('restrictions.status', 'suspended')
                        ->where(fn (Builder $query) => $query->whereNull('restrictions.resumes_at')->orWhere('restrictions.resumes_at', '>', now()));
                } else {
                    $query->where('user_roles.access_enabled', true)
                        ->where(fn (Builder $query) => $query->whereNull('restrictions.status')->orWhere(fn (Builder $expired) => $expired
                            ->where('restrictions.status', 'suspended')->whereNotNull('restrictions.resumes_at')->where('restrictions.resumes_at', '<=', now())));
                }
            })
            ->orderBy('users.name')->orderBy('users.id')
            ->paginate(25, ['users.id', 'users.name', 'user_roles.role', 'user_roles.access_enabled', 'departments.code as department_code']);

        return response()->json($accounts)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $account): JsonResponse
    {
        $current = $this->sessions->current($request);
        $this->managedAccount($current, $account);
        $profile = DB::table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->join('auth_identities', fn ($join) => $join->on('auth_identities.user_id', '=', 'users.id')
                ->where('auth_identities.provider', 'doran')->where('auth_identities.provider_subject', 'like', 'sandbox:%'))
            ->where('users.id', $account)->first([
                'users.id', 'users.name', 'users.email', 'users.whatsapp_number', 'users.created_at', 'users.last_login_at',
                'user_roles.role', 'user_roles.access_enabled', 'departments.code as department_code', 'auth_identities.username',
            ]);
        abort_if($profile === null, 404);
        $restriction = $this->access->restriction($account);

        return response()->json(['account' => $profile, 'restriction' => $restriction === null ? null : [
            'status' => $restriction->status, 'reason' => $restriction->reason, 'resumes_at' => $restriction->resumes_at,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, int $account): JsonResponse
    {
        $current = $this->sessions->current($request);
        $localAdmin = $current['state'] === 'completed' && $current['role'] === 'admin' && $current['provider'] === 'local'
            && DB::table('user_roles')->where(['user_id' => $account, 'role' => 'admin'])
                ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'user_roles.user_id')
                    ->where('provider', 'local')->where('provider_subject', 'like', 'dev-admin:%'))->exists();
        if (! $localAdmin) {
            $this->managedAccount($current, $account);
        }
        $administration = DB::table('account_admin_events')->where('user_id', $account)->orderByDesc('id')
            ->paginate(25, ['id', 'actor_id', 'action', 'changes', 'reason', 'created_at'], 'administration_page');
        $access = DB::table('account_access_events')->where('user_id', $account)->orderByDesc('id')
            ->paginate(25, ['id', 'actor_id', 'previous_status', 'new_status', 'reason', 'effective_at', 'created_at'], 'access_page');
        $administration->through(function (object $event): object {
            $event->changes = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        });

        return response()->json(['administration' => $administration, 'access' => $access])
            ->header('Cache-Control', 'private, no-store');
    }

    public function suspend(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            [$actor, $target] = $this->managedAccount($current, $account);
            $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'end_date' => ['sometimes', 'required', 'date_format:Y-m-d']]);
            $this->lifecycle->suspend($account, $actor, $target, $data);
        });

        return response()->noContent();
    }

    public function resume(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($account): void {
            [$actor, $target] = $this->managedAccount($current, $account);
            $this->lifecycle->resume($account, $actor, $target);
        });

        return response()->noContent();
    }

    public function resign(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($account): void {
            [$actor, $target] = $this->managedAccount($current, $account);
            $this->lifecycle->resign($account, $actor, $target);
        });

        return response()->noContent();
    }

    public function reactivate(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            [$actor, $target, $actorRole] = $this->managedAccount($current, $account);
            abort_unless(! $target->access_enabled && $this->access->restriction($account)?->status === 'resigned', 409);
            $data = $request->validate([
                'department_code' => ['required', 'string', 'max:50'],
                'role' => ['required', Rule::in(['member', ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
            ]);
            $this->lifecycle->reactivate($account, $actor, $target, $actorRole, $data);
        });

        return response()->noContent();
    }

    public function transfer(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            [$actor, $target, $actorRole] = $this->managedAccount($current, $account, creativePromotion: $request->input('department_code') === 'creative');
            abort_unless($target->access_enabled && $this->access->restriction($account) === null, 409);
            $data = $request->validate([
                'department_code' => ['required', 'string', 'max:50'],
                'role' => ['required_if:department_code,creative', Rule::in(['member', ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
                'reason' => ['required', 'string', 'max:1000'],
            ]);
            $this->lifecycle->transfer($account, $actor, $target, $actorRole, $data);
        });

        return response()->noContent();
    }

    public function transferOwn(Request $request): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request): void {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'member' && $current['provider'] === 'doran', 403);
            $data = $request->validate(['department_code' => ['required', 'string', 'max:50']]);
            $this->lifecycle->transferOwn($current['user']->id, $data);
        });

        return response()->noContent();
    }

    public function assessmentHrd(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            abort_unless($current['role'] === 'admin' && $current['provider'] === 'local', 403);
            [$actor, $target] = $this->managedAccount($current, $account);
            abort_unless($target->role === 'member' && $target->access_enabled && $this->access->restriction($account) === null, 409);
            $request->validate(['granted' => ['required', 'boolean']]);
            $grant = $request->boolean('granted');
            $active = $this->access->activeHrdGrant($account);
            if ($active->exists() === $grant) {
                return;
            }
            if ($grant) {
                DB::table('user_permissions')->insert([
                    'user_id' => $account, 'permission' => PortalAccountAccess::HRD_ASSESSMENT,
                    'granted_by_user_id' => $actor, 'granted_at' => now(),
                ]);
            } else {
                $active->update(['ended_at' => now()]);
            }
            $this->access->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', [
                'permission' => PortalAccountAccess::HRD_ASSESSMENT,
            ]);
        });

        return response()->noContent();
    }

    public function correctMemberName(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            abort_unless($current['role'] === 'admin' && $current['provider'] === 'local', 403);
            [$actor, $target] = $this->managedAccount($current, $account);
            abort_unless($target->role === 'member' && $target->access_enabled && $this->access->restriction($account) === null, 409);
            $data = $request->validate([
                'name' => ['required', 'string', 'max:150'],
                'reason' => ['required', 'string', 'max:1000'],
            ]);
            $previous = DB::table('users')->where('id', $account)->value('name');
            if ($previous === $data['name']) {
                return;
            }
            DB::table('users')->where('id', $account)->update(['name' => $data['name'], 'updated_at' => now()]);
            $this->access->auditAdministration($account, $actor, 'member_name_corrected', [
                'name' => ['before' => $previous, 'after' => $data['name']],
            ], $data['reason']);
        });

        return response()->noContent();
    }

    public function revokeSessions(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            abort_unless($current['role'] === 'admin' && $current['provider'] === 'local', 403);
            [$actor] = $this->managedAccount($current, $account);
            $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
            $revoked = $this->devices->revokeAllCredentials($account);
            if ($revoked['devices_revoked'] > 0 || $revoked['tokens_revoked'] > 0) {
                $this->access->auditAdministration($account, $actor, 'sessions_revoked', $revoked, $data['reason']);
            }
        });

        return response()->noContent();
    }

    private function managedAccount(array $actor, int $account, bool $creativePromotion = false): array
    {
        abort_unless($actor['state'] === 'completed' && in_array($actor['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
        abort_if($actor['user']->id === $account, 403);
        $target = DB::table('user_roles')->join('users', 'users.id', '=', 'user_roles.user_id')
            ->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->where('users.id', $account)->where('onboarding_states.status', 'completed')
            ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')
                ->where('provider', 'doran')->where('provider_subject', 'like', 'sandbox:%'))
            ->first(['role', 'access_enabled', 'department_id']);
        abort_if($target === null, 404);
        abort_unless($this->access->canManage($actor['role'], $target->role) || ($creativePromotion && $target->role === 'member'), 403);

        return [$actor['user']->id, $target, $actor['role']];
    }
}
