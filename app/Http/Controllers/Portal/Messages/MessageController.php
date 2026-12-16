<?php

namespace App\Http\Controllers\Portal\Messages;

use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class MessageController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalMessageAccess $access,
        private PortalAccountAccess $accounts,
        private PortalNotificationStore $notifications,
    ) {}

    public function contacts(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $actor = $this->access->actor($current);
        abort_if($current['role'] === 'member', 403);
        $search = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]);
        $contacts = $this->accounts->activeAccounts()->where('users.id', '<>', $actor)
            ->when($current['role'] === 'admin', fn (Builder $query) => $query->where('user_roles.role', '<>', 'admin'))
            ->when(isset($search['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$search['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(30, ['users.id', 'users.name']);

        return response()->json($contacts);
    }

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $actor = $this->access->actor($current);
        $input = $request->validate(['archived' => ['sometimes', 'boolean'], 'q' => ['sometimes', 'required', 'string', 'max:150']]);
        $unread = DB::table('messages')->selectRaw('count(*)')->whereColumn('messages.conversation_id', 'conversations.id')
            ->where('messages.sender_id', '<>', $actor)->whereRaw('messages.id > COALESCE(mine.last_read_message_id, 0)');
        $conversations = $this->access->scopeParticipation(DB::table('conversations'), $current);
        $list = $conversations
            ->join('conversation_members as mine', 'mine.conversation_id', '=', 'conversations.id')->where('mine.user_id', $actor)
            ->join('conversation_members as other', 'other.conversation_id', '=', 'conversations.id')->where('other.user_id', '<>', $actor)
            ->join('users', 'users.id', '=', 'other.user_id')
            ->where(function (Builder $query): void {
                $query->where('conversations.type', 'direct')
                    ->orWhere(fn (Builder $query) => $query->where('conversations.type', 'support')->whereExists(
                        DB::table('support_tickets')->whereColumn('support_tickets.conversation_id', 'conversations.id')
                            ->where(fn (Builder $query) => $query->whereColumn('other.user_id', 'support_tickets.reporter_user_id')->orWhereColumn('other.user_id', 'support_tickets.assignee_user_id'))
                    ))
                    ->orWhere(fn (Builder $query) => $query->where('conversations.type', 'design')->whereExists(
                        DB::table('design_requests as assignments')->join('design_request_drafts as owners', 'owners.id', '=', 'assignments.draft_id')
                            ->whereColumn('assignments.conversation_id', 'conversations.id')
                            ->where(fn (Builder $query) => $query->whereColumn('other.user_id', 'owners.user_id')->orWhereColumn('other.user_id', 'assignments.designer_id'))
                    ));
            })
            ->when($input['archived'] ?? false, fn (Builder $query) => $query->whereNotNull('mine.archived_at'), fn (Builder $query) => $query->whereNull('mine.archived_at'))
            ->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderByDesc('conversations.last_activity_at')->orderByDesc('conversations.id')
            ->select(['conversations.id', 'conversations.type', 'conversations.last_activity_at', 'users.id as contact_id', 'users.name as contact_name', 'mine.muted_at', 'mine.archived_at'])
            ->selectSub($unread, 'unread_count')->paginate(30);

        return response()->json($list);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->access->actor($current);
            abort_if($current['role'] === 'member', 403);
            $other = (int) $request->validate(['recipient_id' => ['required', 'integer', 'min:1']])['recipient_id'];
            abort_if($other === $actor, 422);
            $role = $this->accounts->activeAccounts()->where('users.id', $other)->value('user_roles.role');
            abort_unless($this->access->writable($current['role'], $role), 403);
            $pair = ['direct_lower_id' => min($actor, $other), 'direct_higher_id' => max($actor, $other)];
            $added = DB::table('conversations')->insertOrIgnore($pair + ['type' => 'direct', 'created_at' => now(), 'last_activity_at' => now()]);
            $conversation = DB::table('conversations')->where($pair)->where('type', 'direct')->value('id');
            abort_if($conversation === null, 409);
            if ($added === 1) {
                DB::table('conversation_members')->insert([
                    ['conversation_id' => $conversation, 'user_id' => $actor],
                    ['conversation_id' => $conversation, 'user_id' => $other],
                ]);
            }

            return response()->json(['id' => $conversation], $added === 1 ? 201 : 200);
        });
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        abort_unless($this->access->canRead($this->sessions->current($request), $conversation), 404);
        $after = $request->validate(['after' => ['sometimes', 'required', 'integer', 'min:0']])['after'] ?? null;
        $messages = DB::table('messages')->where('conversation_id', $conversation)
            ->when($after !== null, fn (Builder $query) => $query->where('id', '>', $after)->orderBy('id'), fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(30, ['id', 'sender_id', 'body', 'created_at']);

        $files = $this->fileMetadata()->whereIn('message_id', $messages->pluck('id'))->get()->keyBy('message_id');
        $references = DB::table('message_references')->whereIn('message_id', $messages->pluck('id'))->pluck('message_id')->flip();
        $messages->through(function (object $message) use ($files, $references, $conversation): object {
            $file = $files->get($message->id);
            $message->attachment = $file === null ? null : $this->fileFields($file, $conversation);
            $message->has_reference = $references->has($message->id);

            return $message;
        });

        return response()->json($messages);
    }

    public function showMessage(Request $request, int $conversation, int $message): JsonResponse
    {
        abort_unless($this->access->canRead($this->sessions->current($request), $conversation), 404);
        $row = DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])
            ->first(['id', 'sender_id', 'body', 'created_at']);
        abort_if($row === null, 404);
        $file = $this->fileMetadata()->where('message_id', $message)->first();
        $row->attachment = $file === null ? null : $this->fileFields($file, $conversation);
        $row->has_reference = DB::table('message_references')->where('message_id', $message)->exists();

        return response()->json($row);
    }

    public function openReference(Request $request, int $conversation, int $message): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($this->access->canRead($current, $conversation), 404);
        $reference = DB::table('message_references')->join('messages', 'messages.id', '=', 'message_references.message_id')
            ->where(['messages.id' => $message, 'messages.conversation_id' => $conversation])
            ->first(['target_type', 'target_id']);
        $destination = $reference === null ? null : $this->referenceDestination($current, $reference->target_type, $reference->target_id);
        abort_if($destination === null, 404);

        return response()->json(['destination' => $destination]);
    }

    private function referenceDestination(array $current, string $type, int $id): ?string
    {
        $staff = in_array($current['role'], ['admin', ...PortalSession::CREATIVE_LEADERS], true);

        return match ($type) {
            'support_ticket' => DB::table('support_tickets')->where('id', $id)
                ->when(! $staff, fn (Builder $query) => $query->where('reporter_user_id', $current['user']->id))->exists()
                ? '/api/portal/support/tickets/'.$id : null,
            'creative_application' => $staff && $this->accounts->pendingCreativeApplications()->where('users.id', $id)->exists()
                ? '/api/portal/creative-approvals/'.$id : null,
            default => null,
        };
    }

    public function media(Request $request, int $conversation): JsonResponse
    {
        abort_unless($this->access->canRead($this->sessions->current($request), $conversation), 404);
        $files = $this->fileMetadata()->whereIn('message_id', DB::table('messages')->where('conversation_id', $conversation)->select('id'))
            ->orderByDesc('message_id')->paginate(25);

        return response()->json($files->through(fn (object $file) => $this->fileFields($file, $conversation)));
    }

    private function fileMetadata(): Builder
    {
        return DB::table('message_files')->select(['message_id', 'filename'])->selectRaw("length(encoded_contents) * 3 / 4 - CASE WHEN substr(encoded_contents, -2) = '==' THEN 2 WHEN substr(encoded_contents, -1) = '=' THEN 1 ELSE 0 END AS byte_size");
    }

    private function fileFields(object $file, int $conversation): array
    {
        return ['message_id' => $file->message_id, 'filename' => $file->filename, 'byte_size' => (int) $file->byte_size,
            'download_url' => url('/api/portal/messages/conversations/'.$conversation.'/messages/'.$file->message_id.'/attachment')];
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $conversation): JsonResponse {
            $actor = $this->access->actor($current);
            $member = $this->access->member($current, $conversation);
            abort_if($member === null, 404);
            $rules = ['client_send_id' => ['required', 'uuid'], 'body' => ['required_without:attachment', 'nullable', 'string', 'max:10000'],
                'attachment' => ['sometimes', 'required', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,pdf,txt,doc,docx,xls,xlsx,mp4,mov,mp3,wav,ogg,webm'],
                'reference' => ['sometimes', 'required', 'array:type,id', 'prohibits:attachment'],
                'reference.type' => ['required_with:reference', 'in:support_ticket,creative_application'],
                'reference.id' => ['required_with:reference', 'integer', 'min:1']];
            if (array_diff_key($request->all(), array_flip(['client_send_id', 'body', 'attachment', 'reference'])) !== []) {
                throw ValidationException::withMessages(['message' => 'Send only supported message fields.']);
            }
            $input = $request->validate($rules);
            $input['body'] = $input['body'] ?? '';
            $reference = isset($input['reference']) ? ['target_type' => $input['reference']['type'], 'target_id' => (int) $input['reference']['id']] : null;
            if ($reference !== null && $this->referenceDestination($current, $reference['target_type'], $reference['target_id']) === null) {
                throw ValidationException::withMessages(['reference' => 'The referenced object is unavailable.']);
            }
            $file = $input['attachment'] ?? null;
            $filename = $file?->getClientOriginalName();
            $bytes = $file === null ? null : file_get_contents($file->getRealPath());
            abort_if($file !== null && ($bytes === false || $bytes === '' || mb_strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filename)), 422);
            $key = ['conversation_id' => $conversation, 'sender_id' => $actor, 'client_send_id' => strtolower($input['client_send_id'])];
            $existing = DB::table('messages')->where($key)->first(['id', 'body']);
            if ($existing !== null) {
                abort_unless($existing->body === $input['body'], 409);
                $stored = DB::table('message_files')->where('message_id', $existing->id)->first();
                abort_unless($file === null ? $stored === null : $stored !== null && $stored->filename === $filename
                    && hash_equals($stored->content_hash, hash('sha256', $bytes)) && base64_decode($stored->encoded_contents, true) === $bytes, 409);
                $savedReference = DB::table('message_references')->where('message_id', $existing->id)->first(['target_type', 'target_id']);
                abort_unless(($savedReference === null ? null : (array) $savedReference) === $reference, 409);

                return response()->json(['id' => $existing->id]);
            }
            $recipient = $this->recipient($current, $conversation, $member->type);
            $id = DB::table('messages')->insertGetId($key + ['body' => $input['body'], 'created_at' => now()]);
            if ($file !== null) {
                DB::table('message_files')->insert(['message_id' => $id, 'filename' => $filename, 'content_hash' => hash('sha256', $bytes), 'encoded_contents' => base64_encode($bytes)]);
            }
            if ($reference !== null) {
                DB::table('message_references')->insert(['message_id' => $id] + $reference);
            }
            DB::table('conversations')->where('id', $conversation)->update(['last_activity_at' => now()]);
            DB::table('conversation_members')->where('conversation_id', $conversation)->update(['archived_at' => null]);
            $this->notifications->message($id, $conversation, $recipient->user_id, $recipient->muted_at === null, $member->type);

            return response()->json(['id' => $id], 201);
        });
    }

    public function attachment(Request $request, int $conversation, int $message): Response
    {
        $current = $this->sessions->current($request);
        abort_unless($this->access->canRead($current, $conversation), 404);
        abort_unless(DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])->exists(), 404);
        $file = DB::table('message_files')->where('message_id', $message)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->encoded_contents, true);
        abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 500);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file->filename, 'attachment')]);
    }

    public function advanceReadCheckpoint(Request $request, int $conversation): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $conversation): void {
            $actor = $this->access->actor($current);
            abort_if($this->access->member($current, $conversation) === null, 404);
            $message = $request->validate(['message_id' => ['required', 'integer', 'min:1']])['message_id'];
            abort_unless(DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])->exists(), 404);
            DB::table('conversation_members')->where(['conversation_id' => $conversation, 'user_id' => $actor])
                ->where(fn (Builder $query) => $query->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $message))
                ->update(['last_read_message_id' => $message]);
        });

        return response()->noContent();
    }

    public function preferences(Request $request, int $conversation): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $conversation): void {
            $actor = $this->access->actor($current);
            abort_if($this->access->member($current, $conversation) === null, 404);
            $input = $request->validate(['archived' => ['sometimes', 'required', 'boolean'], 'muted' => ['sometimes', 'required', 'boolean']]);
            if ($input === []) {
                throw ValidationException::withMessages(['preferences' => 'Choose at least one conversation preference.']);
            }
            $changes = [];
            foreach ($input as $field => $value) {
                $changes[$field.'_at'] = $value ? now() : null;
            }
            DB::table('conversation_members')->where(['conversation_id' => $conversation, 'user_id' => $actor])->update($changes);
        });

        return response()->noContent();
    }

    private function recipient(array $current, int $conversation, string $type): object
    {
        $actor = $current['user']->id;
        $members = DB::table('conversation_members')->where('conversation_id', $conversation)->where('user_id', '<>', $actor);
        if ($type === 'design') {
            $assignment = $this->access->designAssignment($conversation);
            abort_unless(in_array($assignment?->status, ['queued', 'working', 'paused', 'spv_review', 'spv_revision', 'orderer_review', 'minor_estimate', 'minor_queued', 'replacement', 'handoff'], true), 403);
            $members->where('user_id', $actor === $assignment->designer_id ? $assignment->user_id : $assignment->designer_id);
        }
        if ($type === 'support') {
            $ticket = DB::table('support_tickets')->where('conversation_id', $conversation)->first();
            abort_unless($ticket !== null && $ticket->status !== 'resolved', 403);
            $members->where('user_id', $actor === $ticket->reporter_user_id ? $ticket->assignee_user_id : $ticket->reporter_user_id);
        }
        $recipient = $members->first(['user_id', 'muted_at']);
        abort_if($recipient === null, 409);
        $role = $this->accounts->activeAccounts()->where('users.id', $recipient->user_id)->value('user_roles.role');
        if ($type === 'design') {
            abort_unless($role !== null && ($actor === $assignment->designer_id || in_array($role, PortalDesignRequestAccess::DESIGNER_ROLES, true)), 403);
        } elseif ($type === 'support') {
            abort_unless($ticket !== null && $ticket->status !== 'resolved' && $role !== null, 403);
            abort_unless($actor === $ticket->assignee_user_id || in_array($role, ['admin', ...PortalSession::CREATIVE_LEADERS], true), 403);
        } else {
            abort_unless($this->access->writable($current['role'], $role), 403);
        }

        return $recipient;
    }
}
