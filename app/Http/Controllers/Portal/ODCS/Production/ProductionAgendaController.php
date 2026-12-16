<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ProductionAgendaController
{
    private const CREW = ['creative_video', 'creative_video_analyst', 'content_creator'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->manager($current);
            $input = $request->validate($this->slotRules() + ['tasks' => ['required', 'array', 'list', 'min:1', 'max:20'],
                'tasks.*' => ['required', 'integer', 'min:1', 'distinct'], 'pic' => ['required', 'integer', 'min:1']]);
            $ids = array_map('intval', $input['tasks']);
            $pic = (int) $input['pic'];
            $this->lockCalendar($actor);
            abort_unless($this->accounts->activeAccounts()->where('users.id', $pic)->whereIn('user_roles.role', self::CREW)->exists(), 422);
            $tasks = DB::table('production_requests')->whereIn('id', $ids)->whereNotNull('submitted_at')->orderBy('id')->lockForUpdate()->get();
            abort_unless($tasks->count() === count($ids), 404);
            foreach ($tasks as $task) {
                $ready = $task->kind === 'photo' ? $task->status === 'photo_pending' && $task->moodboard_assignee_id === $pic
                    && DB::table('production_photo_moodboards')->where('production_request_id', $task->id)->latest('version')->value('decision') === 'approved'
                    : $task->kind === 'video' && $task->status === 'preproduction' && $task->approved_brief_version === $task->brief_version
                    && DB::table('video_assignment_events')->where(['production_request_id' => $task->id, 'stage' => 'shooting', 'brief_version' => $task->brief_version])->latest('id')->value('user_id') === $pic;
                abort_unless($ready, 409, 'A linked task is not ready for this PIC.');
            }
            abort_if(DB::table('production_agenda_tasks as links')->join('production_agendas as agendas', 'agendas.id', '=', 'links.agenda_id')
                ->whereIn('links.task_id', $ids)->where('agendas.status', 'scheduled')->exists(), 409);
            $slot = $this->slot($input);
            $this->checkConflict($slot, $pic);
            $id = DB::table('production_agendas')->insertGetId($slot + ['pic' => $pic, 'created_by' => $actor]);
            DB::table('production_agenda_tasks')->insert(array_map(fn (int $task): array => ['agenda_id' => $id, 'task_id' => $task], $ids));

            return response()->json(['id' => $id, 'revision' => 1], 201);
        });
    }

    public function show(Request $request, int $agenda): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $session = $this->agenda($agenda);
        $actor = $current['user']->id;
        $staff = $current['role'] === 'manager' || ($session->pic === $actor && in_array($current['role'], self::CREW, true));
        $links = DB::table('production_agenda_tasks as links')->join('production_requests as tasks', 'tasks.id', '=', 'links.task_id')
            ->where('links.agenda_id', $agenda)->when(! $staff, fn (Builder $query) => $query->where('tasks.orderer_id', $actor))
            ->orderBy('links.task_id')->pluck('links.task_id');
        abort_if(! $staff && $links->isEmpty(), 404);
        $data = (array) $session + ['tasks' => $links];
        if ($staff) {
            $data['history'] = DB::table('production_agenda_events')->where('agenda_id', $agenda)->orderBy('revision')
                ->get(['revision', 'action', 'reason', 'created_at']);
        } else {
            unset($data['talent'], $data['created_by']);
        }

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $agenda): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $agenda): JsonResponse {
            $actor = $this->manager($current);
            $input = $request->validate($this->slotRules() + $this->changeRules());
            $this->lockCalendar($actor);
            $old = $this->scheduled($agenda, (int) $input['revision']);
            $slot = $this->slot($input);
            $this->checkConflict($slot, $old->pic, $agenda);
            $revision = $this->recordChange($old, $actor, 'rescheduled', $input['reason'], $slot);

            return response()->json(['revision' => $revision]);
        });
    }

    public function cancel(Request $request, int $agenda): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $agenda): void {
            $actor = $this->manager($current);
            $input = $request->validate($this->changeRules());
            $this->lockCalendar($actor);
            $this->recordChange($this->scheduled($agenda, (int) $input['revision']), $actor, 'cancelled', $input['reason'], ['status' => 'cancelled']);
        });

        return response()->noContent();
    }

    private function lockCalendar(int $actor): void
    {
        // Development writes are serialized by SQLite before checking overlaps.
        DB::table('users')->where('id', $actor)->update(['id' => $actor]);
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);

        return $current['user']->id;
    }

    private function slotRules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d'], 'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'], 'location' => ['required', 'string', 'max:120'], 'talent' => ['nullable', 'string', 'max:120']];
    }

    private function changeRules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']];
    }

    private function slot(array $input): array
    {
        return array_intersect_key($input, $this->slotRules()) + ['talent' => null];
    }

    private function checkConflict(array $slot, int $pic, ?int $ignore = null): void
    {
        $conflict = DB::table('production_agendas')->where('status', 'scheduled')->where('date', $slot['date'])
            ->where('starts_at', '<', $slot['ends_at'])->where('ends_at', '>', $slot['starts_at'])
            ->when($ignore !== null, fn (Builder $query) => $query->where('id', '!=', $ignore))
            ->where(fn (Builder $query) => $query->where('pic', $pic)->orWhereRaw('LOWER(location) = LOWER(?)', [$slot['location']])
                ->when($slot['talent'] !== null, fn (Builder $query) => $query->orWhereRaw('LOWER(talent) = LOWER(?)', [$slot['talent']])))->exists();
        abort_if($conflict, 409, 'A scheduled session already uses this PIC, location, or talent.');
    }

    private function agenda(int $id, bool $lock = false): object
    {
        $session = DB::table('production_agendas')->where('id', $id)->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($session === null, 404);

        return $session;
    }

    private function scheduled(int $id, int $revision): object
    {
        $session = $this->agenda($id, lock: true);
        abort_unless($session->status === 'scheduled' && $session->revision === $revision, 409);

        return $session;
    }

    private function recordChange(object $old, int $actor, string $action, string $reason, array $changes): int
    {
        $revision = $old->revision + 1;
        DB::table('production_agenda_events')->insert(['agenda_id' => $old->id, 'actor_id' => $actor,
            'revision' => $revision, 'action' => $action, 'reason' => $reason, 'previous' => json_encode($old, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        DB::table('production_agendas')->where('id', $old->id)->update($changes + ['revision' => $revision]);

        return $revision;
    }
}
