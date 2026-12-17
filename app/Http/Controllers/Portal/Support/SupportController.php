<?php

namespace App\Http\Controllers\Portal\Support;

use App\Services\Messages\PortalMessageAccess;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use App\Services\Support\ClaimSupportTicket;
use App\Services\Support\LoginTicketAccess;
use App\Services\Support\SupportTicketAccess;
use App\Services\Support\SupportTicketAssignments;
use App\Services\Support\SupportTicketChanges;
use App\Services\Support\SupportTicketStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class SupportController
{
    public function __construct(private PortalSession $sessions, private SupportTicketAssignments $assignments, private ClaimSupportTicket $claimTicket, private SupportTicketChanges $changes) {}

    public function guides(Request $request): JsonResponse
    {
        abort_unless($this->sessions->currentActor($request)->state === PortalAccessState::Completed, 403);
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:100']]);
        $guides = [
            ['topic' => 'login', 'text' => 'Laporkan kendala login dari layar Login tanpa menyertakan kata sandi. Petugas menghubungi melalui email atau WhatsApp yang diisi.'],
            ['topic' => 'portal', 'text' => 'Pilih fitur terdampak, tulis ringkasan dan deskripsi kendala. Langkah kejadian dan satu bukti privat maksimal 20 MiB dapat ditambahkan.'],
            ['topic' => 'tiket', 'text' => 'Buka Tiket Saya untuk memantau status. Setelah petugas mengambil tiket, balas melalui percakapan privat di Messages. Tiket selesai menjadi baca-saja.'],
        ];
        $query = mb_strtolower($input['q'] ?? '');

        return response()->json(['guides' => array_values(array_filter($guides,
            fn (array $guide) => str_contains(mb_strtolower($guide['topic'].' '.$guide['text']), $query)))]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$id, $created] = $this->changes->submit($actor, fn () => $request->validate([
                'key' => ['required', 'uuid'],
                'module' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
                'summary' => ['required', 'string', 'max:200'],
                'description' => ['required', 'string', 'max:4000'],
                'steps' => ['nullable', 'string', 'max:4000'],
                'attachment' => ['sometimes', 'required', 'file', 'max:20480'],
                'context_conversation_id' => ['sometimes', 'required', 'integer', 'min:1'],
                'context_applicant_id' => ['sometimes', 'required', 'integer', 'min:1', 'prohibits:context_conversation_id'],
            ]));

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $actor = $current->user->id;
        $input = $request->validate(['status' => ['sometimes', 'required', Rule::in([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])],
            'q' => ['sometimes', 'required', 'string', 'max:200']]);

        return response()->json(DB::table('support_tickets')->where('reporter_user_id', $actor)
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query->whereLike('summary', '%'.$input['q'].'%')
                ->orWhere('id', ctype_digit($input['q']) ? (int) $input['q'] : -1)))
            ->latest('id')->simplePaginate(25, ['id', 'module', 'summary', 'status', 'assignee_user_id']));
    }

    public function queue(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
        $input = $request->validate([
            'status' => ['sometimes', 'required', Rule::in([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])],
            'q' => ['sometimes', 'required', 'string', 'max:200'],
            'assigned_to_me' => ['sometimes', 'boolean'],
        ]);

        return response()->json(DB::table('support_tickets')
            ->when($request->boolean('assigned_to_me'), fn ($query) => $query->where('assignee_user_id', $current->user->id))
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('summary', '%'.$input['q'].'%')->orWhere('id', ctype_digit($input['q']) ? (int) $input['q'] : -1)))
            ->orderBy('id')->paginate(25, ['id', 'summary', 'module', 'status', 'assignee_user_id', 'created_at']));
    }

    public function summary(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
        $regular = DB::table('support_tickets')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $login = app(LoginTicketAccess::class)->reviewableTickets($current->toSessionArray())
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'regular' => array_replace(array_fill_keys([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value], 0), $regular->map(fn ($count) => (int) $count)->all()),
            'login' => $login->map(fn ($count) => (int) $count),
            'assigned_regular_active' => DB::table('support_tickets')->where('assignee_user_id', $current->user->id)->where('status', '!=', SupportTicketStatus::Resolved->value)->count(),
            'regular_queue' => '/api/portal/support/tickets/queue', 'login_queue' => '/api/portal/support/login-queue',
        ]);
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $row = DB::table('support_tickets')->where('id', $ticket)->first();
        abort_if($row === null, 404);
        abort_unless($row->reporter_user_id === $current->user->id || SupportTicketAccess::isStaff($current), 404);
        $result = (array) $row;
        $contextAvailable = $row->context_conversation_id !== null && app(PortalMessageAccess::class)->canRead($current->toSessionArray(), $row->context_conversation_id);
        $result['context'] = $row->context_conversation_id === null ? null : [
            'available' => $contextAvailable, 'destination' => $contextAvailable ? '/api/portal/messages/conversations/'.$row->context_conversation_id.'/messages' : null,
        ];
        unset($result['context_conversation_id']);
        if ($row->context_applicant_id !== null) {
            $available = SupportTicketAccess::isStaff($current) && app(PortalAccountAccess::class)->pendingCreativeApplications()->where('users.id', $row->context_applicant_id)->exists();
            $result['context'] = ['available' => $available, 'destination' => $available ? '/api/portal/creative-approvals/'.$row->context_applicant_id : null];
        }
        unset($result['context_applicant_id']);
        $result['attachment'] = DB::table('support_ticket_files')->where('ticket_id', $ticket)->first(['filename']);
        $result['reporter_replied'] = $row->status === SupportTicketStatus::Waiting->value && DB::table('messages')
            ->where('conversation_id', $row->conversation_id)->where('sender_id', $row->reporter_user_id)
            ->where('id', '>', $row->waiting_after_message_id ?? 0)->exists();
        unset($result['key']);
        if (! in_array($current->user->id, [$row->reporter_user_id, $row->assignee_user_id], true)) {
            unset($result['conversation_id']);
        }
        $columns = ['status', 'actor_id', 'created_at', 'public_note'];
        if (SupportTicketAccess::isStaff($current)) {
            $columns[] = 'note';
        }
        $result['history'] = DB::table('support_events')->where('ticket_id', $ticket)->orderBy('id')->get($columns);

        return response()->json($result);
    }

    public function attachment(Request $request, int $ticket): Response
    {
        $this->show($request, $ticket);
        $file = DB::table('support_ticket_files')->where('ticket_id', $ticket)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->encoded_contents, true);
        abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 500);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'])
            ->withHeaders(['Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file->filename, 'evidence')]);
    }

    public function status(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'status' => $this->changes->updateStatus($actor, $ticket, fn () => $request->validate(['key' => ['required', 'uuid'], 'status' => ['required', Rule::in([SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])], 'note' => ['required', 'string', 'max:4000']])),
        ]));
    }

    public function claim(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($ticket): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
            [$id, $created] = $this->claimTicket->claim($ticket, $current->user->id);

            return response()->json(['conversation_id' => $id], $created ? 201 : 200);
        });
    }

    public function assign(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $ticket): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Admin, 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'action' => ['required', Rule::in(['handoff', 'reopen'])],
                'assignee_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'], 'summary' => ['required', 'string', 'max:4000']]);

            return response()->json(['conversation_id' => $this->assignments->assign($ticket, $current->toSessionArray(), $input)]);
        });
    }

    public function requestHandoff(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $ticket): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
            $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless($row->assignee_user_id === $current->user->id, 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:1000'], 'summary' => ['required', 'string', 'max:4000']]);
            [$id, $created] = $this->assignments->requestHandoff($ticket, $row, $current->toSessionArray(), $input);

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }
}
