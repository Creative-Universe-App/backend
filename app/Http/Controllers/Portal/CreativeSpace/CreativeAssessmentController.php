<?php

namespace App\Http\Controllers\Portal\CreativeSpace;

use App\Services\CreativeSpace\ProductionAssessmentEvidence;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreativeAssessmentController
{
    private const PARTS = ['collaborative', 'performance', 'hrd'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function save(Request $request, int $member, string $period): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $member, $period): JsonResponse {
            $hrd = $current['role'] === 'admin' || ($current['role'] === 'member' && $this->accounts->activeHrdGrant($current['user']->id)->exists());
            $lead = in_array($current['role'], ['manager', 'spv'], true);
            abort_unless($current['state'] === 'completed' && ($lead || $hrd), 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'reason' => ['nullable', 'string', 'max:1000'],
                'scores' => ['required', 'array:collaborative,performance,hrd', 'min:1'], 'scores.*' => ['nullable', 'integer'],
                'attendance' => ['sometimes', 'required', 'array:reference,present_days'], 'attendance.reference' => ['required_with:attendance', 'string', 'max:180'],
                'attendance.present_days' => ['required_with:attendance', 'integer', 'between:0,31']]);
            $ranges = $this->ranges($member, $period);
            foreach (array_keys($input['scores']) as $part) {
                abort_unless($part === 'hrd' ? $hrd : $lead && ($current['role'] === 'manager' || $this->designerOnly($ranges)), 403);
            }
            abort_if(isset($input['attendance']) && ! $hrd, 403);
            $query = $this->assessment($member, $period);
            $row = (clone $query)->lockForUpdate()->first();
            $rubric = $row === null ? $this->rubric($period) : $this->decode($row->rubric);
            abort_unless(($row?->revision ?? 0) === (int) $input['revision'], 409);
            if ($row !== null) {
                abort_if($row->correction === null && $this->reports($row->id)->exists(), 409);
            }
            $previous = $row === null ? [] : $this->decode($row->scores);
            $scores = $previous;
            foreach ($input['scores'] as $part => $score) {
                $value = $score === null ? null : (int) $score;
                if ($value !== null && ($value < ($rubric['minimum'][$part] ?? 0) || $value > $rubric['maximum'][$part])) {
                    throw ValidationException::withMessages(["scores.$part" => 'Outside configured rubric bounds.']);
                }
                if ($part !== 'hrd' && $current['role'] === 'manager' && $this->designerOnly($ranges) && isset($previous[$part]) && $previous[$part] !== $value) {
                    abort_if(empty($input['reason']) && $row?->correction === null, 422, 'Record a reason when correcting an existing score.');
                }
                $scores[$part] = $value;
            }
            $revision = (int) $input['revision'] + 1;
            $changes = ['scores' => $this->encode($scores), 'revision' => $revision];
            if (isset($input['attendance'])) {
                $changes['attendance'] = $this->encode(['source' => 'development_manual'] + $input['attendance']);
            }
            if ($row === null) {
                $id = DB::table('creative_assessments')->insertGetId(['user_id' => $member, 'period' => $period, 'rubric' => $this->encode($rubric)] + $changes);
            } else {
                $id = $row->id;
                $query->where('revision', $row->revision)->update($changes);
            }
            $this->event($id, $current['user']->id, $revision, ['before' => $previous, 'after' => $scores, 'reason' => $input['reason'] ?? null]);

            return response()->json(['revision' => $revision]);
        });
    }

    public function publish(Request $request, int $member, string $period, ProductionAssessmentEvidence $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $member, $period, $production): JsonResponse {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'design_task_id' => ['nullable', 'integer', 'min:1'],
                'evidence_reason' => ['required_with:design_task_id', 'nullable', 'string', 'max:500'],
                'production_task_ids' => ['sometimes', 'required', 'array', 'list', 'max:20'],
                'production_task_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                'production_evidence_reason' => ['required_with:production_task_ids', 'nullable', 'string', 'max:500']]);
            $productionIds = array_map('intval', $input['production_task_ids'] ?? []);
            sort($productionIds, SORT_NUMERIC);
            $reason = $input['production_evidence_reason'] ?? null;
            $query = $this->assessment($member, $period);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 409);
            $reports = $this->reports($row->id);
            $existing = (clone $reports)->where('source_revision', $input['revision'])->first();
            if ($existing !== null) {
                $snapshot = $this->decode($existing->snapshot);
                abort_unless(($snapshot['evidence']['design']['task_id'] ?? null) === (isset($input['design_task_id']) ? (int) $input['design_task_id'] : null)
                    && ($snapshot['evidence']['design']['reason'] ?? null) === ($input['evidence_reason'] ?? null), 409);
                abort_unless(array_column($snapshot['evidence']['production'] ?? [], 'task_id') === $productionIds
                    && ($snapshot['evidence']['production'][0]['reason'] ?? null) === $reason, 409);

                return response()->json(['version' => $existing->version, 'total' => $snapshot['total']]);
            }
            abort_unless($row->revision === (int) $input['revision'], 409);
            abort_if($row->correction === null && (clone $reports)->exists(), 409);
            $scores = $this->decode($row->scores);
            foreach (self::PARTS as $part) {
                abort_unless(is_int($scores[$part] ?? null), 409, 'Required assessment fields are incomplete.');
            }
            abort_if($row->attendance === null, 409, 'Attendance evidence is incomplete.');
            $ranges = $this->ranges($member, $period);
            $evidence = null;
            if (isset($input['design_task_id'])) {
                $task = DB::table('design_requests')->where('designer_id', $member)->whereNotNull('first_delivered_at')->find($input['design_task_id']);
                abort_unless($task !== null && array_any($ranges, static fn (array $range): bool => $range['role'] === 'creative_designer'
                    && $task->first_delivered_at >= $range['start'] && $task->first_delivered_at < $range['end_exclusive']), 422);
                $evidence = ['task_id' => $task->id, 'sla_due_at' => $task->sla_due_at, 'first_delivered_at' => $task->first_delivered_at, 'reason' => $input['evidence_reason']];
            }
            $version = (int) $reports->max('version') + 1;
            $snapshot = ['version' => $version, 'period' => $period, 'rubric' => $this->decode($row->rubric), 'scores' => $scores, 'total' => array_sum($scores),
                'ranges' => $ranges, 'attendance' => $this->decode($row->attendance), 'evidence' => [
                    'design' => $evidence, 'production' => $production->snapshot($productionIds, $member, $ranges, $reason),
                ]];
            DB::table('creative_assessment_reports')->insert(['assessment_id' => $row->id, 'publisher_id' => $current['user']->id, 'version' => $version,
                'source_revision' => $row->revision, 'snapshot' => $this->encode($snapshot), 'published_at' => now()]);
            $query->update(['correction' => null]);

            return response()->json(['version' => $version, 'total' => $snapshot['total']]);
        });
    }

    public function correct(Request $request, int $member, string $period): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $member, $period): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['manager', 'admin'], true), 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);
            $query = $this->assessment($member, $period);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row !== null && $row->correction === null && $row->revision === (int) $input['revision']
                && $this->reports($row->id)->where('source_revision', $row->revision)->exists(), 409);
            $revision = $row->revision + 1;
            $query->update(['revision' => $revision, 'correction' => $this->encode(['actor' => $current['user']->id, 'reason' => $input['reason']])]);
            $this->event($row->id, $current['user']->id, $revision, ['correction' => $input['reason']]);

            return response()->json(['revision' => $revision]);
        });
    }

    private function rubric(string $period): array
    {
        $config = config("app.development_creative_assessment_rubrics.$period");
        abort_unless(is_array($config) && is_string($config['version'] ?? null) && $config['version'] !== '', 503, 'No development rubric is configured for this month.');
        $min = $max = [];
        foreach (self::PARTS as $part) {
            $min[$part] = $config['minimum'][$part] ?? 0;
            $max[$part] = $config['maximum'][$part] ?? null;
            abort_unless(is_int($min[$part]) && is_int($max[$part]) && $min[$part] <= $max[$part] && abs($min[$part]) <= 10000 && abs($max[$part]) <= 10000, 503);
        }

        return ['version' => $config['version'], 'minimum' => $min, 'maximum' => $max, 'source' => 'development_config'];
    }

    private function ranges(int $member, string $period): array
    {
        $start = CarbonImmutable::parse("$period-01", 'Asia/Jakarta');
        $end = $start->addMonth()->utc()->toDateTimeString();
        $from = $start->utc()->toDateTimeString();
        $ranges = DB::table('creative_memberships')->where('user_id', $member)->where('started_at', '<', $end)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->whereIn('role', [...PortalSession::CREATIVE_AGENTS, 'spv'])->orderBy('started_at')->orderBy('id')->get()->map(static fn (object $item): array => [
                'role' => $item->role, 'start' => max($from, $item->started_at), 'end_exclusive' => min($end, $item->ended_at ?? $end),
            ])->filter(static fn (array $range): bool => $range['start'] < $range['end_exclusive'])->values()->all();
        abort_if($ranges === [], 422, 'No eligible membership for the assessment period.');

        return $ranges;
    }

    private function designerOnly(array $ranges): bool
    {
        return array_values(array_unique(array_column($ranges, 'role'))) === ['creative_designer'];
    }

    private function assessment(int $member, string $period): Builder
    {
        return DB::table('creative_assessments')->where(['user_id' => $member, 'period' => $period]);
    }

    private function reports(int $assessment): Builder
    {
        return DB::table('creative_assessment_reports')->where('assessment_id', $assessment);
    }

    private function event(int $assessment, int $actor, int $revision, array $changes): void
    {
        DB::table('creative_assessment_events')->insert(['assessment_id' => $assessment, 'actor_id' => $actor, 'revision' => $revision,
            'changes' => $this->encode($changes), 'created_at' => now()]);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
