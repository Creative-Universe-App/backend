<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Design\PortalDesignTimer;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class DesignWorkController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalDesignRequestAccess $access,
        private PortalDesignPlanning $planning,
        private PortalNotificationStore $notifications,
        private PortalDesignTimer $timer,
    ) {}

    public function start(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($design): JsonResponse {
            $this->planning->lockDesigner($current['user']->id);
            $task = $this->assigned($current, $design);
            $active = DB::table('design_work_sessions')->where('active_designer_id', $task->designer_id)->lockForUpdate()->first();
            if ($task->status === 'working' && $active?->design_request_id === $design) {
                return $this->state($task);
            }
            abort_if($active !== null, 409, 'The Designer already has an active timer.');
            abort_unless(in_array($task->status, ['queued', 'paused', 'spv_revision', 'minor_queued'], true) && $task->accepted_minutes > 0, 409);
            $this->requireNext($task);
            $revision = $this->activeMinor($design);
            $paused = $task->status === 'paused' ? DB::table('design_work_sessions')->where('design_request_id', $design)
                ->orderByDesc('id')->lockForUpdate()->first(['id', 'kind']) : null;
            $kind = match (true) {
                $paused !== null => $paused->kind,
                $task->status === 'spv_revision' => 'spv_revision',
                $revision !== null => 'orderer_revision',
                default => 'production',
            };
            $at = CarbonImmutable::now('UTC');
            $changes = ['status' => 'working'];
            if ($task->first_started_at === null) {
                $changes += ['first_started_at' => $at, 'sla_due_at' => $this->planning->dueAt($task->designer_id, $task->accepted_minutes, $at)];
            }
            $session = DB::table('design_work_sessions')->insertGetId([
                'design_request_id' => $design, 'designer_id' => $task->designer_id, 'active_designer_id' => $task->designer_id,
                'kind' => $kind, 'started_at' => $at, 'revision_id' => $revision?->id,
            ]);
            if ($paused !== null) {
                $this->timer->resume($paused->id, $session);
            }
            DB::table('design_requests')->where('id', $design)->update($changes);

            return $this->state($this->access->task($design));
        });
    }

    public function requestUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $task = $this->access->task($design, lock: true);
            abort_unless($task->user_id === $current['user']->id, 404);
            abort_unless($task->status === 'queued', 409);
            $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
            $requestRow = DB::table('design_urgent_requests')->where('design_request_id', $design)->first();
            if ($requestRow !== null) {
                abort_unless($requestRow->reason === $reason, 409);

                return response()->json(['id' => $requestRow->id, 'decision' => $requestRow->decision]);
            }
            $id = DB::table('design_urgent_requests')->insertGetId(['design_request_id' => $design, 'requested_by' => $current['user']->id,
                'reason' => $reason, 'created_at' => now()]);

            return response()->json(['id' => $id, 'decision' => null], 201);
        });
    }

    public function decideUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['manager', 'spv'], true), 403);
            $input = $request->validate(['decision' => ['required', 'in:move,after_next,reject'],
                'position' => ['required_if:decision,move', 'prohibited_unless:decision,move', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);
            $designer = $this->access->task($design)->designer_id;
            $this->planning->lockDesigner($designer);
            $task = $this->access->task($design, lock: true);
            $query = DB::table('design_urgent_requests')->where('design_request_id', $design);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $decision = $input['decision'];
            $position = isset($input['position']) ? (int) $input['position'] : null;
            $actor = $current['user']->id;
            if ($row->decision !== null) {
                abort_unless($row->decision === $decision && $row->decided_by === $actor && $row->position === $position && $row->decision_reason === $input['reason'], 409);

                return response()->json(['affected' => json_decode($row->affected, true, flags: JSON_THROW_ON_ERROR)]);
            }
            $affected = [];
            if ($decision !== 'reject') {
                abort_unless($task->status === 'queued' && $task->designer_id === $designer, 409);
                $order = DB::table('design_requests')->where(['designer_id' => $designer, 'accepted_quadrant' => $task->accepted_quadrant, 'status' => 'queued'])
                    ->orderByRaw('case when queue_position is null then 1 else 0 end')->orderBy('queue_position')
                    ->orderBy('accepted_at')->orderBy('target_date')->orderBy('id')->lockForUpdate()->get(['id', 'target_date']);
                $index = $order->search(fn (object $item): bool => $item->id === $design);
                $newIndex = $decision === 'after_next' ? 1 : $position - 1;
                abort_unless($index !== false && $newIndex < $index, 409);
                $affected = $order->slice($newIndex, $index - $newIndex)->values()->all();
                $items = $order->all();
                $item = array_splice($items, $index, 1);
                array_splice($items, $newIndex, 0, $item);
                foreach ($items as $rank => $queued) {
                    DB::table('design_requests')->where('id', $queued->id)->update(['queue_position' => $rank + 1]);
                }
            }
            $query->update(['decision' => $decision, 'decided_by' => $actor, 'position' => $position, 'decided_at' => now(),
                'decision_reason' => $input['reason'], 'affected' => json_encode($affected, JSON_THROW_ON_ERROR)]);

            return response()->json(['affected' => $affected]);
        });
    }

    public function reassign(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['manager', 'spv'], true), 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'expected_designer' => ['required', 'integer', 'min:1'],
                'designer_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'in:leave,illness']]);
            $actor = $current['user']->id;
            $old = (int) $input['expected_designer'];
            $new = (int) $input['designer_id'];
            abort_if($old === $new, 422);
            $this->planning->lockDesigner(min($old, $new));
            $this->planning->lockDesigner(max($old, $new));
            $task = $this->access->task($design, lock: true);
            $key = ['design_request_id' => $design, 'action_key' => strtolower($input['key'])];
            $prior = DB::table('design_reassignments')->where($key)->first();
            if ($prior !== null) {
                abort_unless($prior->actor_id === $actor && $prior->old_designer_id === $old && $prior->new_designer_id === $new && $prior->reason === $input['reason'], 409);

                return response()->json(['designer_id' => $prior->new_designer_id]);
            }
            abort_if($task->user_id === $new, 422);
            abort_unless($task->designer_id === $old && in_array($task->status, ['queued', 'working'], true) && $task->first_delivered_at === null
                && $task->accepted_minutes > 0 && $task->conversation_id !== null && ! DB::table('design_outputs')->where('design_request_id', $design)->exists(), 409);
            $plan = $this->planning->estimate($new, $task->category_code, $design, reserving: true, accepted: ['minutes' => $task->accepted_minutes, 'quadrant' => $task->accepted_quadrant]);
            abort_if($plan['slots'] === [], 409);
            $target = max($task->target_date, $plan['earliest_date']);
            $slots = DB::table('design_request_allocations')->where('design_request_id', $design);
            $snapshot = ['old_target' => $task->target_date, 'new_target' => $target, 'old_sla_due_at' => $task->sla_due_at,
                'old_slots' => (clone $slots)->orderBy('work_date')->pluck('minutes', 'work_date')->all(), 'new_slots' => $plan['slots']];
            $session = DB::table('design_work_sessions')->where(['design_request_id' => $design, 'active_designer_id' => $old])->lockForUpdate()->value('id');
            if ($session !== null) {
                $this->timer->stop($session, 'reassigned');
            }
            $slots->delete();
            foreach ($plan['slots'] as $date => $minutes) {
                DB::table('design_request_allocations')->insert(['design_request_id' => $design, 'work_date' => $date, 'minutes' => $minutes]);
            }
            DB::table('conversation_members')->where(['conversation_id' => $task->conversation_id, 'user_id' => $old])->delete();
            DB::table('conversation_members')->insertOrIgnore(['conversation_id' => $task->conversation_id, 'user_id' => $new]);
            DB::table('design_requests')->where('id', $design)->update(['designer_id' => $new, 'status' => 'queued', 'target_date' => $target,
                'first_started_at' => null, 'sla_due_at' => null, 'queue_position' => null]);
            DB::table('design_reassignments')->insert($key + ['actor_id' => $actor, 'old_designer_id' => $old, 'new_designer_id' => $new,
                'reason' => $input['reason'], 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return response()->json(['designer_id' => $new]);
        });
    }

    public function submitOutput(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            $task = $this->assigned($current, $design);
            $input = $request->validate(['key' => ['required', 'uuid'], 'output' => ['required', 'string', 'max:10000'],
                'file' => ['sometimes', 'required', 'file', 'max:10240', 'mimes:png,jpg,jpeg,webp,pdf,txt']]);
            $file = $input['file'] ?? null;
            $bytes = $file?->getContent();
            $filename = $file === null ? null : substr(preg_replace('/[^a-zA-Z0-9_.-]/', '_', $file->getClientOriginalName()), 0, 180);
            $key = strtolower($input['key']);
            $outputs = DB::table('design_outputs')->where('design_request_id', $design);
            $existing = (clone $outputs)->where('submit_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->author_id === $task->designer_id && $existing->output === $input['output'], 409);
                $saved = DB::table('design_output_files')->where(['design_request_id' => $design, 'version' => $existing->version])->first();
                abort_unless($file === null ? $saved === null : $saved !== null && $saved->filename === $filename && hash_equals($saved->content_hash, hash('sha256', $bytes)), 409);

                return $this->state($task, $existing->version);
            }
            abort_unless($task->status === 'working', 409);
            $active = DB::table('design_work_sessions')->where(['design_request_id' => $design, 'active_designer_id' => $task->designer_id])->lockForUpdate()->first();
            abort_if($active === null, 409);
            $version = 1 + (int) $outputs->orderByDesc('version')->lockForUpdate()->value('version');
            $at = now();
            DB::table('design_outputs')->insert([
                'design_request_id' => $design, 'version' => $version, 'author_id' => $task->designer_id,
                'submit_key' => $key, 'output' => $input['output'], 'submitted_at' => $at,
            ]);
            if ($file !== null) {
                DB::table('design_output_files')->insert(['design_request_id' => $design, 'version' => $version, 'filename' => $filename,
                    'content_hash' => hash('sha256', $bytes), 'contents' => base64_encode($bytes)]);
            }
            $this->timer->stop($active->id, 'output_submitted');
            DB::table('design_requests')->where('id', $design)->update(['status' => 'spv_review']);

            return $this->state($this->access->task($design), $version, 201);
        });
    }

    public function review(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'spv', 403);
            $task = $this->access->task($design, lock: true);
            $reviewer = $current['user']->id;
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'], 'decision' => ['required', 'in:approve,revise'],
                'reason' => ['required_if:decision,revise', 'nullable', 'string', 'max:4000'],
            ]);
            $version = (int) $input['version'];
            $reason = $input['reason'] ?? null;
            $key = ['design_request_id' => $design, 'version' => $version];
            abort_if(DB::table('design_outputs')->where($key)->lockForUpdate()->value('version') === null, 404);
            $existing = DB::table('design_output_reviews')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->reviewer_id === $reviewer && $existing->decision === $input['decision'] && $existing->reason === $reason, 409);

                return $this->state($task, $version);
            }
            $latest = DB::table('design_outputs')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->value('version');
            abort_unless($task->status === 'spv_review' && $latest === $version, 409);
            $at = now();
            DB::table('design_output_reviews')->insert($key + [
                'reviewer_id' => $reviewer, 'decision' => $input['decision'], 'reason' => $reason, 'reviewed_at' => $at,
            ]);
            if ($input['decision'] === 'approve') {
                $changes = ['status' => 'orderer_review'];
                if ($task->first_delivered_at === null) {
                    $changes += ['first_delivered_at' => $at, 'first_delivered_version' => $version];
                }
                $revision = $this->activeMinor($design);
                if ($revision !== null) {
                    DB::table('design_revision_work')->where('id', $revision->id)->update(['resolved_output_version' => $version]);
                }
                $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_OUTPUT_READY, $task->user_id);
            } else {
                $changes = ['status' => 'spv_revision'];
                $this->pauseForRevision($task->designer_id, $design);
            }
            DB::table('design_requests')->where('id', $design)->update($changes);

            return $this->state($this->access->task($design), $version);
        });
    }

    public function estimateMinor(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            $this->planning->lockDesigner($current['user']->id);
            $task = $this->assigned($current, $design);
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
            abort_unless($task->status === 'minor_estimate' && $latest?->version === $version && $latest->outcome === 'minor_in_quota', 409);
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
            DB::table('design_requests')->where('id', $design)->update(['status' => 'minor_queued']);

            return response()->json(DB::table('design_revision_work')->find($revision), 201);
        });
    }

    public function reviewOrderer(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $task = $this->access->task($design, lock: true);
            $reviewer = $current['user']->id;
            abort_unless($task->user_id === $reviewer, 404);
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'decision' => ['required', 'in:approve,revise'],
                'revision_kind' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'in:minor,major'],
                'reason' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'string', 'max:4000'],
            ]);
            $version = (int) $input['version'];
            $key = ['design_request_id' => $design, 'version' => $version];
            $approved = DB::table('design_output_reviews')->where($key)->where('decision', 'approve')->lockForUpdate()->first();
            abort_if($approved === null, 404);
            $decision = $input['decision'];
            $kind = $input['revision_kind'] ?? null;
            $reason = $input['reason'] ?? null;
            $reviews = DB::table('design_orderer_reviews')->where('design_request_id', $design);
            $existing = (clone $reviews)->where('version', $version)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->reviewer_id === $reviewer && $existing->decision === $decision
                    && $existing->revision_kind === $kind && $existing->reason === $reason, 409);

                return $this->state($task, $version);
            }
            $latest = DB::table('design_outputs')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->value('version');
            abort_unless($task->status === 'orderer_review' && $version === $latest, 409);
            $at = CarbonImmutable::now('UTC');
            abort_if($at->greaterThanOrEqualTo($this->ordererDeadline($approved->reviewed_at)), 409, 'The orderer review window has expired.');

            $outcome = 'approved';
            $status = 'handoff';
            if ($decision === 'revise') {
                $minorUsed = (clone $reviews)->where('outcome', 'minor_in_quota')->lockForUpdate()->get(['version'])->count();
                $outcome = match (true) {
                    $kind === 'major' => 'major_scope',
                    $minorUsed < $task->revision_limit => 'minor_in_quota',
                    default => 'minor_over_quota',
                };
                $status = $outcome === 'minor_in_quota' ? 'minor_estimate' : 'replacement';
            }
            DB::table('design_orderer_reviews')->insert($key + [
                'reviewer_id' => $reviewer, 'decision' => $decision, 'revision_kind' => $kind,
                'reason' => $reason, 'outcome' => $outcome, 'reviewed_at' => $at,
            ]);
            DB::table('design_requests')->where('id', $design)->update(['status' => $status]);
            $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_OUTPUT_DECIDED, $task->designer_id);

            return $this->state($this->access->task($design, lock: true), $version);
        });
    }

    public function outputFile(Request $request, int $design, int $version): Response
    {
        $current = $this->sessions->current($request);
        $task = $this->readable($current, $design);
        $key = ['design_request_id' => $design, 'version' => $version];
        if ($task->user_id === $current['user']->id) {
            abort_unless(DB::table('design_output_reviews')->where($key)->where('decision', 'approve')->exists(), 404);
        }
        $file = DB::table('design_output_files')->where($key)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->contents, true);
        abort_unless(is_string($bytes) && hash_equals($file->content_hash, hash('sha256', $bytes)), 404);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.$file->filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function outputs(Request $request, int $design): JsonResponse
    {
        $current = $this->sessions->current($request);
        $task = $this->readable($current, $design);
        $outputs = DB::table('design_outputs as outputs')->where('outputs.design_request_id', $design)
            ->leftJoin('design_output_reviews as reviews', fn ($join) => $join->on('reviews.design_request_id', '=', 'outputs.design_request_id')
                ->on('reviews.version', '=', 'outputs.version'))
            ->leftJoin('design_orderer_reviews as orderer', fn ($join) => $join->on('orderer.design_request_id', '=', 'outputs.design_request_id')
                ->on('orderer.version', '=', 'outputs.version'))
            ->leftJoin('design_revision_work as revisions', fn ($join) => $join->on('revisions.design_request_id', '=', 'outputs.design_request_id')
                ->on('revisions.version', '=', 'outputs.version'));
        if ($current['user']->id === $task->user_id) {
            $outputs->where('reviews.decision', 'approve');
        }

        return response()->json($outputs->orderByDesc('outputs.version')->paginate(25, [
            'outputs.version', 'outputs.author_id', 'outputs.output', 'outputs.submitted_at',
            'reviews.decision', 'reviews.reviewed_at',
            'orderer.decision as orderer_decision', 'orderer.revision_kind', 'orderer.reason as orderer_reason',
            'orderer.outcome as orderer_outcome', 'orderer.reviewed_at as orderer_reviewed_at',
            'revisions.estimated_minutes', 'revisions.estimated_date', 'revisions.resolved_output_version',
        ])->through(function (object $output): object {
            $output->orderer_due_at = $output->decision === 'approve' ? $this->ordererDeadline($output->reviewed_at)->toDateTimeString() : null;

            return $output;
        }));
    }

    private function ordererDeadline(string $approvedAt): CarbonImmutable
    {
        return CarbonImmutable::parse($approvedAt, 'UTC')->addHours(24);
    }

    public function timing(Request $request, int $design): JsonResponse
    {
        $task = $this->readable($this->sessions->current($request), $design);
        $sessions = DB::table('design_work_sessions')->where('design_request_id', $design)->orderByDesc('id')
            ->paginate(25, ['id', 'designer_id', 'kind', 'started_at', 'ended_at', 'end_reason', 'trigger_design_id', 'revision_id']);

        return response()->json($this->fields($task) + ['work_sessions' => $sessions]);
    }

    private function requireNext(object $task): void
    {
        $queue = DB::table('design_requests')->where('designer_id', $task->designer_id);
        $revision = (clone $queue)->where('status', 'spv_revision')
            ->orderBy(DB::table('design_output_reviews')->whereColumn('design_request_id', 'design_requests.id')->selectRaw('max(reviewed_at)'))
            ->orderBy('id')->lockForUpdate()->value('id');
        if ($revision !== null) {
            abort_unless($revision === $task->id, 409, 'An internal revision takes precedence.');
        } elseif ($task->status !== 'paused') {
            $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
            $head = $queue->leftJoin('design_revision_work as revisions', fn ($join) => $join->on('revisions.design_request_id', '=', 'design_requests.id')
                ->whereNull('revisions.resolved_output_version'))
                ->where(fn ($ready) => $ready->whereIn('status', ['queued', 'paused'])
                    ->orWhere(fn ($minor) => $minor->where('status', 'minor_queued')->where('revisions.planned_start_date', '<=', $today)))
                ->orderByRaw("case when status = 'paused' then 0 else 1 end")
                ->orderBy('accepted_quadrant')->orderByRaw("case when status = 'minor_queued' then 0 else 1 end")
                ->orderByRaw('case when queue_position is null then 1 else 0 end')->orderBy('queue_position')
                ->orderByRaw('coalesce(revisions.ready_at, design_requests.accepted_at)')
                ->orderBy('target_date')->orderBy('design_requests.id')->lockForUpdate()->value('design_requests.id');
            abort_unless($head === $task->id, 409, 'A queued request takes precedence.');
        }
    }

    private function activeMinor(int $design): ?object
    {
        return DB::table('design_revision_work')->where('design_request_id', $design)
            ->whereNull('resolved_output_version')->lockForUpdate()->first();
    }

    private function pauseForRevision(int $designer, int $design): void
    {
        $active = DB::table('design_work_sessions')->where('active_designer_id', $designer)
            ->whereIn('kind', ['production', 'orderer_revision'])->lockForUpdate()->first();
        if ($active !== null) {
            $this->timer->stop($active->id, 'paused_for_revision', $design);
            DB::table('design_requests')->where('id', $active->design_request_id)->update(['status' => 'paused']);
        }
    }

    private function assigned(array $current, int $design): object
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalDesignRequestAccess::DESIGNER_ROLES, true), 403);
        $task = $this->access->task($design, lock: true);
        abort_unless($task->designer_id === $current['user']->id, 404);

        return $task;
    }

    private function readable(array $current, int $design): object
    {
        abort_unless($current['state'] === 'completed', 403);
        if (in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true)) {
            return $this->access->task($design);
        }
        $row = $this->access->visible($current)->where('requests.id', $design)->first(['requests.*', 'drafts.user_id']);
        abort_if($row === null, 404);

        return $row;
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
