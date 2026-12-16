<?php

namespace App\Http\Controllers\Portal\Auth;

use App\Models\User;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\DevelopmentAdminIdentity;
use App\Services\DevelopmentPortalAccounts;
use App\Services\Doran\DoranAccounts;
use App\Services\Doran\DoranLoginPort;
use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\NotificationDestination;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\PortalDeviceSessions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PDOException;

final class SessionController
{
    public function __construct(
        private DevelopmentAdminIdentity $localIdentities,
        private DevelopmentPortalAccounts $developmentAccounts,
        private DoranLoginPort $doran,
        private DoranAccounts $doranAccounts,
        private PortalDeviceSessions $devices,
        private PortalSession $sessions,
        private PortalAccountAccess $access,
        private NotificationDestination $notificationDestinations,
    ) {}

    public function csrf(): Response
    {
        return response()->noContent();
    }

    public function login(Request $request): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate([
            'username' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:150'],
            'device_label' => ['sometimes', 'required', 'string', 'max:80'],
            'replace_device_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $username = $input['username'];
        $label = $input['device_label'] ?? 'Browser';
        $replace = $input['replace_device_id'] ?? null;
        $token = bin2hex(random_bytes(32));

        // A reserved local username always stays on the local path, including disabled accounts.
        if (DB::table('auth_identities')->where(['provider' => 'local', 'username' => $username])->exists()) {
            $provider = 'local';
            $fixture = $this->developmentAccounts->find($username);
            $identity = $fixture ?? $this->localIdentities->find($username);
            if ($identity === null || ! $this->localIdentities->verifiesPassword($identity, $input['password'])) {
                $this->devices->audit('dev_login_denied');
                abort(401, 'Login rejected.');
            }
            $userId = $identity->user_id;
            $state = 'completed';
            $device = $this->devices->reserve($userId, $token, $label, $replace,
                [$identity->id, $identity->password_hash], portalFixture: $fixture !== null);
        } else {
            $provider = 'doran';
            $verified = $this->doran->verify($username, $input['password']);
            $status = $verified['status'] ?? null;
            if ($status === 'rejected') {
                return $this->doranFailure('doran_rejected', 401);
            }
            if ($status === 'unavailable') {
                return $this->doranFailure('doran_unavailable', 503);
            }
            if ($status !== 'verified' || ! DoranAccounts::validIdentifier($verified['subject'] ?? null)
                || ! DoranAccounts::validIdentifier($verified['username'] ?? null)) {
                return $this->doranFailure('doran_invalid_identity', 502);
            }
            try {
                $account = $this->doranAccounts->resolve(
                    $verified['subject'],
                    $verified['username'],
                    $verified['email'] ?? null,
                    DoranAccounts::validIdentifier($verified['name'] ?? null) ? $verified['name'] : null,
                );
                if ($account === null) {
                    return $this->doranFailure('doran_access_denied', 403);
                }
                $userId = $account['id'];
                $restriction = $this->access->restriction($userId);
                if ($restriction !== null) {
                    if ($restriction->status === 'suspended') {
                        $details = ['code' => 'account_suspended', 'reason' => $restriction->reason];
                        if ($restriction->resumes_at !== null) {
                            $details['resumes_at'] = CarbonImmutable::parse($restriction->resumes_at, 'UTC')
                                ->setTimezone('Asia/Jakarta')->toIso8601String();
                        }

                        return response()->json($details, 403);
                    }

                    return $this->doranFailure('doran_access_denied', 403);
                }
                $state = $account['state'];
                $device = $this->devices->reserveDoran($userId, $account['identity_id'], $token, $label, $replace);
            } catch (PDOException $exception) {
                if (((int) ($exception->errorInfo[1] ?? 0) & 0xFF) !== 5) {
                    throw $exception;
                }

                return response()->json(['code' => 'doran_identity_busy'], 503);
            }
        }

        if ($device === null) {
            $this->devices->audit('slots_full', $userId, $provider);

            return response()->json(['code' => 'device_limit', 'devices' => $this->devices->devices($userId)], 409);
        }
        $this->sessions->open($request, User::query()->findOrFail($userId), $token, $provider, $state);

        return response()->json([
            'state' => $state,
            'device_id' => $device,
            'destination' => route($state === 'completed' ? 'portal.home' : 'portal.onboarding', absolute: false),
        ]);
    }

    public function session(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);

        return response()->json(['state' => $current['state'], 'role' => $current['role']]);
    }

