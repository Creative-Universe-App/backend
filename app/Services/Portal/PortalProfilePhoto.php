<?php

namespace App\Services\Portal;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class PortalProfilePhoto
{
    public function responseFor(int $userId): Response
    {
        $photo = DB::table('portal_profile_photos')->where('user_id', $userId)->first();
        abort_if($photo === null, 404);
        $bytes = base64_decode($photo->encoded_contents, true);
        abort_unless($bytes !== false && hash_equals($photo->content_hash, hash('sha256', $bytes)), 500);

        return response($bytes, 200, [
            'Content-Type' => $photo->mime_type, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
