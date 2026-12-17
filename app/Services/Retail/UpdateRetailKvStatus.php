<?php

namespace App\Services\Retail;

use Illuminate\Support\Facades\DB;

final class UpdateRetailKvStatus
{
    public function __construct(private RetailKvEvents $events) {}

    public function update(int $task, object $row, int $actor, array $data): string
    {
        $key = strtolower($data['key']);
        $existing = DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'status'])->where('details->key', $key)->lockForUpdate()->first();
        $payload = ['status' => $data['status'], 'file_id' => isset($data['file_id']) ? (int) $data['file_id'] : null,
            'occurred_at' => $data['occurred_at'] ?? null, 'note' => $data['note'] ?? null];
        if ($existing !== null) {
            $saved = json_decode($existing->details, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($existing->actor_id === $actor && $saved['payload'] === $payload, 409);

            return $row->status;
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
        $this->events->record($task, $actor, 'status', ['key' => $key, 'from' => $row->status, 'payload' => $payload]);

        return $payload['status'];
    }
}