    public function home(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $target = $request->validate([
            'target_type' => ['sometimes', 'required', 'in:support_ticket,notification,conversation,design_request'],
            'target_id' => ['required_with:target_type', 'integer', 'min:1'],
        ]);
        if ($current['state'] !== 'completed' && isset($target['target_type'])) {
            return response()->json(['resume' => ['status' => 'onboarding_required']]);
        }
        abort_unless($current['state'] === 'completed', 403);

        $home = [
            'id' => $current['user']->id,
            'name' => $current['user']->name,
            'role' => $current['role'],
            'account' => route('portal.account.profile', absolute: false),
            'notifications' => route('portal.notifications.index', absolute: false),
            'messages' => route('portal.messages.index', absolute: false),
            'support_tickets' => '/api/portal/support/tickets',
            'support_guides' => '/api/portal/support/guides',
            'permissions' => $current['role'] === 'member' && $this->access->activeHrdGrant($current['user']->id)->exists()
                ? [PortalAccountAccess::HRD_ASSESSMENT] : [],
        ];
        if (in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true)) {
            $home['support_queue'] = '/api/portal/support/tickets/queue';
            $home['support_summary'] = '/api/portal/support/tickets/summary';
            $home['creative_applications'] = ['pending_count' => $this->access->pendingCreativeApplications()->count(),
                'destination' => route('portal.creative-approvals', absolute: false)];
            $home['login_ticket_queue'] = route('portal.support.login-queue', absolute: false);
        }
        if (in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)) {
            $home['leadership_dashboard'] = '/api/portal/dashboard/leadership';
        }
        if ($current['role'] === 'admin') {
            $home['admin_dashboard'] = '/api/portal/dashboard/admin';
            $home['operations_activity'] = '/api/portal/operations/activity';
            $home['database_health'] = '/api/portal/operations/database-health';
        }
        $home['required_actions'] = DB::table('support_tickets')->where('reporter_user_id', $current['user']->id)->where('status', 'waiting')
            ->whereNotExists(DB::table('messages')->whereColumn('messages.conversation_id', 'support_tickets.conversation_id')
                ->whereColumn('messages.sender_id', 'support_tickets.reporter_user_id')
                ->whereRaw('messages.id > COALESCE(support_tickets.waiting_after_message_id, 0)'))
            ->orderBy('id')->limit(25)->get(['id', 'summary'])->map(fn (object $ticket) => [
                'action' => 'reply_to_ticket', 'ticket_id' => $ticket->id, 'summary' => $ticket->summary,
                'destination' => '/api/portal/support/tickets/'.$ticket->id,
            ]);
        if ($this->access->canOrderOdcs($current['role'])) {
            $home['design_drafts'] = route('portal.design.drafts.index', absolute: false);
        }
        if (isset($home['design_drafts']) || $current['role'] === 'creative_designer') {
            $home['design_requests'] = route('portal.design.requests.index', absolute: false);
        }
        $modules = [];
        if (isset($home['design_requests'])) {
            $modules['design'] = ['destination' => $home['design_requests']];
        }
        if (in_array($current['role'], [...PortalSession::CREATIVE_LEADERS, ...PortalSession::CREATIVE_AGENTS], true)) {
            $modules['creative_space'] = ['destination' => '/api/portal/creative-space/directory'];
        }
        if (in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true)) {
            $modules['forms'] = ['destination' => '/api/portal/forms/drafts'];
        }
        if (in_array($current['role'], ['member', 'admin', 'manager'], true)) {
            $modules['production_requests'] = ['destination' => '/api/portal/odcs/production/requests'];
        }
        if ($this->access->canViewRetailBranding($current)) {
            $modules['retail_branding'] = ['destination' => '/api/portal/retail/stores'];
        }
        if (in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)
            || DB::table('retail_kv_people')->where('user_id', $current['user']->id)
                ->whereIn('role', $current['role'] === 'creative_designer' ? ['designer', 'cc'] : ['cc'])->exists()) {
            $modules['retail_kv'] = ['destination' => '/api/portal/retail/tasks'];
        }
        if (in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)
            || $this->access->activePermission($current['user']->id, 'retail.performance.view')->exists()) {
            $modules['retail_performance'] = ['destination' => '/api/portal/retail/performance', 'required_query' => ['from', 'to']];
        }
        $home['modules'] = (object) $modules;
        $home['active_work'] = [];
        if (in_array($current['role'], PortalDesignRequestAccess::DESIGNER_ROLES, true)) {
            $home['active_work'] = app(PortalDesignRequestAccess::class)->visible($current)
                ->where('requests.designer_id', $current['user']->id)->whereNotNull('requests.accepted_at')
                ->whereNotIn('requests.status', ['completed', 'cancelled'])
                ->join('design_request_briefs as briefs', fn ($join) => $join->on('briefs.design_request_id', '=', 'requests.id')->on('briefs.version', '=', 'requests.brief_version'))
                ->orderBy('requests.id')->limit(25)->get(['requests.id', 'requests.status', 'briefs.title'])
                ->map(fn (object $task) => ['module' => 'design', 'id' => $task->id, 'title' => $task->title, 'status' => $task->status,
                    'destination' => route('portal.design.requests.show', ['design' => $task->id], false)]);
        }

        if (isset($target['target_type'])) {
            $id = (int) $target['target_id'];
            $destination = match ($target['target_type']) {
                'notification' => $this->notificationDestinations->forNotification($current, $id),
                'conversation' => app(PortalMessageAccess::class)->canRead($current, $id)
                    ? route('portal.messages.history', ['conversation' => $id], false) : null,
                'design_request' => app(PortalDesignRequestAccess::class)->visible($current)->where('requests.id', $id)->exists()
                    ? route('portal.design.requests.show', ['design' => $id], false) : null,
                'support_ticket' => DB::table('support_tickets')->where('id', $id)
                    ->where(fn ($query) => $query->where('reporter_user_id', $current['user']->id)
                        ->when(in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true), fn ($query) => $query->orWhereNotNull('id')))->exists()
                    ? '/api/portal/support/tickets/'.$id : null,
            };
            $home['resume'] = $destination !== null
                ? ['status' => 'available', 'destination' => $destination, 'method' => 'GET']
                : ['status' => 'unavailable'];
        }

        return response()->json($home);
    }

    public function logout(Request $request): Response
    {
        $current = $this->sessions->current($request);
        $this->devices->revoke($current['user']->id, $current['device']);
        $this->sessions->forget($request);

        return response()->noContent();
    }

    private function doranFailure(string $reason, int $status): JsonResponse
    {
        $this->doranAccounts->audit($reason);

        return response()->json(['code' => $reason], $status);
    }
}
