<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Design\PortalDesignTimer;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DesignPauseController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalDesignRequestAccess $access,
        private PortalDesignTimer $timer,
        private PortalAccountAccess $accounts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $role = $current['role'];
        abort_unless($current['state'] === 'completed' && in_array($role, ['manager', ...PortalDesignRequestAccess::DESIGNER_ROLES], true), 403);
        $input = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'in:pending,approved,rejected,superseded'],
        ]);
        $subordinates = array_values(array_filter(PortalDesignRequestAccess::DESIGNER_ROLES, fn ($roleToManage) => $this->accounts->canManage($role, $roleToManage)));
        $queue = DB::table('design_work_pauses as pauses')->join('design_work_sessions as sessions', 'sessions.id', '=', 'pauses.work_session_id')
            ->join('design_requests as tasks', 'tasks.id', '=', 'sessions.design_request_id')
            ->join('user_roles as roles', 'roles.user_id', '=', 'tasks.designer_id')
            ->where(fn (Builder $query) => $query->where('tasks.designer_id', $current['user']->id)->orWhereIn('roles.role', $subordinates))
            ->when(isset($input['design_id']), fn (Builder $query) => $query->where('tasks.id', $input['design_id']))
            ->when(isset($input['status']), fn (Builder $query) => $query->where('pauses.status', $input['status']));

        return response()->json($queue->orderByDesc('pauses.id')->paginate(25, ['pauses.*', 'tasks.id as design_request_id'])
            ->through($this->details(...)));
    }

    public function requestPause(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, direct: false);
    }

    public function pause(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, direct: true);
    }

    public function decide(Request $request, int $design, int $pause): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $pause): JsonResponse {
            $task = $this->access->task($design, lock: true);
            $this->requireSupervisor($current, $task);
            $input = $request->validate([
                'decision' => ['required', 'in:approved,rejected'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);
            $row = DB::table('design_work_pauses as pauses')->join('design_work_sessions as sessions', 'sessions.id', '=', 'pauses.work_session_id')
                ->where(['pauses.id' => $pause, 'sessions.design_request_id' => $design, 'pauses.source' => 'request'])
                ->lockForUpdate()->first(['pauses.*']);
            abort_if($row === null, 404);
            $reason = $input['reason'] ?? null;
            if ($row->status !== 'pending') {
                abort_unless($row->status === $input['decision'] && $row->decision_reason === $reason
                    && $row->decided_by === $current['user']->id, 409);

                return response()->json($this->details($row));
            }
            $this->requireActive($task, $row->work_session_id);
            $changes = ['status' => $input['decision'], 'decision_reason' => $reason, 'decided_by' => $current['user']->id, 'decided_at' => now()];
            DB::table('design_work_pauses')->where('id', $pause)->update($changes);
            if ($input['decision'] === 'approved') {
                $this->pauseTimer($task, $row->work_session_id);
            }

            return response()->json($this->details(DB::table('design_work_pauses')->find($pause)));
        });
    }

    private function open(Request $request, int $design, bool $direct): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $direct): JsonResponse {
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            if ($direct) {
                $this->requireSupervisor($current, $task);
            } else {
                abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalDesignRequestAccess::DESIGNER_ROLES, true), 403);
                abort_unless($actor === $task->designer_id, 404);
            }
            $input = $request->validate([
                'key' => ['required', 'uuid'], 'session_id' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);
            $sessionId = (int) $input['session_id'];
            abort_if(DB::table('design_work_sessions')->where(['id' => $sessionId, 'design_request_id' => $design])
                ->lockForUpdate()->value('id') === null, 404);
            $key = ['work_session_id' => $sessionId, 'action_key' => strtolower($input['key'])];
            $source = $direct ? 'direct' : 'request';
            $reason = $input['reason'] ?? null;
            $existing = DB::table('design_work_pauses')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->opened_by === $actor && $existing->source === $source && $existing->reason === $reason, 409);

                return response()->json($this->details($existing));
            }
            $this->requireActive($task, $sessionId);
            if (! $direct) {
                abort_if(DB::table('design_work_pauses')->where(['work_session_id' => $sessionId, 'status' => 'pending'])
                    ->lockForUpdate()->value('id') !== null, 409);
            }
            $at = now();
            $id = DB::table('design_work_pauses')->insertGetId($key + [
                'opened_by' => $actor, 'source' => $source, 'status' => $direct ? 'approved' : 'pending',
                'reason' => $reason, 'opened_at' => $at, 'decided_by' => $direct ? $actor : null, 'decided_at' => $direct ? $at : null,
            ]);
            if ($direct) {
                $this->pauseTimer($task, $sessionId);
            }

            return response()->json($this->details(DB::table('design_work_pauses')->find($id)), 201);
        });
    }

    private function requireSupervisor(array $current, object $task): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalSession::CREATIVE_LEADERS, true), 403);
        $assignee = DB::table('user_roles')->where('user_id', $task->designer_id)->value('role');
        abort_unless($assignee !== null && $this->accounts->canManage($current['role'], $assignee), 403);
    }

    private function requireActive(object $task, int $session): void
    {
        $active = DB::table('design_work_sessions')->where(['id' => $session, 'design_request_id' => $task->id])
            ->lockForUpdate()->value('active_designer_id');
        abort_unless($task->status === 'working' && $active === $task->designer_id, 409);
    }

    private function pauseTimer(object $task, int $session): void
    {
        $this->timer->stop($session, 'paused_by_leader');
        DB::table('design_requests')->where('id', $task->id)->update(['status' => 'paused']);
    }

    private function details(object $pause): array
    {
        $result = (array) $pause;
        unset($result['action_key']);

        return $result;
    }
}
