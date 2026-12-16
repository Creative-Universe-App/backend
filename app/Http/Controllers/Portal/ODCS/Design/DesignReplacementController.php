<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\PortalDesignBriefs;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DesignReplacementController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalDesignRequestAccess $access,
        private PortalAccountAccess $accounts,
        private PortalDesignBriefs $briefs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $leader = in_array($current['role'], PortalSession::CREATIVE_LEADERS, true);
        abort_unless($current['state'] === 'completed' && ($leader || in_array($current['role'], PortalDesignRequestAccess::DESIGNER_ROLES, true)), 403);
        $input = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'in:pending,approved,rejected,superseded'],
        ]);
        $query = DB::table('design_replacement_proposals as proposals')
            ->join('design_requests as original', 'original.id', '=', 'proposals.original_design_id')
            ->join('design_orderer_reviews as reviews', fn ($join) => $join->on('reviews.design_request_id', '=', 'proposals.original_design_id')
                ->on('reviews.version', '=', 'proposals.version'))
            ->when(! $leader, fn (Builder $query) => $query->where('original.designer_id', $current['user']->id))
            ->when(isset($input['design_id']), fn (Builder $query) => $query->where('proposals.original_design_id', $input['design_id']))
            ->when(isset($input['status']), fn (Builder $query) => $query->where('proposals.status', $input['status']));

        return response()->json($query->orderBy('proposals.id')->paginate(25, [
            'proposals.*', 'reviews.outcome as trigger', 'reviews.reason as orderer_reason',
        ])->through($this->details(...)));
    }

    public function propose(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalDesignRequestAccess::DESIGNER_ROLES, true), 403);
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            abort_unless($task->designer_id === $actor, 404);
            $input = $request->validate([
                'key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'max:4000'],
                'title' => ['required', 'string', 'max:255'], 'brief' => ['required', 'string'],
                'designer_id' => ['required', 'integer', 'min:1'], 'category_code' => ['required', 'string', 'max:80'],
                'mode' => ['required', 'in:auto,manual'],
                'requested_date' => ['missing_unless:mode,manual', 'required_if:mode,manual', 'date_format:Y-m-d'],
                'reference_links' => ['sometimes', 'array', 'list'], 'reference_links.*' => ['required', 'url:http,https', 'max:2048'],
            ]);
            $version = (int) $input['version'];
            $key = strtolower($input['key']);
            $brief = [
                'title' => $input['title'], 'brief' => $input['brief'], 'designer_id' => (int) $input['designer_id'],
                'category_code' => $input['category_code'], 'mode' => $input['mode'],
                'requested_date' => $input['requested_date'] ?? null, 'reference_links' => $input['reference_links'] ?? [],
            ];
            $fingerprint = hash('sha256', json_encode([$version, $input['reason'], $brief], JSON_THROW_ON_ERROR));
            $proposals = DB::table('design_replacement_proposals')->where('original_design_id', $design);
            $existing = (clone $proposals)->where('submit_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->proposed_by === $actor && hash_equals($existing->payload_hash, $fingerprint), 409);

                return response()->json($this->details($existing));
            }
            $review = DB::table('design_orderer_reviews')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->first();
            abort_unless($task->status === 'replacement' && $review?->version === $version
                && in_array($review->outcome, ['major_scope', 'minor_over_quota'], true), 409);
            abort_if((clone $proposals)->where('status', 'pending')->lockForUpdate()->value('id') !== null, 409);
            $id = DB::table('design_replacement_proposals')->insertGetId([
                'original_design_id' => $design, 'version' => $version, 'proposed_by' => $actor, 'submit_key' => $key,
                'payload_hash' => $fingerprint, 'proposed_brief' => json_encode($brief, JSON_THROW_ON_ERROR), 'reason' => $input['reason'],
                'status' => 'pending', 'proposed_at' => now(),
            ]);

            return response()->json($this->details($proposals->find($id)), 201);
        });
    }

    public function decide(Request $request, int $design, int $proposal): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $proposal): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalSession::CREATIVE_LEADERS, true), 403);
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            $input = $request->validate([
                'decision' => ['required', 'in:approved,rejected'],
                'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:4000'],
            ]);
            $query = DB::table('design_replacement_proposals')->where(['id' => $proposal, 'original_design_id' => $design]);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $reason = $input['reason'] ?? null;
            if ($row->status !== 'pending') {
                abort_unless($row->status === $input['decision'] && $row->decided_by === $actor && $row->decision_reason === $reason, 409);

                return response()->json($this->details($row));
            }
            abort_unless($task->status === 'replacement' && $task->designer_id === $row->proposed_by, 409);
            $changes = ['status' => $input['decision'], 'decided_by' => $actor, 'decision_reason' => $reason, 'decided_at' => now()];
            if ($input['decision'] === 'approved') {
                abort_unless($this->accounts->activeAccounts()->where('users.id', $task->user_id)->exists(), 409);
                $replacement = $this->createReplacement($row, $task->user_id);
                $changes['replacement_design_id'] = $replacement;
                DB::table('design_requests')->where('id', $design)->update(['status' => 'completed']);
                DB::table('design_cancellations')->where(['design_request_id' => $design, 'status' => 'pending'])
                    ->update(['status' => 'superseded', 'decided_at' => now()]);
                $this->briefs->record($design, $task->brief_version, $actor, 'replaced');
            }
            $query->update($changes);

            return response()->json($this->details($query->first()));
        });
    }

    private function createReplacement(object $proposal, int $owner): int
    {
        $brief = json_decode($proposal->proposed_brief, true, flags: JSON_THROW_ON_ERROR);
        $brief['reference_links'] = json_encode($brief['reference_links'], JSON_THROW_ON_ERROR);
        $draft = $brief + [
            'user_id' => $owner, 'stage' => 'review', 'create_key' => (string) Str::uuid(),
            'initial_fingerprint' => $proposal->payload_hash, 'created_at' => now(), 'updated_at' => now(),
        ];
        $draft['id'] = DB::table('design_request_drafts')->insertGetId($draft);

        return $this->briefs->newRequest((object) $draft, $proposal->proposed_by);
    }

    private function details(object $proposal): array
    {
        $result = (array) $proposal;
        unset($result['submit_key'], $result['payload_hash']);
        $result['proposed_brief'] = json_decode($proposal->proposed_brief, true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
