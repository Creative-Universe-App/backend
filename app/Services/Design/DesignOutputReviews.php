<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DesignOutputReviews
{
    public function __construct(private PortalDesignRequestAccess $access, private PortalDesignTimer $timer, private PortalNotificationStore $notifications) {}

    public function reviewBySupervisor(int $design, object $task, int $reviewer, array $input): array
    {
        $version = (int) $input['version'];
        $reason = $input['reason'] ?? null;
        $key = ['design_request_id' => $design, 'version' => $version];
        abort_if(DB::table('design_outputs')->where($key)->lockForUpdate()->value('version') === null, 404);
        $existing = DB::table('design_output_reviews')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->reviewer_id === $reviewer && $existing->decision === $input['decision'] && $existing->reason === $reason, 409);

            return [$task, $version];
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
            $revision = $this->timer->lockActiveMinorRevision($design);
            if ($revision !== null) {
                DB::table('design_revision_work')->where('id', $revision->id)->update(['resolved_output_version' => $version]);
            }
            $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_OUTPUT_READY, $task->user_id);
        } else {
            $changes = ['status' => 'spv_revision'];
            $this->pauseForRevision($task->designer_id, $design);
        }
        DB::table('design_requests')->where('id', $design)->update($changes);

        return [$this->access->task($design), $version];
    }

    public function reviewByOrderer(int $design, object $task, int $reviewer, array $input): array
    {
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

            return [$task, $version];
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

        return [$this->access->task($design, lock: true), $version];
    }

    public function ordererDeadline(string $approvedAt): CarbonImmutable
    {
        return CarbonImmutable::parse($approvedAt, 'UTC')->addHours(24);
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
}
