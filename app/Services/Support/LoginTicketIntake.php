<?php

namespace App\Services\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LoginTicketIntake
{
    public function store(Request $request, string $table): JsonResponse
    {
        // Do not flash unverified contact details back into a browser session.
        abort_unless($request->expectsJson(), 406);
        $rules = [
            'key' => ['required', 'uuid'],
            'summary' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'whatsapp' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
        ];
        if (array_diff_key($request->all(), $rules) !== []) {
            throw ValidationException::withMessages(['report' => 'Unsupported report fields.']);
        }
        $input = $request->validate($rules);
        $input['key'] = strtolower($input['key']);

        return DB::transaction(function () use ($input, $table): JsonResponse {
            $created = DB::table($table)->insertOrIgnore($input + [
                'reference' => (string) Str::uuid(), 'created_at' => now(),
            ]);
            $ticket = DB::table($table)->where('key', $input['key'])->first();
            abort_if($ticket === null, 409);
            foreach ($input as $field => $value) {
                abort_unless($value === $ticket->$field, 409);
            }

            return response()->json([
                'reference' => $ticket->reference,
                'message' => 'Laporan diterima. Petugas akan menghubungi melalui kontak yang kamu isi.',
            ], $created ? 201 : 200)->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
