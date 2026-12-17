<?php

namespace App\Services\Retail;

use App\Services\Portal\CreativeRoleGroups;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RetailKvAccess
{
    public function visible(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);
        $query = DB::table('retail_kv_tasks')->select(['id', 'store_id', 'vendor_id', 'title', 'vendor_pic', 'deadline', 'status', 'sent_at', 'created_at']);
        if (! in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)) {
            $query->whereIn('id', DB::table('retail_kv_people')->where('user_id', $current['user']->id)
                ->whereIn('role', $current['role'] === 'creative_designer' ? ['designer', 'cc'] : ['cc'])->select('task_id'));
        }

        return $query;
    }

    public function canView(array $current, int $task): bool
    {
        return $this->visible($current)->where('id', $task)->exists();
    }
}
