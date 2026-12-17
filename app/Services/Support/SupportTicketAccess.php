<?php

namespace App\Services\Support;

use App\Services\Portal\CreativeRoleGroups;
use Illuminate\Support\Facades\DB;

final class SupportTicketAccess
{
    public function visibleTo(array $current, int|string $ticketId): bool
    {
        return DB::table('support_tickets')->where('id', $ticketId)
            ->where(fn ($query) => $query->where('reporter_user_id', $current['user']->id)
                ->when(in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), fn ($query) => $query->orWhereNotNull('id')))
            ->exists();
    }
}
