<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RetailKvController
{
    private const REPORT_PERMISSION = 'retail.performance.view';

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private RetailStoreController $stores, private PortalNotificationStore $notifications) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->visible($this->sessions->current($request))->orderByDesc('id')->paginate(25));
    }

    public function designers(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', 'manager'], true), 403);
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]);
        $designers = $this->accounts->activeAccounts()->where('user_roles.role', 'creative_designer')
            ->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(25, ['users.id', 'users.name']);

        return response()->json($designers);
    }

    public function storeTasks(Request $request, int $store): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);

        return response()->json($this->visible($current)->where('store_id', $store)->orderByDesc('id')->paginate(25));
    }

    public function show(Request $request, int $task): JsonResponse
    {
        $row = $this->visible($this->sessions->current($request))->find($task);
        abort_if($row === null, 404);
        $row->people = DB::table('retail_kv_people')->where('task_id', $task)->orderBy('role')->orderBy('user_id')->get(['user_id', 'role']);
        $row->files = DB::table('retail_kv_files')->where('task_id', $task)->orderBy('id')->get(['id', 'kind', 'version', 'name', 'mime_type', 'created_at']);
        $row->history = DB::table('retail_kv_events')->where('task_id', $task)->orderBy('id')->get(['actor_id', 'type', 'details', 'created_at'])
            ->map(function (object $event): object {
                $event->details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);

                return $event;
            });

        return response()->json($row);
    }

    public function upload(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $task): JsonResponse {
            $row = $this->visible($current)->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $data = $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:support,draft,design,proof'], 'file' => ['required', 'file']]);
            $actor = $current['user']->id;
            $manager = $current['role'] === 'manager';
            $assigned = DB::table('retail_kv_people')->where(['task_id' => $task, 'user_id' => $actor, 'role' => 'designer'])->exists();
            $canUpload = match ($data['kind']) {
                'support' => $manager,
                'proof' => in_array($current['role'], PortalSession::CREATIVE_LEADERS, true),
                default => $assigned && $current['role'] === 'creative_designer',
            };
            abort_unless($canUpload, 403);
            $file = $data['file'];
            $name = $file->getClientOriginalName();
            abort_if($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name), 422, 'The file name is invalid.');
            $bytes = file_get_contents($file->getRealPath());
            abort_if($bytes === false || $bytes === '', 422);
            $key = ['task_id' => $task, 'upload_key' => strtolower($data['key'])];
            $hash = hash('sha256', $bytes);
            $existing = DB::table('retail_kv_files')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->uploader_id === $actor && $existing->kind === $data['kind'] && hash_equals($existing->content_hash, $hash)
                    && $existing->name === $name, 409);
                $stored = base64_decode($existing->encoded_contents, true);
                abort_unless($stored !== false && hash_equals($existing->content_hash, hash('sha256', $stored)), 409, 'The stored file failed its integrity check.');

                return response()->json(['id' => $existing->id, 'version' => $existing->version]);
            }
            abort_if($row->status === 'cancelled' || ($row->status === 'sent' && $data['kind'] !== 'proof'), 409);
            abort_if($data['kind'] === 'draft' && $row->status !== 'pending', 409);
            abort_if($data['kind'] === 'design' && ! in_array($row->status, ['designing', 'design_approved'], true), 409);
            $last = DB::table('retail_kv_files')->where(['task_id' => $task, 'kind' => $data['kind']])->orderByDesc('version')->lockForUpdate()->value('version');
            $version = 1 + (int) $last;
            $id = DB::table('retail_kv_files')->insertGetId($key + [
                'uploader_id' => $actor, 'kind' => $data['kind'], 'version' => $version,
                'name' => $name, 'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'encoded_contents' => base64_encode($bytes), 'content_hash' => $hash, 'created_at' => now(),
            ]);
            $this->event($task, $actor, 'file_uploaded', ['file_id' => $id, 'kind' => $data['kind'], 'version' => $version]);

            return response()->json(['id' => $id, 'version' => $version], 201);
        });
    }

    public function file(Request $request, int $task, int $file): Response
    {
        abort_unless($this->visible($this->sessions->current($request))->where('id', $task)->exists(), 404);
        $row = DB::table('retail_kv_files')->where('task_id', $task)->find($file);
        abort_if($row === null, 404);

        $bytes = base64_decode($row->encoded_contents, true);
        abort_if($bytes === false || ! hash_equals($row->content_hash, hash('sha256', $bytes)), 500, 'The stored file failed its integrity check.');

        return response($bytes, 200, [
            'Content-Type' => $row->mime_type, 'Content-Disposition' => 'attachment',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function status(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $task): JsonResponse {
            $this->leader($current);
            $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $data = $request->validate([
                'key' => ['required', 'uuid'], 'status' => ['required', 'in:pending,draft_approved,designing,design_approved,sent,cancelled'],
                'file_id' => ['required_if:status,draft_approved,design_approved,sent', 'integer'],
                'occurred_at' => ['required_if:status,draft_approved,design_approved,sent', 'date_format:Y-m-d H:i:s'],
                'note' => ['required_if:status,pending,cancelled', 'nullable', 'string', 'max:1000'],
            ]);
            $key = strtolower($data['key']);
            $existing = DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'status'])->where('details->key', $key)->lockForUpdate()->first();
            $payload = ['status' => $data['status'], 'file_id' => isset($data['file_id']) ? (int) $data['file_id'] : null,
                'occurred_at' => $data['occurred_at'] ?? null, 'note' => $data['note'] ?? null];
            if ($existing !== null) {
                $saved = json_decode($existing->details, true, flags: JSON_THROW_ON_ERROR);
                abort_unless($existing->actor_id === $current['user']->id && $saved['payload'] === $payload, 409);

                return response()->json(['status' => $row->status]);
            }
            $allowed = match ($row->status) {
                'pending' => ['draft_approved', 'cancelled'],
                'draft_approved' => ['pending', 'designing', 'cancelled'],
                'designing' => ['design_approved', 'cancelled'],
                'design_approved' => ['designing', 'design_approved', 'sent', 'cancelled'],
                default => [],
            };
            abort_unless(in_array($payload['status'], $allowed, true), 409);
            abort_if($row->status === 'design_approved' && $payload['status'] === 'designing' && ! filled($payload['note']), 422);
            $changes = ['status' => $payload['status'], 'updated_at' => now()];
            if (in_array($payload['status'], ['draft_approved', 'design_approved', 'sent'], true)) {
                $kind = $payload['status'] === 'draft_approved' ? 'draft' : 'design';
                $file = DB::table('retail_kv_files')->where(['task_id' => $task, 'kind' => $kind])->orderByDesc('version')->lockForUpdate()->first();
                abort_unless($file !== null && $file->id === $payload['file_id'], 409);
                $bytes = base64_decode($file->encoded_contents, true);
                abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 409, 'The reviewed file failed its integrity check.');
                abort_if($payload['occurred_at'] < $file->created_at || $payload['occurred_at'] > now()->toDateTimeString(), 422);
                if ($payload['status'] === 'design_approved') {
                    $changes['approved_file_id'] = $file->id;
                }
                if ($payload['status'] === 'sent') {
                    abort_unless($row->approved_file_id === $file->id, 409);
                    $approval = DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'status'])
                        ->where('details->payload->status', 'design_approved')->orderByDesc('id')->lockForUpdate()->first();
                    $approvedAt = $approval === null ? null : json_decode($approval->details, true, flags: JSON_THROW_ON_ERROR)['payload']['occurred_at'];
                    abort_unless($approvedAt !== null && $payload['occurred_at'] >= $approvedAt, 409);
                    $changes['sent_at'] = $payload['occurred_at'];
                }
            }
            DB::table('retail_kv_tasks')->where('id', $task)->update($changes);
            $this->event($task, $current['user']->id, 'status', ['key' => $key, 'from' => $row->status, 'payload' => $payload]);

            return response()->json(['status' => $payload['status']]);
        });
    }

    public function deadline(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $task): JsonResponse {
            $this->leader($current);
            $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_if(in_array($row->status, ['sent', 'cancelled'], true), 409);
            $data = $request->validate(['deadline' => ['required', 'date_format:Y-m-d'], 'note' => ['required', 'string', 'max:1000']]);
            if ($row->deadline !== $data['deadline']) {
                DB::table('retail_kv_tasks')->where('id', $task)->update(['deadline' => $data['deadline'], 'updated_at' => now()]);
                $this->event($task, $current['user']->id, 'deadline_changed', ['previous' => $row->deadline, 'current' => $data['deadline'], 'note' => $data['note']]);
            }

            return response()->json(['deadline' => $data['deadline']]);
        });
    }

    public function reportAccess(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            $actor = $this->manager($current);
            $input = $request->validate(['granted' => ['required', 'boolean']]);
            abort_if(DB::table('users')->where('id', $account)->lockForUpdate()->value('id') === null, 404);
            $active = $this->accounts->activePermission($account, self::REPORT_PERMISSION);
            $existing = (clone $active)->lockForUpdate()->value('id');
            $grant = (bool) $input['granted'];
            if ($grant === ($existing !== null)) {
                return;
            }
            if ($grant) {
                abort_unless($this->accounts->activeAccounts()->where('users.id', $account)->exists(), 409);
                DB::table('user_permissions')->insert(['user_id' => $account, 'permission' => self::REPORT_PERMISSION, 'granted_by_user_id' => $actor, 'granted_at' => now()]);
            } else {
                $active->update(['ended_at' => now()]);
            }
            $this->accounts->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', ['permission' => self::REPORT_PERMISSION, 'granted' => $grant]);
        });

        return response()->noContent();
    }

    public function performance(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && (in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)
            || $this->accounts->activePermission($current['user']->id, self::REPORT_PERMISSION)->exists()), 403);
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'compare_from' => ['required_with:compare_to', 'date_format:Y-m-d'],
            'compare_to' => ['required_with:compare_from', 'date_format:Y-m-d', 'after_or_equal:compare_from'],
        ]);
        $report = $this->performancePeriod(['from' => $input['from'], 'to' => $input['to']]);
        if (isset($input['compare_from'], $input['compare_to'])) {
            $report['comparison'] = $this->performancePeriod(['from' => $input['compare_from'], 'to' => $input['compare_to']]);
        }

        return response()->json($report);
    }

    private function performancePeriod(array $period): array
    {
        $from = CarbonImmutable::parse($period['from'], 'Asia/Jakarta')->startOfDay()->utc();
        $until = CarbonImmutable::parse($period['to'], 'Asia/Jakarta')->addDay()->startOfDay()->utc();
        $tasks = DB::table('retail_kv_tasks')->where('created_at', '>=', $from)->where('created_at', '<', $until)->get();
        $statuses = $tasks->countBy('status');
        $totals = ['on_time' => 0, 'sent_late' => 0, 'open_overdue' => 0, 'no_deadline' => 0];
        $durations = [];
        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        foreach ($tasks as $task) {
            if ($task->status === 'cancelled') {
                continue;
            }
            if ($task->sent_at !== null) {
                $durations[] = CarbonImmutable::parse($task->created_at)->diffInSeconds(CarbonImmutable::parse($task->sent_at));
            }
            if ($task->deadline === null) {
                $totals['no_deadline']++;
            } elseif ($task->sent_at !== null) {
                $sentDate = CarbonImmutable::parse($task->sent_at, 'UTC')->setTimezone('Asia/Jakarta')->toDateString();
                $totals[$sentDate <= $task->deadline ? 'on_time' : 'sent_late']++;
            } elseif ($task->deadline < $today) {
                $totals['open_overdue']++;
            }
        }
        $queue = $tasks->whereNotIn('status', ['sent', 'cancelled'])->groupBy('status')->map(fn ($rows) => $rows->pluck('id')->values());
        $lastChanges = DB::table('retail_kv_events')->whereIn('task_id', $tasks->pluck('id'))->where('type', 'status')
            ->orderByDesc('id')->get(['task_id', 'created_at'])->unique('task_id')->keyBy('task_id');
        $waiting = $tasks->whereNotIn('status', ['sent', 'cancelled'])->groupBy('status')->map(function ($rows) use ($lastChanges): array {
            $durations = $rows->map(function ($task) use ($lastChanges): float {
                $started = $lastChanges->get($task->id)?->created_at ?? $task->created_at;

                return max(0, CarbonImmutable::parse($started)->diffInSeconds(now()));
            });

            return ['task_ids' => $rows->pluck('id')->values(), 'average_wait_seconds' => $durations->avg()];
        });

        return $totals + [
            'period' => $period, 'total' => $tasks->count(), 'statuses' => (object) $statuses->all(),
            'cancelled' => $statuses->get('cancelled', 0),
            'completion_ratio' => $tasks->isEmpty() ? null : $statuses->get('sent', 0) / $tasks->count(),
            'average_completion_seconds' => $durations === [] ? null : array_sum($durations) / count($durations),
            'active_queue' => (object) $queue->all(), 'waiting_by_status' => (object) $waiting->all(),
        ];
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->manager($current);
            $data = $request->validate([
                'key' => ['required', 'uuid'], 'store_id' => ['required_without:branch', 'prohibits:branch', 'integer', 'exists:retail_stores,id'],
                'branch' => ['required_without:store_id', 'array:key,name,location,official_branch_code,confirm_distinct'],
                'branch.key' => ['required_with:branch', 'uuid'],
                'branch.name' => ['required_with:branch', 'string', 'max:150'],
                'branch.location' => ['exclude_without:branch', 'required_without:branch.official_branch_code', 'nullable', 'string', 'max:250'],
                'branch.official_branch_code' => ['nullable', 'string', 'max:60'],
                'branch.confirm_distinct' => ['sometimes', 'boolean'],
                'vendor_id' => ['required', 'integer', 'exists:retail_vendors,id'], 'title' => ['nullable', 'string', 'max:180'],
                'vendor_pic' => ['nullable', 'string', 'max:180'], 'deadline' => ['nullable', 'date_format:Y-m-d'],
                'assignees' => ['required', 'array', 'list', 'min:1'], 'assignees.*' => ['required', 'integer', 'distinct'],
                'cc' => ['sometimes', 'array', 'list'], 'cc.*' => ['required', 'integer', 'distinct'],
            ]);
            $assignees = array_map(intval(...), $data['assignees']);
            $cc = array_map(intval(...), $data['cc'] ?? []);
            sort($assignees);
            sort($cc);
            $values = [
                'store_id' => isset($data['store_id']) ? (int) $data['store_id'] : null, 'vendor_id' => (int) $data['vendor_id'],
                'title' => $data['title'] ?? null, 'vendor_pic' => $data['vendor_pic'] ?? null, 'deadline' => $data['deadline'] ?? null,
            ];
            $fingerprint = hash('sha256', json_encode([$values, $data['branch'] ?? null, $assignees, $cc], JSON_THROW_ON_ERROR));
            $key = ['created_by' => $actor, 'create_key' => strtolower($data['key'])];
            $existing = DB::table('retail_kv_tasks')->where($key)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409);

                return response()->json(['id' => $existing->id]);
            }
            $this->validatePeople($assignees, $cc);
            if (isset($data['branch'])) {
                $result = $this->stores->createBranch($data['branch'], $actor);
                if ($result->getStatusCode() === 409) {
                    return $result;
                }
                $values['store_id'] = $result->getData()->id;
            }
            $id = DB::table('retail_kv_tasks')->insertGetId($key + $values + ['fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
            $this->replacePeople($id, 'designer', $assignees);
            $this->replacePeople($id, 'cc', $cc);
            $this->event($id, $actor, 'created', $values + ['assignees' => $assignees, 'cc' => $cc]);

            return response()->json(['id' => $id], 201);
        });
    }

    public function people(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $task): JsonResponse {
            $actor = $this->manager($current);
            $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $data = $request->validate([
                'assignees' => ['sometimes', 'required', 'array', 'list', 'min:1'], 'assignees.*' => ['required', 'integer', 'distinct'],
                'cc' => ['sometimes', 'array', 'list'], 'cc.*' => ['required', 'integer', 'distinct'],
            ]);
            abort_if($data === [], 422);
            $assignees = array_map(intval(...), $data['assignees'] ?? []);
            $cc = array_map(intval(...), $data['cc'] ?? []);
            sort($assignees);
            sort($cc);
            $this->validatePeople($assignees, $cc);
            $changes = [];
            foreach (['assignees' => 'designer', 'cc' => 'cc'] as $field => $role) {
                if (array_key_exists($field, $data)) {
                    $next = $field === 'cc' ? $cc : $assignees;
                    $previous = DB::table('retail_kv_people')->where(['task_id' => $task, 'role' => $role])
                        ->orderBy('user_id')->pluck('user_id')->all();
                    if ($previous !== $next) {
                        $this->replacePeople($task, $role, $next);
                        $changes[$field] = ['before' => $previous, 'after' => $next];
                    }
                }
            }
            if ($changes !== []) {
                $this->event($task, $actor, 'people_changed', $changes);
            }

            return response()->json(['id' => $task]);
        });
    }

    private function visible(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);
        $query = DB::table('retail_kv_tasks')->select(['id', 'store_id', 'vendor_id', 'title', 'vendor_pic', 'deadline', 'status', 'sent_at', 'created_at']);
        if (! in_array($current['role'], PortalSession::CREATIVE_LEADERS, true)) {
            $query->whereIn('id', DB::table('retail_kv_people')->where('user_id', $current['user']->id)
                ->whereIn('role', $current['role'] === 'creative_designer' ? ['designer', 'cc'] : ['cc'])->select('task_id'));
        }

        return $query;
    }

    public function canView(array $current, int $task): bool
    {
        return $this->visible($current)->where('id', $task)->exists();
    }

    private function leader(array $current): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], PortalSession::CREATIVE_LEADERS, true), 403);
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
        DB::table('users')->where('id', $current['user']->id)->lockForUpdate()->value('id');

        return $current['user']->id;
    }

    private function validatePeople(array $assignees, array $cc): void
    {
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $assignees)->where('user_roles.role', 'creative_designer')->count() === count($assignees), 422);
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $cc)->count() === count($cc), 422);
    }

    private function replacePeople(int $task, string $role, array $users): void
    {
        DB::table('retail_kv_people')->where(['task_id' => $task, 'role' => $role])->delete();
        foreach ($users as $user) {
            DB::table('retail_kv_people')->insert(['task_id' => $task, 'user_id' => $user, 'role' => $role]);
        }
    }

    private function event(int $task, int $actor, string $type, array $details): void
    {
        $id = DB::table('retail_kv_events')->insertGetId(['task_id' => $task, 'actor_id' => $actor, 'type' => $type, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        $recipients = DB::table('retail_kv_people')->where('task_id', $task)->where('user_id', '!=', $actor)->distinct()->pluck('user_id')->all();
        $leaders = $this->accounts->activeAccounts()->whereIn('user_roles.role', PortalSession::CREATIVE_LEADERS)
            ->where('users.id', '!=', $actor)->pluck('users.id')->all();
        $recipients = array_merge($recipients, $leaders);
        $this->notifications->retailEvent($task, $id, $recipients);
    }
}
