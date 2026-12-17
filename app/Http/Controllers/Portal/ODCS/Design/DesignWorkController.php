<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignOutputReviews;
use App\Services\Design\DesignOutputs;
use App\Services\Design\DesignRequestStatus;
use App\Services\Design\DesignUrgency;
use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Design\ReassignDesignWork;
use App\Services\Design\StartDesignWork;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class DesignWorkController
{
    public function __construct(
        private PortalSession $sessions,
        private ReassignDesignWork $reassignWork,
        private DesignOutputReviews $reviews,
        private PortalDesignRequestAccess $access,
        private PortalDesignPlanning $planning,
        private DesignOutputs $outputs,
        private StartDesignWork $startWork,
        private DesignUrgency $urgency,
    ) {}

    public function start(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $current) => $this->state($this->startWork->start($current->toSessionArray(), $design)));
    }

    public function requestUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$result, $created] = $this->urgency->request($actor, $design, fn () => $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason']);

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function decideUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->urgency->decide($actor, $design, fn () => $request->validate(['decision' => ['required', 'in:move,after_next,reject'],
                'position' => ['required_if:decision,move', 'prohibited_unless:decision,move', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']])),
        ));
    }

    public function reassign(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'designer_id' => $this->reassignWork->byLeader($actor, $design, fn () => $request->validate(['key' => ['required', 'uuid'], 'expected_designer' => ['required', 'integer', 'min:1'],
                'designer_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'in:leave,illness']])),
        ]));
    }

    public function submitOutput(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$task, $version, $created] = $this->outputs->submit($actor, $design, fn () => $request->validate(['key' => ['required', 'uuid'], 'output' => ['required', 'string', 'max:10000'],
                'file' => ['sometimes', 'required', 'file', 'max:10240', 'mimes:png,jpg,jpeg,webp,pdf,txt']]));

            return $this->state($task, $version, $created ? 201 : 200);
        });
    }

    public function review(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Spv, 403);
            $task = $this->access->task($design, lock: true);
            $reviewer = $current->user->id;
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'], 'decision' => ['required', 'in:approve,revise'],
                'reason' => ['required_if:decision,revise', 'nullable', 'string', 'max:4000'],
            ]);
            [$reviewed, $version] = $this->reviews->reviewBySupervisor($design, $task, $reviewer, $input);

            return $this->state($reviewed, $version);
        });
    }

    public function estimateMinor(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            $this->planning->lockDesigner($current->user->id);
            $task = $this->access->lockAssignedTask($current, $design);
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'minutes' => ['required', 'integer', 'min:1', 'max:37800'],
                'can_split' => ['required', 'boolean'],
            ]);
            $version = (int) $input['version'];
            $minutes = (int) $input['minutes'];
            $canSplit = (bool) $input['can_split'];
            $key = ['design_request_id' => $design, 'version' => $version];
            $existing = DB::table('design_revision_work')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->estimated_by === $task->designer_id && $existing->estimated_minutes === $minutes
                    && (bool) $existing->can_split === $canSplit, 409);

                return response()->json($existing);
            }
            $latest = DB::table('design_orderer_reviews')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->first();
            abort_unless($task->status === DesignRequestStatus::MinorEstimate->value && $latest?->version === $version && $latest->outcome === 'minor_in_quota', 409);
            $slots = $this->planning->revisionSlots($task->designer_id, $minutes, $canSplit);
            abort_if($slots === [], 409, 'The revision does not fit without displacing reserved capacity.');
            $revision = DB::table('design_revision_work')->insertGetId($key + [
                'estimated_by' => $task->designer_id, 'estimated_minutes' => $minutes, 'can_split' => $canSplit,
                'ready_at' => now(), 'planned_start_date' => array_key_first($slots), 'estimated_date' => array_key_last($slots),
            ]);
            $allocations = [];
            foreach ($slots as $date => $duration) {
                $allocations[] = ['revision_id' => $revision, 'work_date' => $date, 'minutes' => $duration];
            }
            DB::table('design_revision_allocations')->insert($allocations);
            DB::table('design_requests')->where('id', $design)->update(['status' => DesignRequestStatus::MinorQueued->value]);

            return response()->json(DB::table('design_revision_work')->find($revision), 201);
        });
    }

    public function reviewOrderer(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed, 403);
            $task = $this->access->task($design, lock: true);
            $reviewer = $current->user->id;
            abort_unless($task->user_id === $reviewer, 404);
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'decision' => ['required', 'in:approve,revise'],
                'revision_kind' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'in:minor,major'],
                'reason' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'string', 'max:4000'],
            ]);
            [$reviewed, $version] = $this->reviews->reviewByOrderer($design, $task, $reviewer, $input);

            return $this->state($reviewed, $version);
        });
    }

    public function outputFile(Request $request, int $design, int $version): Response
    {
        [$bytes, $filename] = $this->outputs->file($this->sessions->currentActor($request), $design, $version);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function outputs(Request $request, int $design): JsonResponse
    {
        return response()->json($this->outputs->visible($this->sessions->currentActor($request), $design));
    }

    public function timing(Request $request, int $design): JsonResponse
    {
        $task = $this->access->readable($this->sessions->currentActor($request), $design);
        $sessions = DB::table('design_work_sessions')->where('design_request_id', $design)->orderByDesc('id')
            ->paginate(25, ['id', 'designer_id', 'kind', 'started_at', 'ended_at', 'end_reason', 'trigger_design_id', 'revision_id']);

        return response()->json($this->fields($task) + ['work_sessions' => $sessions]);
    }

    private function state(object $task, ?int $version = null, int $status = 200): JsonResponse
    {
        return response()->json($this->fields($task) + ['output_version' => $version], $status);
    }

    private function fields(object $task): array
    {
        return [
            'id' => $task->id, 'status' => $task->status, 'first_started_at' => $task->first_started_at, 'sla_due_at' => $task->sla_due_at,
            'first_delivered_at' => $task->first_delivered_at, 'first_delivered_version' => $task->first_delivered_version,
            'sla_met' => $task->first_delivered_at === null ? null : $task->first_delivered_at <= $task->sla_due_at,
        ];
    }
}
