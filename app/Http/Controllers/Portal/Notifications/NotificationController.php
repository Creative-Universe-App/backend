<?php

namespace App\Http\Controllers\Portal\Notifications;

use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\PortalNotificationDelivery;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalSession;
use App\Services\Retail\RetailKvAccess;
use App\Services\Support\LoginTicketAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

final class NotificationController
{
    public function __construct(
        private PortalSession $sessions,
        private LoginTicketAccess $loginTickets,
        private PortalMessageAccess $messages,
        private PortalDesignRequestAccess $design,
        private RetailKvAccess $retail,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $own = $this->inbox($current);
        $count = (clone $own)->whereNull('read_at')->count();
        $filters = $request->validate(['unread' => ['sometimes', 'boolean']]);
        $notifications = $own->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->when($filters['unread'] ?? false, fn (Builder $query) => $query->whereNull('read_at'))
            ->orderByDesc('notifications.id')->paginate(25, ['notifications.id', 'type', 'created_at', 'read_at']);

        return response()->json(['unread_count' => $count, 'notifications' => $notifications]);
    }

    public function read(Request $request, int $notification): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($notification): void {
            $item = $this->inbox($current)->where('notification_id', $notification);
            abort_if($item->doesntExist(), 404);
            $item->whereNull('read_at')->update(['read_at' => now()]);
        });

        return response()->noContent();
    }

    public function readAll(Request $request): Response
    {
        $this->sessions->transaction($request, fn (array $current) => $this->inbox($current)->whereNull('read_at')->update(['read_at' => now()]));

        return response()->noContent();
    }

    public function open(Request $request, int $notification): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($notification): JsonResponse {
            $own = $this->inbox($current)->where('notification_id', $notification);
            $item = (clone $own)->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
                ->first(['notifications.type', 'notifications.target', 'notifications.event_key']);
            abort_if($item === null, 404);
            $own->whereNull('read_at')->update(['read_at' => now()]);
            $destination = $this->destination($current, $item);

            return $destination === null
                ? response()->json(['code' => 'target_unavailable'], 404)
                : response()->json(['destination' => $destination]);
        });
    }

    public function resumeDestination(array $current, int $notification): ?string
    {
        $item = $this->inbox($current)->where('notification_id', $notification)
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->first(['notifications.type', 'notifications.target', 'notifications.event_key']);

        return $item === null ? null : $this->destination($current, $item);
    }

    private function destination(array $current, object $item): ?string
    {
        return match ($item->type) {
            PortalNotificationStore::APPLICATION_SUBMITTED => in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)
                ? route('portal.creative-approvals', absolute: false) : null,
            PortalNotificationStore::APPLICATION_APPROVED => (string) $current['user']->id === $item->target
                ? route('portal.home', absolute: false) : null,
            PortalNotificationStore::LOGIN_TICKET_ASSIGNED => $this->loginTickets->canReview($current)
                && $this->loginTickets->query($current)->where('reference', $item->target)->exists()
                ? route('portal.support.login-detail', ['reference' => $item->target], false) : null,
            PortalNotificationStore::DIRECT_MESSAGE, PortalNotificationStore::DESIGN_MESSAGE => $this->messageDestination($current, $item),
            PortalNotificationStore::DESIGN_ASSIGNMENT_REVIEW_REQUIRED => $current['role'] === 'manager' && $this->design
                ->supervised($current)->where('requests.id', $item->target)->whereNotIn('requests.status', ['completed', 'cancelled'])->exists()
                ? '/api/portal/dashboard/leadership/design' : null,
            PortalNotificationStore::PRODUCTION_ASSIGNMENT_REVIEW_REQUIRED => $current['role'] === 'manager' && DB::table('production_requests')
                ->where('id', $item->target)->whereNotNull('submitted_at')->whereNotIn('status', ['completed', 'cancelled'])->exists()
                ? '/api/portal/odcs/production/requests/'.$item->target : null,
            PortalNotificationStore::DESIGN_BRIEF_READY, PortalNotificationStore::DESIGN_BRIEF_RETURNED, PortalNotificationStore::DESIGN_BRIEF_ACCEPTED,
            PortalNotificationStore::DESIGN_OUTPUT_READY, PortalNotificationStore::DESIGN_OUTPUT_DECIDED,
            PortalNotificationStore::DESIGN_CANCELLED, PortalNotificationStore::DESIGN_CANCELLATION_REJECTED => $this->design
                ->visible($current)->where('requests.id', $item->target)->exists()
                ? route('portal.design.requests.show', ['design' => $item->target], false) : null,
            PortalNotificationStore::RETAIL_KV_UPDATED => $this->retail->canView($current, (int) $item->target)
                ? route('portal.retail.tasks.show', ['task' => $item->target], false) : null,
            PortalNotificationStore::SUPPORT_UPDATED => DB::table('support_tickets')->where('id', $item->target)
                ->where(fn ($query) => $query->where('reporter_user_id', $current['user']->id)
                    ->when(in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true), fn ($query) => $query->orWhereNotNull('id')))->exists()
                ? '/api/portal/support/tickets/'.$item->target : null,
            default => null,
        };
    }

    private function messageDestination(array $current, object $item): ?string
    {
        $conversation = (int) $item->target;
        if (! $this->messages->canRead($current, $conversation)) {
            return null;
        }
        $history = route('portal.messages.history', ['conversation' => $conversation], false);
        if (preg_match('/^(?:direct|support|design)-message:([1-9][0-9]*)$/D', $item->event_key, $match)
            && DB::table('messages')->where(['id' => $match[1], 'conversation_id' => $conversation])->exists()) {
            return route('portal.messages.show', ['conversation' => $conversation, 'message' => $match[1]], false);
        }

        return $history;
    }

    public function authorizeChannel(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $data = $request->validate([
            'channel_name' => ['required', 'string', 'max:100'],
            'socket_id' => ['required', 'string', 'max:40', 'regex:/^\d+\.\d+$/D'],
        ]);
        abort_unless($data['channel_name'] === PortalNotificationDelivery::channel($current['user']->id), 403);
        abort_unless(PortalNotificationDelivery::enabled(), 503, 'Portal broadcasts are unavailable.');

        return response()->json(Broadcast::connection('pusher')->validAuthenticationResponse($request, true));
    }

    private function inbox(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);

        return DB::table('notification_recipients')->where('notification_recipients.user_id', $current['user']->id);
    }
}
