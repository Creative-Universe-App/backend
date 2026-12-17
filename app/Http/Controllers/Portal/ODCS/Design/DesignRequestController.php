<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\AcceptDesignBrief;
use App\Services\Design\DesignRequestStatus;
use App\Services\Design\PortalDesignBriefs;
use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class DesignRequestController
{
    public function __construct(
        private PortalSession $sessions,
        private AcceptDesignBrief $acceptBrief,
        private PortalDesignPlanning $planning,
        private PortalDesignRequestAccess $access,
        private PortalDesignBriefs $briefs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        $status = $request->validate(['status' => ['sometimes', 'required', Rule::in(array_column(DesignRequestStatus::cases(), 'value'))]])['status'] ?? null;
        $list = $this->access->withBrief($this->access->visible($current))
            ->when($status !== null, fn (Builder $query) => $query->where('requests.status', $status))
            ->orderByDesc('requests.id')->paginate(25, ['requests.id', 'requests.status', 'requests.designer_id', 'briefs.title', 'requests.target_date']);

        return response()->json($list);
    }

    public function estimate(Request $request, int $draft): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($draft): JsonResponse {
            $owner = $this->access->owner($current);
            $row = $this->draft($draft, $owner);
            abort_if(DB::table('design_requests')->where('draft_id', $draft)->exists(), 409);
            $plan = $this->briefs->plan($row, $owner);
            $earliest = $plan['earliest_date'];

            return response()->json([
                'earliest_date' => $earliest,
                'manual_feasible' => $row->requested_date === null ? null : $earliest !== null && $row->requested_date >= $earliest,
            ]);
        });
    }

    public function submit(Request $request, int $draft): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $draft): JsonResponse {
            $owner = $this->access->owner($current);
            $row = $this->draft($draft, $owner);
            $revision = (int) $request->validate(['revision' => ['required', 'integer', 'min:1']])['revision'];
            abort_unless($row->revision === $revision, 409);
            $existing = DB::table('design_requests')->where('draft_id', $draft)->value('id');
            if ($existing !== null) {
                return $this->result($this->access->find($existing));
            }
            abort_if(DB::table('design_handoffs as handoffs')->join('design_requests as tasks', 'tasks.id', '=', 'handoffs.design_request_id')
                ->join('design_request_drafts as owners', 'owners.id', '=', 'tasks.draft_id')->where('owners.user_id', $owner)
                ->whereNotNull('handoffs.confirmed_at')->whereNull('handoffs.stars')->exists(), 409, 'Rate the completed Design task before submitting a new request.');
            $id = $this->briefs->newRequest($row, $owner);

            return $this->result($this->access->find($id), 201);
        });
    }

    public function show(Request $request, int $design): JsonResponse
    {
        $row = $this->participant($request, $design);
        $links = DB::table('design_replacement_proposals')->where('status', 'approved');

        return $this->result($row, extra: [
            'replaces_design_id' => (clone $links)->where('replacement_design_id', $design)->value('original_design_id'),
            'replacement_design_id' => $links->where('original_design_id', $design)->value('replacement_design_id'),
        ]);
    }

    public function returnBrief(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->briefs->returnBrief($actor, $design, fn (): array => $request->validate([
                'brief_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:4000'],
            ])),
        ));
    }

    public function resubmit(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->briefs->resubmit($actor, $design, fn (?string $mode): array => $request->validate([
                'brief_version' => ['required', 'integer', 'min:1'], 'title' => ['required', 'string', 'max:255'],
                'brief' => ['required', 'string'],
                'reference_links' => ['sometimes', 'array', 'list'],
                'reference_links.*' => ['required', 'url:http,https', 'max:2048'],
                'requested_date' => ['sometimes', 'required', Rule::prohibitedIf($mode !== 'manual'), 'date_format:Y-m-d'],
            ])),
        ));
    }

    public function briefs(Request $request, int $design): JsonResponse
    {
        $this->participant($request, $design);
        $versions = DB::table('design_request_briefs')->where('design_request_id', $design)->orderByDesc('version')
            ->paginate(25, ['version', 'title', 'brief', 'reference_links', 'author_id', 'created_at'])
            ->through(function (object $version): object {
                $version->reference_links = json_decode($version->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR);

                return $version;
            });

        return response()->json($versions);
    }

    public function history(Request $request, int $design): JsonResponse
    {
        $this->participant($request, $design);

        return response()->json(DB::table('design_request_events')->where('design_request_id', $design)->orderByDesc('id')
            ->paginate(25, ['kind', 'brief_version', 'actor_id', 'reason', 'created_at']));
    }

    public function updateTarget(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            $owner = $this->access->owner($current);
            $row = $this->access->find($design, lock: true);
            abort_unless($row->user_id === $owner, 404);
            abort_unless($row->status === DesignRequestStatus::Pending->value && $row->mode === 'manual', 409);
            $date = $request->validate(['requested_date' => ['required', 'date_format:Y-m-d']])['requested_date'];
            $plan = $this->planning->estimate($row->designer_id, $row->category_code, $design);
            DB::table('design_requests')->where('id', $design)->update(['requested_date' => $date, 'target_date' => $this->briefs->target($plan, $date)]);

            return $this->result($this->access->find($design));
        });
    }

    public function requestTargetChange(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            $owner = $this->access->owner($current);
            $task = $this->access->find($design, lock: true);
            abort_unless($task->user_id === $owner, 404);
            $input = $request->validate([
                'key' => ['required', 'uuid'], 'requested_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:2000'],
            ]);
            $changes = DB::table('design_target_changes')->where('design_request_id', $design);
            $key = strtolower($input['key']);
            $existing = (clone $changes)->where('action_key', $key)->first();
            if ($existing !== null) {
                abort_unless($existing->requested_date === $input['requested_date'] && $existing->reason === $input['reason'], 409);

                return response()->json(['id' => $existing->id, 'status' => $existing->status, 'previous_target' => $existing->previous_target]);
            }
            abort_unless($task->status === DesignRequestStatus::Queued->value && $task->accepted_at !== null && $task->target_date !== null, 409);
            abort_if($task->target_date === $input['requested_date'] || (clone $changes)->where('status', 'pending')->exists(), 409);
            $id = DB::table('design_target_changes')->insertGetId([
                'design_request_id' => $design, 'requested_by' => $owner, 'action_key' => $key, 'previous_target' => $task->target_date,
                'requested_date' => $input['requested_date'], 'reason' => $input['reason'], 'created_at' => now(),
            ]);

            return response()->json(['id' => $id, 'status' => 'pending', 'previous_target' => $task->target_date], 201);
        });
    }

    public function decideTargetChange(Request $request, int $design, int $change): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design, $change): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $current->isCreativeLeader(), 403);
            $decision = $request->validate(['decision' => ['required', 'in:approved,rejected']])['decision'];
            $task = $this->access->find($design, lock: true);
            $row = DB::table('design_target_changes')->where(['id' => $change, 'design_request_id' => $design])->first();
            abort_if($row === null, 404);
            $actor = $current->user->id;
            if ($row->status !== 'pending') {
                abort_unless($row->status === $decision && $row->decided_by === $actor, 409);

                return response()->json(['id' => $change, 'status' => $decision]);
            }
            if ($decision === 'approved') {
                abort_unless($task->status === DesignRequestStatus::Queued->value && $task->target_date === $row->previous_target, 409);
                $lastReserved = DB::table('design_request_allocations')->where('design_request_id', $design)->max('work_date');
                abort_if($lastReserved === null || $row->requested_date < $lastReserved, 409, 'The new target would require a different allocation.');
                DB::table('design_requests')->where('id', $design)->update(['target_date' => $row->requested_date]);
            }
            DB::table('design_target_changes')->where('id', $change)->update(['status' => $decision, 'decided_by' => $actor, 'decided_at' => now()]);

            return response()->json(['id' => $change, 'status' => $decision]);
        });
    }

    public function accept(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $design): JsonResponse {
            $this->planning->lockDesigner($current->user->id);
            $row = $this->access->assigned($current, $design, lock: true);
            $expected = $request->validate(['brief_version' => ['sometimes', 'required', 'integer', 'min:1']])['brief_version'] ?? 1;
            $accepted = $this->acceptBrief->accept($design, $row, (int) $expected);

            return $this->result($accepted ? $this->access->find($design) : $row);
        });
    }

    private function draft(int $id, int $owner): object
    {
        $draft = DB::table('design_request_drafts')->where('user_id', $owner)->find($id);
        abort_if($draft === null, 404);

        return $draft;
    }

    private function participant(Request $request, int $design): object
    {
        $current = $this->sessions->currentActor($request);

        return $this->access->find($design, $this->access->visible($current));
    }

    private function result(object $row, int $status = 200, array $extra = []): JsonResponse
    {
        $ratedDesign = DB::table('design_replacement_proposals')->where('original_design_id', $row->id)->whereNotNull('replacement_design_id')
            ->latest('id')->value('replacement_design_id') ?? $row->id;

        return response()->json([
            'id' => $row->id, 'status' => $row->status, 'brief_version' => $row->brief_version, 'title' => $row->title, 'brief' => $row->brief,
            'reference_links' => json_decode($row->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'mode' => $row->mode, 'requested_date' => $row->requested_date, 'target_date' => $row->target_date,
            'designer_id' => $row->designer_id, 'category_code' => $row->category_code, 'conversation_id' => $row->conversation_id,
            'rating' => DB::table('design_handoffs')->where('design_request_id', $ratedDesign)->value('stars'),
        ] + $extra, $status);
    }
}
