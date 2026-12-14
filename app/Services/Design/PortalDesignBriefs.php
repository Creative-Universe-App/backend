<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PortalDesignBriefs
{
    public function __construct(private PortalDesignPlanning $planning, private PortalNotificationStore $notifications) {}

    public function newRequest(object $draft, int $author): int
    {
        if ($draft->title === null || $draft->brief === null || $draft->mode === null
            || ($draft->mode === 'manual') !== ($draft->requested_date !== null)) {
            throw ValidationException::withMessages(['draft' => 'Complete the title, brief and deadline selection.']);
        }
        $plan = $this->plan($draft, $draft->user_id);
        $id = DB::table('design_requests')->insertGetId([
            'draft_id' => $draft->id, 'designer_id' => $draft->designer_id, 'category_code' => $draft->category_code,
            'status' => 'pending', 'requested_date' => $draft->requested_date, 'target_date' => $this->target($plan, $draft->requested_date),
            'submitted_at' => now(),
        ]);
        $this->store($id, 1, $author, $draft->title, $draft->brief, $draft->reference_links);
        $this->record($id, 1, $author, 'submitted');
        $this->notifications->designEvent($id, 1, PortalNotificationStore::DESIGN_BRIEF_READY, $draft->designer_id);

        return $id;
    }

    public function plan(object $draft, int $owner): array
    {
        if ($draft->category_code === null || $draft->designer_id === null || $draft->designer_id === $owner) {
            throw ValidationException::withMessages(['designer_id' => 'Select a category and another Designer.']);
        }

        return $this->planning->estimate($draft->designer_id, $draft->category_code);
    }

    public function target(array $plan, ?string $requested): string
    {
        $earliest = $plan['earliest_date'];
        if ($earliest === null || ($requested !== null && $requested < $earliest)) {
            throw new HttpResponseException(response()->json([
                'message' => 'The requested deadline cannot be met.',
                'errors' => ['requested_date' => ['Choose a feasible deadline.']],
                'earliest_date' => $earliest,
            ], 422));
        }

        return $requested ?? $earliest;
    }

    public function store(int $design, int $version, int $author, string $title, string $brief, ?string $links): void
    {
        DB::table('design_request_briefs')->insert([
            'design_request_id' => $design, 'version' => $version, 'author_id' => $author,
            'title' => $title, 'brief' => $brief, 'reference_links' => $links, 'created_at' => now(),
        ]);
    }

    public function record(int $design, int $version, int $actor, string $kind, ?string $reason = null): void
    {
        DB::table('design_request_events')->insert([
            'design_request_id' => $design, 'brief_version' => $version, 'actor_id' => $actor,
            'kind' => $kind, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
