<?php

namespace App\Services\Design;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalDesignRequestAccess
{
    public const DESIGNER_ROLES = ['creative_designer', 'spv'];

    public function requests(): Builder
    {
        return DB::table('design_requests as requests')->join('design_request_drafts as drafts', 'drafts.id', '=', 'requests.draft_id');
    }

    public function task(int $design, bool $lock = false): object
    {
        $row = $this->requests()->where('requests.id', $design)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first(['requests.*', 'drafts.user_id']);
        abort_if($row === null, 404);

        return $row;
    }

    public function lockAssignedTask(array $current, int $design): object
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], self::DESIGNER_ROLES, true), 403);
        $task = $this->task($design, lock: true);
        abort_unless($task->designer_id === $current['user']->id, 404);

        return $task;
    }

    public function supervised(array $current): Builder
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], ['manager', 'spv'], true), 403);

        return $this->requests();
    }

    public function visible(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);
        $actor = $current['user']->id;

        return $this->requests()->where(function (Builder $query) use ($actor, $current): void {
            $query->where('drafts.user_id', $actor);
            if (in_array($current['role'], self::DESIGNER_ROLES, true)) {
                $query->orWhere('requests.designer_id', $actor);
            }
        });
    }

    public function openRequestsFor(int $designer): array
    {
        return DB::table('design_requests')->where('designer_id', $designer)
            ->whereNotIn('status', ['completed', 'cancelled'])->pluck('id')->all();
    }
}
