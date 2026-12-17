<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignMilestoneStatus;
use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class SpecialWorkController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function grant(Request $request, string $category, int $account): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $category, $account): void {
            abort_unless($this->leader($current), 403);
            $revoke = $request->isMethod('delete');
            $key = ['designer_id' => $account, 'category' => $category];
            if ($revoke) {
                DB::table('design_external_grants')->where($key)->whereNull('revoked_at')->update(['revoked_at' => now(), 'changed_by' => $current->user->id]);

                return;
            }
            abort_unless($this->externalCategory($category) && $this->designer($account), 422);
            DB::table('design_external_grants')->updateOrInsert($key, ['granted_at' => now(), 'revoked_at' => null, 'changed_by' => $current->user->id]);
        });

        return response()->noContent();
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed, 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:external,big_project'],
                'title' => ['required', 'string', 'max:180'], 'brief' => ['required', 'string', 'max:10000'],
                'category' => ['required_if:kind,external', 'prohibited_unless:kind,external', 'string', 'max:80'],
                'requires_ceo_acc' => ['prohibited_unless:kind,big_project', 'boolean']]);
            $actor = $current->user->id;
            $category = $input['category'] ?? null;
            abort_unless($input['kind'] === 'external' ? $this->allowedExternal($current, $category) : $this->leader($current), 403);
            $key = ['created_by' => $actor, 'action_key' => strtolower($input['key'])];
            $details = ['kind' => $input['kind'], 'title' => $input['title'], 'brief' => $input['brief'], 'category' => $category,
                'requires_ceo_acc' => (int) ($input['requires_ceo_acc'] ?? false)];
            $old = DB::table('design_special_work')->where($key)->first(['id', ...array_keys($details)]);
            if ($old !== null) {
                abort_unless(array_intersect_key((array) $old, $details) === $details, 409);

                return response()->json(['id' => $old->id]);
            }
            $id = DB::table('design_special_work')->insertGetId($key + $details + ['created_at' => now()]);

            return response()->json(['id' => $id], 201);
        });
    }

    public function show(Request $request, int $project): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $work = $this->work($project);
        $leader = $this->leader($current);
        $actor = $current->user->id;
        $tasks = DB::table('design_special_milestones')->where('project_id', $project);
        if (! $leader) {
            if ($work->kind === 'external') {
                abort_unless($work->created_by === $actor && in_array($current->roleValue(), PortalDesignRequestAccess::DESIGNER_ROLES, true), 404);
            } else {
                abort_unless(in_array($current->roleValue(), PortalDesignRequestAccess::DESIGNER_ROLES, true) && (clone $tasks)->where('designer_id', $actor)->exists(), 404);
                $tasks->where('designer_id', $actor);
            }
        }
        $milestones = $tasks->orderBy('id')->get();
        if ($leader) {
            $history = DB::table('design_special_milestone_history')->whereIn('milestone_id', $milestones->pluck('id'))->orderBy('revision')->get()->groupBy('milestone_id');
            $milestones->each(function (object $milestone) use ($history): void {
                $milestone->history = $history->get($milestone->id, []);
            });
        }

        return response()->json(['id' => $project, 'kind' => $work->kind, 'title' => $work->title, 'brief' => $work->brief,
            'client_approved_at' => $work->client_approved_at, 'milestones' => $milestones,
            'status' => $work->closed_at === null ? 'open' : 'completed'] + ($leader ? [
                'requires_ceo_acc' => (bool) $work->requires_ceo_acc, 'handoff_reference' => $work->handoff_reference,
                'ceo_decisions' => DB::table('design_project_decisions')->where('project_id', $project)->orderBy('id')->get(),
            ] : []))->header('Cache-Control', 'private, no-store');
    }

    public function clientAcc(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($project): void {
            $work = $this->work($project, lock: true);
            abort_unless($work->kind === 'external' && $work->created_by === $current->user->id, 404);
            abort_unless($this->allowedExternal($current, $work->category), 403);
            if ($work->client_approved_at === null) {
                DB::table('design_special_work')->where('id', $project)->update(['client_approved_at' => now()]);
            }
        });

        return response()->noContent();
    }

    public function milestone(Request $request, int $project, ?int $milestone = null): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $project, $milestone): JsonResponse {
            abort_unless($this->leader($current), 403);
            $work = $this->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            abort_if($work->closed_at !== null, 409);
            $rules = ['title' => ['required', 'string', 'max:180'], 'target' => ['nullable', 'date_format:Y-m-d'], 'designer_id' => ['nullable', 'integer', 'min:1']];
            $input = $request->validate($rules + ($milestone === null ? [] : ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]));
            $values = array_intersect_key($input, $rules) + ['target' => null, 'designer_id' => null];
            abort_if($values['designer_id'] !== null && ! $this->designer((int) $values['designer_id']), 422);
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
            abort_unless($current->state === PortalAccessState::Completed && ($action === 'estimate' || $this->leader($current)), 403);
            $work = $this->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            abort_if($work->closed_at !== null, 409);
            $query = DB::table('design_special_milestones')->where(['project_id' => $project, 'id' => $milestone]);
            $item = (clone $query)->lockForUpdate()->first();
            abort_if($item === null, 404);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($action === 'estimate' ? [
                'minutes' => ['required', 'integer', 'between:1,30000'],
            ] : []));
            if ($action === 'estimate') {
                abort_unless($item->designer_id === $current->user->id && $this->designer($item->designer_id), 403);
            }
            abort_unless($item->revision === (int) $input['revision'], 409);
            $revision = $item->revision + 1;
            if ($action === 'estimate') {
                abort_unless(in_array($item->status, [DesignMilestoneStatus::Planned->value, DesignMilestoneStatus::Estimated->value], true), 409);
                $changes = ['status' => DesignMilestoneStatus::Estimated->value, 'estimated_minutes' => (int) $input['minutes']];
            } elseif ($action === 'confirm') {
                abort_unless($item->status === DesignMilestoneStatus::Estimated->value && $item->target !== null && $item->designer_id !== null && $this->designer($item->designer_id), 409);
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
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $project): void {
            abort_unless($this->leader($current), 403);
            $work = $this->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            abort_if($work->closed_at !== null, 409);
            $input = $request->validate(['decision' => ['required', 'in:approved,changes_requested'], 'reference' => ['required', 'string', 'max:1000']]);
            if ($input['decision'] === 'approved') {
                $tasks = DB::table('design_special_milestones')->where('project_id', $project);
                abort_if(! (clone $tasks)->exists() || $tasks->where('status', '<>', DesignMilestoneStatus::Completed->value)->exists(), 409, 'Finish the project milestones before recording final approval.');
            }
            $last = DB::table('design_project_decisions')->where('project_id', $project)->latest('id')->first();
            if ($last?->decision !== $input['decision'] || $last->reference !== $input['reference']) {
                DB::table('design_project_decisions')->insert($input + ['project_id' => $project, 'actor_id' => $current->user->id, 'recorded_at' => now()]);
            }
        });

        return response()->noContent();
    }

    public function close(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $project): void {
            abort_unless($this->leader($current), 403);
            $work = $this->work($project, lock: true);
            abort_unless($work->kind === 'big_project', 404);
            $reference = $request->validate(['handoff_reference' => ['required', 'string', 'max:1000']])['handoff_reference'];
            if ($work->closed_at !== null) {
                abort_unless($work->handoff_reference === $reference, 409);

                return;
            }
            $tasks = DB::table('design_special_milestones')->where('project_id', $project);
            abort_if(! (clone $tasks)->exists() || $tasks->where('status', '<>', DesignMilestoneStatus::Completed->value)->exists(), 409, 'Finish the project milestones first.');
            $decision = DB::table('design_project_decisions')->where('project_id', $project)->latest('id')->value('decision');
            abort_if(($work->requires_ceo_acc && $decision !== 'approved') || $decision === 'changes_requested', 409, 'Record final CEO approval first.');
            DB::table('design_special_work')->where('id', $project)->update(['handoff_reference' => $reference, 'closed_by' => $current->user->id, 'closed_at' => now()]);
        });

        return response()->noContent();
    }

    private function work(int $id, bool $lock = false): object
    {
        $row = DB::table('design_special_work')->where('id', $id)->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($row === null, 404);

        return $row;
    }

    private function leader(PortalActor $current): bool
    {
        return $current->state === PortalAccessState::Completed && in_array($current->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true);
    }

    private function designer(int $id): bool
    {
        return $this->accounts->activeAccounts()->where('users.id', $id)->whereIn('user_roles.role', PortalDesignRequestAccess::DESIGNER_ROLES)->exists();
    }

    private function externalCategory(string $category): bool
    {
        return in_array($category, (array) config('app.development_design_external_categories', []), true);
    }

    private function allowedExternal(PortalActor $current, string $category): bool
    {
        return $current->state === PortalAccessState::Completed && in_array($current->roleValue(), PortalDesignRequestAccess::DESIGNER_ROLES, true)
            && $this->externalCategory($category) && DB::table('design_external_grants')->where(['designer_id' => $current->user->id, 'category' => $category])->whereNull('revoked_at')->exists();
    }
}
