<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\PortalDesignBriefs;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Design\PortalDesignTimer;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DesignCancellationController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalDesignRequestAccess $access,
        private PortalDesignTimer $timer,
        private PortalDesignBriefs $briefs,
        private PortalNotificationStore $notifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $leader = in_array($current['role'], PortalSession::CREATIVE_LEADERS, true);
        $input = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'in:pending,approved,rejected,superseded'],
        ]);
        $tasks = $leader ? $this->access->requests() : $this->access->visible($current);
        $queue = $tasks->join('design_cancellations as cancellations', 'cancellations.design_request_id', '=', 'requests.id')
            ->when(isset($input['design_id']), fn (Builder $query) => $query->where('requests.id', $input['design_id']))
            ->when(isset($input['status']), fn (Builder $query) => $query->where('cancellations.status', $input['status']));

        return response()->json($queue->orderByDesc('cancellations.id')->paginate(25, ['cancellations.*'])
            ->through($this->details(...)));
    }

    public function requestCancellation(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, leader: false);
    }

    public function cancel(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, leader: true);
    }

    public function decide(Request $request, int $design, int $cancellation): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $cancellation): JsonResponse {
            $this->requireLeader($current);
            $task = $this->access->task($design, lock: true);
            abort_if($task->accepted_at === null, 409);
            $input = $request->validate([
                'decision' => ['required', 'in:approved,rejected'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);
            $actor = $current['user']->id;
            $reason = $input['reason'] ?? null;
            $query = DB::table('design_cancellations')->where(['id' => $cancellation, 'design_request_id' => $design, 'source' => 'owner']);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 404);
            if ($row->status !== 'pending') {
                abort_unless($row->status === $input['decision'] && $row->decided_by === $actor && $row->decision_reason === $reason, 409);

                return response()->json($this->details($row));
            }
            $this->requireOpen($task);
            $query->update(['status' => $input['decision'], 'decided_by' => $actor, 'decision_reason' => $reason, 'decided_at' => now()]);
            if ($input['decision'] === 'approved') {
                $this->close($task, $actor, $cancellation, $reason ?? $row->reason);
            } else {
                $this->notifications->designEvent($design, $cancellation, PortalNotificationStore::DESIGN_CANCELLATION_REJECTED, $task->user_id);
            }

            return response()->json($this->details($query->first()));
        });
    }

    private function open(Request $request, int $design, bool $leader): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $leader): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            if ($leader) {
                $this->requireLeader($current);
            }
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            abort_unless($leader || $task->user_id === $actor, 404);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:4000']]);
            $key = ['design_request_id' => $design, 'action_key' => strtolower($input['key'])];
            $source = $leader ? 'leader' : 'owner';
            $reason = $input['reason'] ?? null;
            $existing = DB::table('design_cancellations')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->source === $source && $existing->opened_by === $actor && $existing->reason === $reason, 409);

                return response()->json($this->details($existing));
            }
            $this->requireOpen($task);
            abort_if($leader && $task->accepted_at === null, 409);
            $immediate = $leader || $task->accepted_at === null;
            if (! $immediate) {
                abort_if(DB::table('design_cancellations')->where(['design_request_id' => $design, 'status' => 'pending'])
                    ->lockForUpdate()->value('id') !== null, 409);
            }
            $at = now();
            $id = DB::table('design_cancellations')->insertGetId($key + [
                'opened_by' => $actor, 'source' => $source, 'reason' => $reason, 'opened_at' => $at,
                'status' => $immediate ? 'approved' : 'pending', 'decided_at' => $immediate ? $at : null, 'decided_by' => $immediate ? $actor : null,
            ]);
            if ($immediate) {
                $this->close($task, $actor, $id, $reason);
            }

            return response()->json($this->details(DB::table('design_cancellations')->find($id)), 201);
        });
    }

    private function requireLeader(array $current): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalSession::CREATIVE_LEADERS, true), 403);
    }

    private function requireOpen(object $task): void
    {
        abort_if(in_array($task->status, ['completed', 'cancelled'], true), 409);
    }

    private function close(object $task, int $actor, int $cancellation, ?string $reason): void
    {
        $active = DB::table('design_work_sessions')->where('design_request_id', $task->id)->whereNotNull('active_designer_id')
            ->lockForUpdate()->value('id');
        if ($active !== null) {
            $this->timer->stop($active, 'task_cancelled');
        }
        DB::table('design_requests')->where('id', $task->id)->update(['status' => 'cancelled']);
        DB::table('design_replacement_proposals')->where(['original_design_id' => $task->id, 'status' => 'pending'])
            ->update(['status' => 'superseded', 'decided_at' => now()]);
        DB::table('design_cancellations')->where(['design_request_id' => $task->id, 'status' => 'pending'])
            ->update(['status' => 'superseded', 'decided_at' => now()]);
        $this->briefs->record($task->id, $task->brief_version, $actor, 'cancelled', $reason);
        $recipients = array_diff([$task->user_id, $task->designer_id], [$actor]);
        $this->notifications->designEvent($task->id, $cancellation, PortalNotificationStore::DESIGN_CANCELLED, $recipients);
    }

    private function details(object $cancellation): array
    {
        $result = (array) $cancellation;
        unset($result['action_key']);

        return $result;
    }
}
