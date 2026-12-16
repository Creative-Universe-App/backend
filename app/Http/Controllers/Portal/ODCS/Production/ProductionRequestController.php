<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ProductionRequestController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $kind = $request->validate(['kind' => ['sometimes', 'required', 'in:video,photo']])['kind'] ?? null;

        $tasks = $this->visible($current)
            ->join('production_request_briefs as briefs', fn ($join) => $join->on('briefs.production_request_id', '=', 'production_requests.id')
                ->on('briefs.version', '=', 'production_requests.brief_version'))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->orderByDesc('production_requests.id')->paginate(25, ['production_requests.id', 'kind', 'status', 'brief_version', 'submitted_at', 'briefs.details']);

        return response()->json($tasks->through(function (object $task): object {
            $task->title = json_decode($task->details, true, flags: JSON_THROW_ON_ERROR)['title'] ?? null;
            unset($task->details);

            return $task;
        }));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->orderer($current);
            $input = $request->validate([
                'key' => ['required', 'uuid'], 'kind' => ['required', 'in:video,photo'], 'details' => ['present', 'array'],
            ]);
            $kind = $input['kind'];
            abort_if($kind === 'video' && $current['role'] === 'manager', 403);
            $details = $this->encode($this->validateDetails($kind, $input['details'], complete: false));
            $fingerprint = hash('sha256', "$kind:$details");
            $key = ['created_by' => $actor, 'create_key' => strtolower($input['key'])];
            $inserted = DB::table('production_requests')->insertOrIgnore($key + [
                'orderer_id' => $actor, 'kind' => $kind, 'status' => 'draft',
                'initial_fingerprint' => $fingerprint, 'created_at' => now(),
            ]);
            $task = DB::table('production_requests')->where($key)->lockForUpdate()->first();
            abort_unless($task !== null && hash_equals($task->initial_fingerprint, $fingerprint), 409);
            if ($inserted === 1) {
                $this->storeBrief($task->id, 1, $actor, $details);
            }

            return $this->result($task, $inserted === 1 ? 201 : 200, lock: true);
        });
    }

    public function show(Request $request, int $production): JsonResponse
    {
        return $this->result($this->task($this->sessions->current($request), $production));
    }

    public function history(Request $request, int $production): JsonResponse
    {
        $task = $this->task($this->sessions->current($request), $production);
        $approvals = DB::table('production_brief_approvals')->where('production_request_id', $task->id)
            ->orderBy('approved_at')->get(['version', 'side', 'actor_id', 'approved_at'])->groupBy('version');
        $briefs = DB::table('production_request_briefs')->where('production_request_id', $task->id)
            ->orderByDesc('version')->paginate(25, ['version', 'author_id', 'details', 'created_at']);

        return response()->json($briefs->through(fn (object $brief) => [
            'version' => $brief->version, 'author_id' => $brief->author_id, 'created_at' => $brief->created_at,
            'details' => json_decode($brief->details, true, flags: JSON_THROW_ON_ERROR),
            'approvals' => $approvals->get($brief->version, []),
        ]));
    }

    public function updateBrief(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            $actor = $this->orderer($current);
            $task = $this->task($current, $production, lock: true);
            abort_unless($task->orderer_id === $actor, 404);
            $input = $request->validate(['version' => ['required', 'integer', 'min:1'], 'details' => ['present', 'array']]);
            $version = (int) $input['version'];
            $details = $this->encode($this->validateDetails($task->kind, $input['details'], complete: $task->status !== 'draft'));
            if ($task->brief_version === $version + 1 && $this->encode($this->brief($task, lock: true)) === $details) {
                return $this->result($task, lock: true);
            }
            abort_unless(in_array($task->status, ['draft', 'brief_review'], true) && $task->brief_version === $version, 409);
            $this->storeBrief($production, $version + 1, $actor, $details);
            DB::table('production_requests')->where('id', $production)->update(['brief_version' => $version + 1]);
            $task->brief_version = $version + 1;

            return $this->result($task, lock: true);
        });
    }

    public function submit(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            $actor = $this->orderer($current);
            $task = $this->task($current, $production, lock: true);
            abort_unless($task->orderer_id === $actor, 404);
            $version = $this->version($request);
            abort_unless($task->brief_version === $version, 409);
            if ($task->submitted_at !== null) {
                return $this->result($task, lock: true);
            }
            abort_unless($task->status === 'draft', 409);
            $this->validateDetails($task->kind, $this->brief($task, lock: true), complete: true);
            $task->status = $task->kind === 'video' ? 'brief_review' : 'photo_pending';
            $task->submitted_at = now()->toDateTimeString();
            DB::table('production_requests')->where('id', $production)->update(['status' => $task->status, 'submitted_at' => $task->submitted_at]);

            return $this->result($task, lock: true);
        });
    }

    public function approveVideoBrief(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            $task = $this->task($current, $production, lock: true);
            abort_unless($task->kind === 'video', 404);
            $actor = $current['user']->id;
            $side = $task->orderer_id === $actor ? 'orderer' : 'manager';
            abort_unless($side === 'orderer' || $current['role'] === 'manager', 403);
            $version = $this->version($request);
            abort_unless($task->brief_version === $version, 409);
            $approvals = DB::table('production_brief_approvals')->where(['production_request_id' => $production, 'version' => $version]);
            $existing = (clone $approvals)->where('side', $side)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless($existing->actor_id === $actor, 409);

                return $this->result($task, lock: true);
            }
            abort_unless($task->status === 'brief_review', 409);
            $at = now()->toDateTimeString();
            DB::table('production_brief_approvals')->insert([
                'production_request_id' => $production, 'version' => $version, 'actor_id' => $actor, 'side' => $side, 'approved_at' => $at,
            ]);
            if ($approvals->lockForUpdate()->get(['side'])->count() === 2) {
                $task->status = 'preproduction';
                $task->approved_brief_version = $version;
                $task->brief_approved_at = $at;
                DB::table('production_requests')->where('id', $production)->update([
                    'status' => 'preproduction', 'approved_brief_version' => $version, 'brief_approved_at' => $at,
                ]);
            }

            return $this->result($task, lock: true);
        });
    }

    private function validateDetails(string $kind, array $details, bool $complete): array
    {
        $required = $complete ? 'required' : 'nullable';
        $fields = [
            'title' => [$required, 'string', 'max:255'],
            'requested_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'reference_links' => ['sometimes', 'array', 'list'],
            'reference_links.*' => ['required', 'url:http,https', 'max:2048'],
        ];
        $fields += $kind === 'video' ? [
            'purpose' => [$required, 'string', 'max:4000'],
            'duration_seconds' => [$required, 'integer', 'min:1'],
            'concept' => [$required, 'string', 'max:4000'],
            'distribution_channel' => [$required, 'string', 'max:255'],
        ] : [
            'photo_kind' => [$required, 'in:product,model'],
            'subject' => [$required, 'string', 'max:4000'],
            'model' => ['nullable', 'string', 'max:255'],
        ];
        $rules = ['details' => 'array:'.implode(',', array_diff(array_keys($fields), ['reference_links.*']))];
        foreach ($fields as $key => $conditions) {
            $rules['details.'.$key] = $conditions;
        }
        $valid = Validator::make(['details' => $details], $rules)->validate()['details'];
        if (isset($valid['duration_seconds'])) {
            $valid['duration_seconds'] = (int) $valid['duration_seconds'];
        }

        return $valid;
    }

    private function visible(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);
        $supervisor = in_array($current['role'], ['admin', 'manager'], true);

        return DB::table('production_requests')->where(function (Builder $query) use ($current, $supervisor): void {
            $query->where('orderer_id', $current['user']->id);
            if ($supervisor) {
                $query->orWhereNotNull('submitted_at');
            }
        });
    }

    private function orderer(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $this->accounts->canOrderOdcs($current['role']), 403);

        return $current['user']->id;
    }

    private function task(array $current, int $id, bool $lock = false): object
    {
        $task = $this->visible($current)->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($id);
        abort_if($task === null, 404);

        return $task;
    }

    private function version(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
    }

    private function storeBrief(int $id, int $version, int $author, string $details): void
    {
        DB::table('production_request_briefs')->insert([
            'production_request_id' => $id, 'version' => $version, 'author_id' => $author, 'details' => $details, 'created_at' => now(),
        ]);
    }

    private function brief(object $task, bool $lock = false): array
    {
        $data = DB::table('production_request_briefs')->where(['production_request_id' => $task->id, 'version' => $task->brief_version])
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->value('details');

        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function encode(array $details): string
    {
        ksort($details);

        return json_encode($details, JSON_THROW_ON_ERROR);
    }

    private function result(object $task, int $status = 200, bool $lock = false): JsonResponse
    {
        return response()->json([
            'id' => $task->id, 'kind' => $task->kind, 'status' => $task->status, 'brief_version' => $task->brief_version,
            'orderer_id' => $task->orderer_id, 'created_by' => $task->created_by,
            'details' => $this->brief($task, $lock), 'approved_brief_version' => $task->approved_brief_version,
            'submitted_at' => $task->submitted_at, 'brief_approved_at' => $task->brief_approved_at,
        ], $status);
    }
}
