<?php

namespace App\Http\Controllers\Portal\Support;

use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use App\Services\Support\ClaimSupportTicket;
use App\Services\Support\LoginTicketAccess;
use App\Services\Support\SupportTicketAssignments;
use App\Services\Support\SupportTicketStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class SupportController
{
    public function __construct(private PortalSession $sessions, private SupportTicketAssignments $assignments, private ClaimSupportTicket $claimTicket, private PortalNotificationStore $notifications) {}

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
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed, 403);
            $actor = $current->user->id;
            $input = $request->validate([
                'key' => ['required', 'uuid'],
                'module' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
                'summary' => ['required', 'string', 'max:200'],
                'description' => ['required', 'string', 'max:4000'],
                'steps' => ['nullable', 'string', 'max:4000'],
                'attachment' => ['sometimes', 'required', 'file', 'max:20480'],
                'context_conversation_id' => ['sometimes', 'required', 'integer', 'min:1'],
                'context_applicant_id' => ['sometimes', 'required', 'integer', 'min:1', 'prohibits:context_conversation_id'],
            ]) + ['steps' => null];
            $input['context_conversation_id'] = isset($input['context_conversation_id']) ? (int) $input['context_conversation_id'] : null;
            $input['context_applicant_id'] = isset($input['context_applicant_id']) ? (int) $input['context_applicant_id'] : null;
            if ($input['context_applicant_id'] !== null) {
                abort_unless($this->staff($current) && app(PortalAccountAccess::class)->pendingCreativeApplications()->where('users.id', $input['context_applicant_id'])->exists(), 422);
            }
            if ($input['context_conversation_id'] !== null) {
                abort_unless(app(PortalMessageAccess::class)->canRead($current->toSessionArray(), $input['context_conversation_id']), 422);
            }
            $file = $input['attachment'] ?? null;
            unset($input['attachment']);
            $filename = $file?->getClientOriginalName();
            $bytes = $file === null ? null : file_get_contents($file->getRealPath());
            abort_if($file !== null && ($bytes === false || $bytes === '' || mb_strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filename)), 422);
            $input['key'] = strtolower($input['key']);
            $created = DB::table('support_tickets')->insertOrIgnore($input + [
                'reporter_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ticket = DB::table('support_tickets')->where('reporter_user_id', $actor)->where('key', $input['key'])->first();
            abort_if($ticket === null, 409);
            foreach ($input as $field => $value) {
                abort_unless($value === $ticket->$field, 409);
            }
            if ($created) {
                if ($file !== null) {
                    DB::table('support_ticket_files')->insert(['ticket_id' => $ticket->id, 'filename' => $filename,
                        'content_hash' => hash('sha256', $bytes), 'encoded_contents' => base64_encode($bytes)]);
                }
                DB::table('support_events')->insert(['ticket_id' => $ticket->id, 'actor_id' => $actor, 'status' => SupportTicketStatus::Open->value, 'created_at' => now()]);
            } else {
                $stored = DB::table('support_ticket_files')->where('ticket_id', $ticket->id)->first();
                abort_unless($file === null ? $stored === null : $stored !== null && $stored->filename === $filename
                    && hash_equals($stored->content_hash, hash('sha256', $bytes)) && base64_decode($stored->encoded_contents, true) === $bytes, 409);
            }

            return response()->json(['id' => $ticket->id], $created ? 201 : 200);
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
        abort_unless($current->state === PortalAccessState::Completed && $this->staff($current), 403);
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
        abort_unless($current->state === PortalAccessState::Completed && $this->staff($current), 403);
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
        abort_unless($row->reporter_user_id === $current->user->id || $this->staff($current), 404);
        $result = (array) $row;
        $contextAvailable = $row->context_conversation_id !== null && app(PortalMessageAccess::class)->canRead($current->toSessionArray(), $row->context_conversation_id);
        $result['context'] = $row->context_conversation_id === null ? null : [
            'available' => $contextAvailable, 'destination' => $contextAvailable ? '/api/portal/messages/conversations/'.$row->context_conversation_id.'/messages' : null,
        ];
        unset($result['context_conversation_id']);
        if ($row->context_applicant_id !== null) {
            $available = $this->staff($current) && app(PortalAccountAccess::class)->pendingCreativeApplications()->where('users.id', $row->context_applicant_id)->exists();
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
        if ($this->staff($current)) {
            $columns[] = 'note';
        }
        $result['history'] = DB::table('support_events')->where('ticket_id', $ticket)->orderBy('id')->get($columns);

        return response()->json($result);
    }

    private function staff(PortalActor $current): bool
    {
        return in_array($current->roleValue(), [PortalRole::Admin->value, ...CreativeRoleGroups::CREATIVE_LEADERS], true);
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
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $ticket): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $this->staff($current), 403);
            $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless($row->assignee_user_id === $current->user->id, 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'status' => ['required', Rule::in([SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])], 'note' => ['required', 'string', 'max:4000']]);
            $key = strtolower($input['key']);
            $previous = DB::table('support_events')->where(['ticket_id' => $ticket, 'action_key' => $key])->first();
            if ($previous !== null) {
                abort_unless($previous->actor_id === $current->user->id && $previous->status === $input['status'] && $previous->public_note === $input['note'], 409);

                return response()->json(['status' => $previous->status]);
            }
            abort_unless(in_array($row->status, [SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value], true) && $row->status !== $input['status'], 409);
            DB::table('support_tickets')->where('id', $ticket)->update([
                'status' => $input['status'], 'updated_at' => now(),
                'waiting_after_message_id' => $input['status'] === SupportTicketStatus::Waiting->value
                    ? DB::table('messages')->where('conversation_id', $row->conversation_id)->max('id') : null,
            ]);
            $event = DB::table('support_events')->insertGetId(['ticket_id' => $ticket, 'actor_id' => $current->user->id, 'status' => $input['status'], 'action_key' => $key, 'public_note' => $input['note'], 'created_at' => now()]);
            $this->notifications->supportEvent($ticket, $event, $row->reporter_user_id);

            return response()->json(['status' => $input['status']]);
        });
    }

    public function claim(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($ticket): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $this->staff($current), 403);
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
            abort_unless($current->state === PortalAccessState::Completed && $this->staff($current), 403);
            $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless($row->assignee_user_id === $current->user->id, 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:1000'], 'summary' => ['required', 'string', 'max:4000']]);
            [$id, $created] = $this->assignments->requestHandoff($ticket, $row, $current->toSessionArray(), $input);

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }
}
