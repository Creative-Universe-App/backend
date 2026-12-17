<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Http\Responses\RetailBranchResponse;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use App\Services\Retail\RetailBranchChanges;
use App\Services\Retail\RetailKvAccess;
use App\Services\Retail\RetailKvEvents;
use App\Services\Retail\RetailKvPerformance;
use App\Services\Retail\RetailKvStatus;
use App\Services\Retail\UpdateRetailKvStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RetailKvController
{
    private const REPORT_PERMISSION = 'retail.performance.view';

    public function __construct(
        private PortalSession $sessions,
        private PortalAccountAccess $accounts,
        private RetailBranchChanges $branches,
        private RetailKvEvents $events,
        private RetailKvPerformance $performanceReport,
        private UpdateRetailKvStatus $statusChanges,
        private RetailKvAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->access->visible($this->sessions->currentActor($request)->toSessionArray())->orderByDesc('id')->paginate(25));
    }

    public function designers(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed && in_array($current->roleValue(), [PortalRole::Admin->value, PortalRole::Manager->value], true), 403);
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]);
        $designers = $this->accounts->activeAccounts()->where('user_roles.role', PortalRole::CreativeDesigner->value)
            ->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(25, ['users.id', 'users.name']);

        return response()->json($designers);
    }

    public function storeTasks(Request $request, int $store): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);

        return response()->json($this->access->visible($current->toSessionArray())->where('store_id', $store)->orderByDesc('id')->paginate(25));
    }

    public function show(Request $request, int $task): JsonResponse
    {
        $row = $this->access->visible($this->sessions->currentActor($request)->toSessionArray())->find($task);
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
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $task): JsonResponse {
            $row = $this->access->visible($current->toSessionArray())->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $data = $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:support,draft,design,proof'], 'file' => ['required', 'file']]);
            $actor = $current->user->id;
            $manager = $current->role === PortalRole::Manager;
            $assigned = DB::table('retail_kv_people')->where(['task_id' => $task, 'user_id' => $actor, 'role' => 'designer'])->exists();
            $canUpload = match ($data['kind']) {
                'support' => $manager,
                'proof' => in_array($current->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true),
                default => $assigned && $current->role === PortalRole::CreativeDesigner,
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
            abort_if($row->status === RetailKvStatus::Cancelled->value || ($row->status === RetailKvStatus::Sent->value && $data['kind'] !== 'proof'), 409);
            abort_if($data['kind'] === 'draft' && $row->status !== RetailKvStatus::Pending->value, 409);
            abort_if($data['kind'] === 'design' && ! in_array($row->status, [RetailKvStatus::Designing->value, RetailKvStatus::DesignApproved->value], true), 409);
            $last = DB::table('retail_kv_files')->where(['task_id' => $task, 'kind' => $data['kind']])->orderByDesc('version')->lockForUpdate()->value('version');
            $version = 1 + (int) $last;
            $id = DB::table('retail_kv_files')->insertGetId($key + [
                'uploader_id' => $actor, 'kind' => $data['kind'], 'version' => $version,
                'name' => $name, 'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'encoded_contents' => base64_encode($bytes), 'content_hash' => $hash, 'created_at' => now(),
            ]);
            $this->events->record($task, $actor, 'file_uploaded', ['file_id' => $id, 'kind' => $data['kind'], 'version' => $version]);

            return response()->json(['id' => $id, 'version' => $version], 201);
        });
    }

    public function file(Request $request, int $task, int $file): Response
    {
        abort_unless($this->access->visible($this->sessions->currentActor($request)->toSessionArray())->where('id', $task)->exists(), 404);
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
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $task): JsonResponse {
            $this->leader($current);
            $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $data = $request->validate([
                'key' => ['required', 'uuid'], 'status' => ['required', 'in:'.implode(',', array_column(RetailKvStatus::cases(), 'value'))],
                'file_id' => ['required_if:status,draft_approved,design_approved,sent', 'integer'],
                'occurred_at' => ['required_if:status,draft_approved,design_approved,sent', 'date_format:Y-m-d H:i:s'],
                'note' => ['required_if:status,pending,cancelled', 'nullable', 'string', 'max:1000'],
            ]);

            return response()->json(['status' => $this->statusChanges->update($task, $row, $current->user->id, $data)]);
        });
    }

    public function deadline(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $task): JsonResponse {
            $this->leader($current);
            $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_if(in_array($row->status, [RetailKvStatus::Sent->value, RetailKvStatus::Cancelled->value], true), 409);
            $data = $request->validate(['deadline' => ['required', 'date_format:Y-m-d'], 'note' => ['required', 'string', 'max:1000']]);
            if ($row->deadline !== $data['deadline']) {
                DB::table('retail_kv_tasks')->where('id', $task)->update(['deadline' => $data['deadline'], 'updated_at' => now()]);
                $this->events->record($task, $current->user->id, 'deadline_changed', ['previous' => $row->deadline, 'current' => $data['deadline'], 'note' => $data['note']]);
            }

            return response()->json(['deadline' => $data['deadline']]);
        });
    }

    public function reportAccess(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $account): void {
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
        $current = $this->sessions->currentActor($request);
        abort_unless($current->state === PortalAccessState::Completed && (in_array($current->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true)
            || $this->accounts->activePermission($current->user->id, self::REPORT_PERMISSION)->exists()), 403);
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'compare_from' => ['required_with:compare_to', 'date_format:Y-m-d'],
            'compare_to' => ['required_with:compare_from', 'date_format:Y-m-d', 'after_or_equal:compare_from'],
        ]);
        $report = $this->performanceReport->forPeriod(['from' => $input['from'], 'to' => $input['to']]);
        if (isset($input['compare_from'], $input['compare_to'])) {
            $report['comparison'] = $this->performanceReport->forPeriod(['from' => $input['compare_from'], 'to' => $input['compare_to']]);
        }

        return response()->json($report);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request): JsonResponse {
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
                $result = $this->branches->createBranch($data['branch'], $actor);
                if ($result['branch'] === null) {
                    return RetailBranchResponse::conflict($result['candidates']);
                }
                $values['store_id'] = $result['branch']->id;
            }
            $id = DB::table('retail_kv_tasks')->insertGetId($key + $values + ['fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
            $this->replacePeople($id, 'designer', $assignees);
            $this->replacePeople($id, 'cc', $cc);
            $this->events->record($id, $actor, 'created', $values + ['assignees' => $assignees, 'cc' => $cc]);

            return response()->json(['id' => $id], 201);
        });
    }

    public function people(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $task): JsonResponse {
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
                $this->events->record($task, $actor, 'people_changed', $changes);
            }

            return response()->json(['id' => $task]);
        });
    }

    private function leader(PortalActor $current): void
    {
        abort_unless($current->state === PortalAccessState::Completed && in_array($current->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true), 403);
    }

    private function manager(PortalActor $current): int
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Manager, 403);
        DB::table('users')->where('id', $current->user->id)->lockForUpdate()->value('id');

        return $current->user->id;
    }

    private function validatePeople(array $assignees, array $cc): void
    {
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $assignees)->where('user_roles.role', PortalRole::CreativeDesigner->value)->count() === count($assignees), 422);
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $cc)->count() === count($cc), 422);
    }

    private function replacePeople(int $task, string $role, array $users): void
    {
        DB::table('retail_kv_people')->where(['task_id' => $task, 'role' => $role])->delete();
        foreach ($users as $user) {
            DB::table('retail_kv_people')->insert(['task_id' => $task, 'user_id' => $user, 'role' => $role]);
        }
    }
}
