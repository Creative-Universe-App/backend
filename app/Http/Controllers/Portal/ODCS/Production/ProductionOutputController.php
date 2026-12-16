<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ProductionOutputController
{
    public function __construct(private PortalSession $sessions) {}

    public function index(Request $request, int $production): JsonResponse
    {
        $current = $this->sessions->current($request);
        $task = $this->task($current, $production, false);
        $internal = $current['role'] === 'manager' || $this->assigned($current, $task);
        abort_unless($internal || $task->orderer_id === $current['user']->id, 404);
        $fields = ['id', 'version', 'reference', 'decision', 'accepted_at'];
        $rows = $this->outputs($production)->latest('version')
            ->when(! $internal, fn (Builder $query) => $query->where('decision', 'approved'))
            ->paginate(25, $internal ? [...$fields, 'working_reference', 'feedback', 'orderer_feedback'] : $fields);

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            $task = $this->task($current, $production);
            abort_unless($this->assigned($current, $task), 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reference' => ['required', 'url:https', 'max:2048'],
                'working_reference' => ['nullable', 'url:https', 'max:2048']]);
            $actor = $current['user']->id;
            $key = strtolower($input['key']);
            $working = $input['working_reference'] ?? null;
            $old = $this->outputs($production)->where('action_key', $key)->first();
            if ($old !== null) {
                abort_unless($old->author_id === $actor && $old->reference === $input['reference'] && $old->working_reference === $working, 409);

                return response()->json(['id' => $old->id, 'version' => $old->version]);
            }
            $last = $this->outputs($production)->latest('version')->first();
            abort_if($task->status === 'completed' || ($last !== null && $last->decision !== 'changes_requested' && $last->revision_requested_at === null), 409);
            $version = ($last?->version ?? 0) + 1;
            $id = DB::table('production_outputs')->insertGetId(['production_request_id' => $production, 'author_id' => $actor,
                'version' => $version, 'action_key' => $key, 'reference' => $input['reference'], 'working_reference' => $working, 'created_at' => now()]);

            return response()->json(['id' => $id, 'version' => $version], 201);
        });
    }

    public function review(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $task = $this->task($current, $production);
            abort_unless($current['role'] === 'manager', 403);
            $input = $request->validate(['decision' => ['required', 'in:approved,changes_requested'], 'feedback' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:4000']]);
            $row = $this->latest($production, $output);
            $feedback = $input['feedback'] ?? null;
            if ($row->decision !== null) {
                abort_unless($row->decision === $input['decision'] && $row->feedback === $feedback && $row->reviewed_by === $current['user']->id, 409);

                return;
            }
            abort_if($task->status === 'completed', 409);
            $this->outputs($production)->where('id', $output)->update(['decision' => $input['decision'], 'feedback' => $feedback, 'reviewed_by' => $current['user']->id, 'reviewed_at' => now()]);
        });

        return response()->noContent();
    }

    public function revise(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $this->orderer($current, $production);
            $row = $this->latest($production, $output);
            abort_unless($row->decision === 'approved' && $row->accepted_at === null, 409);
            $feedback = $request->validate(['feedback' => ['required', 'string', 'max:4000']])['feedback'];
            if ($row->revision_requested_at === null) {
                $this->outputs($production)->where('id', $output)->update(['revision_requested_at' => now(), 'orderer_feedback' => $feedback]);
            } else {
                abort_unless($row->orderer_feedback === $feedback, 409);
            }
        });

        return response()->noContent();
    }

    public function accept(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($production, $output): void {
            $this->orderer($current, $production);
            $row = $this->latest($production, $output);
            abort_unless($row->decision === 'approved' && $row->revision_requested_at === null, 409);
            if ($row->accepted_at === null) {
                $this->outputs($production)->where('id', $output)->update(['accepted_at' => now()]);
                DB::table('production_requests')->where('id', $production)->update(['status' => 'completed']);
            }
        });

        return response()->noContent();
    }

    public function publication(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $this->orderer($current, $production);
            abort_if($this->latest($production, $output)->accepted_at === null, 409);
            $reference = $request->validate(['reference' => ['required', 'url:https', 'max:2048']])['reference'];
            $table = DB::table('production_publication_records');
            $previous = (clone $table)->where('output_id', $output)->value('reference');
            abort_if($previous !== null && $previous !== $reference, 409);
            if ($previous === null) {
                $table->insert(['output_id' => $output, 'recorded_by' => $current['user']->id, 'reference' => $reference, 'recorded_at' => now()]);
            }
        });

        return response()->noContent();
    }

    private function orderer(array $current, int $production): void
    {
        abort_unless($this->task($current, $production)->orderer_id === $current['user']->id, 404);
    }

    private function task(array $current, int $production, bool $lock = true): object
    {
        abort_unless($current['state'] === 'completed', 403);
        $task = DB::table('production_requests')->where('id', $production)->whereNotNull('submitted_at')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($task === null, 404);

        return $task;
    }

    private function assigned(array $current, object $task): bool
    {
        $actor = $current['user']->id;
        if ($task->kind === 'video') {
            return $current['role'] === 'creative_video' && $task->approved_brief_version !== null && $task->approved_brief_version === $task->brief_version
                && DB::table('video_assignment_events')->where(['production_request_id' => $task->id, 'stage' => 'editor', 'brief_version' => $task->brief_version])->latest('id')->value('user_id') === $actor;
        }

        return $task->kind === 'photo' && $task->moodboard_assignee_id === $actor && in_array($current['role'], ['creative_video', 'creative_video_analyst', 'content_creator'], true)
            && DB::table('production_photo_moodboards')->where('production_request_id', $task->id)->latest('version')->value('decision') === 'approved';
    }

    private function outputs(int $production): Builder
    {
        return DB::table('production_outputs')->where('production_request_id', $production);
    }

    private function latest(int $production, int $id): object
    {
        $row = $this->outputs($production)->latest('version')->first();
        abort_unless($row !== null && $row->id === $id, 409);

        return $row;
    }
}
