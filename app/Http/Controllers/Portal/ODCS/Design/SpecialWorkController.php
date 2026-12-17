<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignMilestoneStatus;
use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\SpecialDesignWork;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class SpecialWorkController
{
    public function __construct(private PortalSession $sessions, private SpecialDesignWork $work) {}

    public function grant(Request $request, string $category, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->grant($actor, $category, $account, $request->isMethod('delete')));

        return response()->noContent();
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$result, $created] = $this->work->store($actor, fn () => $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:external,big_project'],
                'title' => ['required', 'string', 'max:180'], 'brief' => ['required', 'string', 'max:10000'],
                'category' => ['required_if:kind,external', 'prohibited_unless:kind,external', 'string', 'max:80'],
                'requires_ceo_acc' => ['prohibited_unless:kind,big_project', 'boolean']]));

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function show(Request $request, int $project): JsonResponse
    {
        return response()->json($this->work->details($this->sessions->currentActor($request), $project))
            ->header('Cache-Control', 'private, no-store');
    }

    public function clientAcc(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->clientAcc($actor, $project));

        return response()->noContent();
    }

    public function milestone(Request $request, int $project, ?int $milestone = null): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $project, $milestone): JsonResponse {
            abort_unless($this->work->leader($current), 403);
            $work = $this->work->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            abort_if($work->closed_at !== null, 409);
            $rules = ['title' => ['required', 'string', 'max:180'], 'target' => ['nullable', 'date_format:Y-m-d'], 'designer_id' => ['nullable', 'integer', 'min:1']];
            $input = $request->validate($rules + ($milestone === null ? [] : ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]));
            $values = array_intersect_key($input, $rules) + ['target' => null, 'designer_id' => null];
            abort_if($values['designer_id'] !== null && ! $this->work->designer((int) $values['designer_id']), 422);
            $table = DB::table('design_special_milestones');
            if ($milestone === null) {
                $id = $table->insertGetId($values + ['project_id' => $project]);

                return response()->json(['id' => $id, 'revision' => 1], 201);
            }
            $query = $table->where(['project_id' => $project, 'id' => $milestone]);
            $old = (clone $query)->first();
            abort_if($old === null, 404);
            abort_unless($old->revision === (int) $input['revision'], 409);
            DB::table('design_special_milestone_history')->insert(['milestone_id' => $milestone, 'actor_id' => $current->user->id,
                'designer_id' => $old->designer_id, 'title' => $old->title, 'target' => $old->target, 'revision' => $old->revision, 'reason' => $input['reason'], 'created_at' => now()]);
            abort_if($old->status === DesignMilestoneStatus::Completed->value, 409);
            $revision = $old->revision + 1;
            DB::table('design_milestone_allocations')->where('milestone_id', $milestone)->whereNull('released_at')
                ->where('work_date', '>', now('Asia/Jakarta')->toDateString())->update(['released_at' => now()]);
            $query->update($values + ['revision' => $revision, 'status' => DesignMilestoneStatus::Planned->value, 'estimated_minutes' => null]);

            return response()->json(['id' => $milestone, 'revision' => $revision]);
        });
    }

    public function milestoneAction(Request $request, int $project, int $milestone, string $action, PortalDesignPlanning $planning): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $project, $milestone, $action, $planning): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && ($action === 'estimate' || $this->work->leader($current)), 403);
            $work = $this->work->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            abort_if($work->closed_at !== null, 409);
            $query = DB::table('design_special_milestones')->where(['project_id' => $project, 'id' => $milestone]);
            $item = (clone $query)->lockForUpdate()->first();
            abort_if($item === null, 404);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($action === 'estimate' ? [
                'minutes' => ['required', 'integer', 'between:1,30000'],
            ] : []));
            if ($action === 'estimate') {
                abort_unless($item->designer_id === $current->user->id && $this->work->designer($item->designer_id), 403);
            }
            abort_unless($item->revision === (int) $input['revision'], 409);
            $revision = $item->revision + 1;
            if ($action === 'estimate') {
                abort_unless(in_array($item->status, [DesignMilestoneStatus::Planned->value, DesignMilestoneStatus::Estimated->value], true), 409);
                $changes = ['status' => DesignMilestoneStatus::Estimated->value, 'estimated_minutes' => (int) $input['minutes']];
            } elseif ($action === 'confirm') {
                abort_unless($item->status === DesignMilestoneStatus::Estimated->value && $item->target !== null && $item->designer_id !== null && $this->work->designer($item->designer_id), 409);
                $planning->lockDesigner($item->designer_id);
                $slots = $planning->revisionSlots($item->designer_id, $item->estimated_minutes, true);
                abort_if($slots === [] || array_key_last($slots) > $item->target, 409, 'Confirmed hours do not fit before the target.');
                foreach ($slots as $day => $minutes) {
                    DB::table('design_milestone_allocations')->insert(['milestone_id' => $milestone, 'revision' => $revision,
                        'designer_id' => $item->designer_id, 'work_date' => $day, 'minutes' => $minutes]);
                }
                $changes = ['status' => DesignMilestoneStatus::Confirmed->value];
            } else {
                abort_unless($action === 'finish' && $item->status === DesignMilestoneStatus::Confirmed->value, 409);
                DB::table('design_milestone_allocations')->where('milestone_id', $milestone)->whereNull('released_at')
                    ->where('work_date', '>', now('Asia/Jakarta')->toDateString())->update(['released_at' => now()]);
                $changes = ['status' => DesignMilestoneStatus::Completed->value];
            }
            $query->update($changes + ['revision' => $revision]);

            return response()->json(['status' => $changes['status'], 'revision' => $revision]);
        });
    }

    public function ceoDecision(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->ceoDecision($actor, $project, fn () => $request->validate(['decision' => ['required', 'in:approved,changes_requested'], 'reference' => ['required', 'string', 'max:1000']])));

        return response()->noContent();
    }

    public function close(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->close($actor, $project, fn () => $request->validate(['handoff_reference' => ['required', 'string', 'max:1000']])['handoff_reference']));

        return response()->noContent();
    }
}
