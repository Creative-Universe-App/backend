<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Retail\RetailBranchIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RetailStoreController
{
    private const PROFILE = ['id', 'code', 'name', 'location', 'official_branch_code', 'revision'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $this->requireReader($request);
        $input = $request->validate([
            'q' => ['sometimes', 'required', 'string', 'max:250'], 'unscheduled' => ['sometimes', 'required', 'boolean'],
        ]);
        $search = $input['q'] ?? null;
        $stores = DB::table('retail_stores')->when($search !== null, fn (Builder $query) => $query->where(
            fn (Builder $fields) => $fields->whereLike('name', "%$search%")->orWhereLike('location', "%$search%")
                ->orWhere('official_code_key', $this->hashNormalized($search))
        ))->when($input['unscheduled'] ?? false, fn (Builder $query) => $query->whereNotExists(
            DB::table('retail_store_openings')->whereColumn('retail_store_id', 'retail_stores.id')
                ->where('status', '!=', 'cancelled')->whereNotNull('scheduled')
        ));

        return response()->json($stores->orderBy('name')->orderBy('id')->paginate(25, self::PROFILE));
    }

    public function vendors(Request $request): JsonResponse
    {
        $this->requireReader($request, allowGrant: false);

        return response()->json(['vendors' => DB::table('retail_vendors')->orderBy('name')->get(['id', 'code', 'name'])]);
    }

    public function access(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $actor = $current['user']->id;
            $input = $request->validate(['granted' => ['required', 'boolean']]);
            $target = DB::table('users')->where('id', $account)->lockForUpdate()->value('id');
            abort_if($target === null, 404);
            $grant = (bool) $input['granted'];
            $active = $this->accounts->activePermission($account, PortalAccountAccess::RETAIL_BRANDING_VIEW);
            $existing = (clone $active)->lockForUpdate()->value('id');
            if ($grant === ($existing !== null)) {
                return;
            }
            if ($grant) {
                abort_unless($this->accounts->activeAccounts()->where('users.id', $account)->exists(), 409);
                DB::table('user_permissions')->insert([
                    'user_id' => $account, 'permission' => PortalAccountAccess::RETAIL_BRANDING_VIEW,
                    'granted_by_user_id' => $actor, 'granted_at' => now(),
                ]);
            } else {
                $active->update(['ended_at' => now()]);
            }
            $this->accounts->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', [
                'permission' => PortalAccountAccess::RETAIL_BRANDING_VIEW, 'granted' => $grant,
            ]);
        });

        return response()->noContent();
    }

    public function show(Request $request, int $store): JsonResponse
    {
        $this->requireReader($request);
        $branch = DB::table('retail_stores')->find($store, self::PROFILE);
        abort_if($branch === null, 404);

        return response()->json($branch);
    }

    public function history(Request $request, int $store): JsonResponse
    {
        $this->requireReader($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);
        $events = DB::table('retail_store_events')->where('retail_store_id', $store)->orderByDesc('revision')
            ->paginate(25, ['revision', 'actor_id', 'event_type', 'previous_values', 'new_values', 'reason', 'occurred_at']);

        return response()->json($events->through(function (object $event): object {
            $event->previous_values = json_decode($event->previous_values ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $event->new_values = json_decode($event->new_values, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        }));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->manager($current);
            $data = $request->validate($this->rules() + ['key' => ['required', 'uuid'], 'confirm_distinct' => ['sometimes', 'required', 'boolean']]);

            return $this->createBranch($data, $actor);
        });
    }

    public function createBranch(array $data, int $actor): JsonResponse
    {
        $branch = $this->fields($data);
        $identity = $this->identity($branch);
        $key = strtolower($data['key']);
        $table = DB::table('retail_stores');
        $fingerprint = hash('sha256', json_encode($branch, JSON_THROW_ON_ERROR));
        $keys = DB::table('retail_store_create_keys');
        $replay = (clone $keys)->where('create_key', $key)->lockForUpdate()->first();
        if ($replay !== null) {
            abort_unless(hash_equals($replay->fingerprint, $fingerprint), 409);

            return $this->result($replay->retail_store_id);
        }
        $matches = $this->matches($identity)->lockForUpdate()->get();
        if ($matches->count() === 1 && $this->sameBranch($matches->first(), $identity)) {
            $id = $matches->first()->id;
            $keys->insert(['create_key' => $key, 'retail_store_id' => $id, 'fingerprint' => $fingerprint]);

            return $this->result($id);
        }
        if ($matches->isNotEmpty()) {
            $columns = array_flip(self::PROFILE);

            return $this->conflict($matches->map(fn (object $candidate) => array_intersect_key((array) $candidate, $columns))->all());
        }
        $sameName = (clone $table)->where('name_key', $identity['name_key'])->orderBy('id')->limit(25)->lockForUpdate()->get(self::PROFILE);
        if ($sameName->isNotEmpty() && ! ($data['confirm_distinct'] ?? false)) {
            return $this->conflict($sameName->all());
        }
        $at = now();
        $id = $table->insertGetId($branch + $identity + [
            'code' => (string) Str::uuid(), 'created_at' => $at, 'updated_at' => $at,
        ]);
        $keys->insert(['create_key' => $key, 'retail_store_id' => $id, 'fingerprint' => $fingerprint]);
        $this->event($id, 1, $actor, null, $branch, null);

        return $this->result($id, 201);
    }

    public function update(Request $request, int $store): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $store): JsonResponse {
            $actor = $this->manager($current);
            $data = $request->validate($this->rules() + ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);
            $table = DB::table('retail_stores')->where('id', $store);
            $branch = (clone $table)->lockForUpdate()->first();
            abort_if($branch === null, 404);
            $previous = $this->fields((array) $branch);
            $next = $this->fields($data);
            $revision = (int) $data['revision'];
            if ($branch->revision === $revision + 1 && $previous === $next) {
                $event = DB::table('retail_store_events')->where(['retail_store_id' => $store, 'revision' => $branch->revision])->lockForUpdate()->first();
                abort_unless($event?->actor_id === $actor && $event->reason === $data['reason'], 409);

                return $this->result($store);
            }
            abort_unless($branch->revision === $revision, 409, 'The store changed. Reload it before saving.');
            $identity = $this->identity($next);
            $duplicates = $this->matches($identity)->where('id', '!=', $store)->lockForUpdate()->get(self::PROFILE);
            if ($duplicates->isNotEmpty()) {
                return $this->conflict($duplicates->all());
            }
            $table->update($next + $identity + ['revision' => $revision + 1, 'updated_at' => now()]);
            $this->event($store, $revision + 1, $actor, $previous, $next, $data['reason']);

            return $this->result($store);
        });
    }

    private function requireReader(Request $request, bool $allowGrant = true): void
    {
        $current = $this->sessions->current($request);
        abort_unless($allowGrant ? $this->accounts->canViewRetailBranding($current)
            : $current['state'] === 'completed' && in_array($current['role'], PortalSession::CREATIVE_LEADERS, true), 403);
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
        $actor = $current['user']->id;
        DB::table('users')->where('id', $actor)->lockForUpdate()->value('id');

        return $actor;
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'location' => ['required_without:official_branch_code', 'nullable', 'string', 'max:250'],
            'official_branch_code' => ['nullable', 'string', 'max:60'],
        ];
    }

    private function fields(array $input): array
    {
        return [
            'name' => Str::squish($input['name']),
            'location' => isset($input['location']) ? Str::squish($input['location']) : null,
            'official_branch_code' => isset($input['official_branch_code']) ? Str::squish($input['official_branch_code']) : null,
        ];
    }

    private function identity(array $branch): array
    {
        return [
            'name_key' => $this->hashNormalized($branch['name']),
            'official_code_key' => $branch['official_branch_code'] === null ? null : $this->hashNormalized($branch['official_branch_code']),
            'name_location_key' => $branch['location'] === null ? null : RetailBranchIdentity::fingerprint($branch['name'], $branch['location']),
        ];
    }

    private function hashNormalized(string $value): string
    {
        return hash('sha256', RetailBranchIdentity::normalize($value));
    }

    private function matches(array $identity): Builder
    {
        return DB::table('retail_stores')->where(function (Builder $query) use ($identity): void {
            foreach (['official_code_key', 'name_location_key'] as $key) {
                if ($identity[$key] !== null) {
                    $query->orWhere($key, $identity[$key]);
                }
            }
        });
    }

    private function sameBranch(object $branch, array $identity): bool
    {
        return $branch->name_key === $identity['name_key']
            && ($identity['name_location_key'] === null || $branch->name_location_key === $identity['name_location_key'])
            && ($identity['official_code_key'] === null || $branch->official_code_key === $identity['official_code_key']);
    }

    private function event(int $store, int $revision, int $actor, ?array $previous, array $next, ?string $reason): void
    {
        DB::table('retail_store_events')->insert([
            'retail_store_id' => $store, 'revision' => $revision, 'actor_id' => $actor,
            'event_type' => $previous === null ? 'created' : 'corrected', 'reason' => $reason, 'occurred_at' => now(),
            'previous_values' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($next, JSON_THROW_ON_ERROR),
        ]);
    }

    private function result(int $store, int $status = 200): JsonResponse
    {
        return response()->json(DB::table('retail_stores')->where('id', $store)->lockForUpdate()->first(self::PROFILE), $status);
    }

    private function conflict(array $candidates): JsonResponse
    {
        return response()->json(['message' => 'Review the existing stores before changing the branch identity.', 'candidates' => $candidates], 409);
    }
}
