<?php

namespace App\Http\Controllers\Portal\Account;

use App\Http\Responses\ProfilePhotoResponse;
use App\Services\Development\AdminIdentity;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalProfileChanges;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountController
{
    public function __construct(private PortalSession $sessions, private DeviceSessionRegistry $devices, private ProfilePhotoResponse $photos, private PortalProfileChanges $profileChanges) {}

    public function profile(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return response()->json($this->profileChanges->profileFields($current));
    }

    public function photo(Request $request): Response
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return $this->photos->forUser($current->user->id);
    }

    public function replacePhoto(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->replacePhoto($actor, fn () => $request->validate(['photo' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp']])['photo']));

        return response()->noContent();
    }

    public function removePhoto(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->removePhoto($actor));

        return response()->noContent();
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $profile = $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->updateProfile($actor, fn (array $rules) => $this->validateProfile($request, $rules)));

        return response()->json($profile);
    }

    public function changePassword(Request $request, AdminIdentity $identities): Response
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        if (array_diff_key($request->all(), ['current_password' => true, 'new_password' => true]) !== []) {
            throw ValidationException::withMessages(['password' => 'Send only password fields.']);
        }
        $input = $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string']]);
        foreach ($input as $value) {
            if (strlen($value) > 72 || str_contains($value, "\0")) {
                throw ValidationException::withMessages(['password' => 'Invalid password.']);
            }
        }
        if (strlen($input['new_password']) < 12) {
            throw ValidationException::withMessages(['new_password' => 'Password must have 12-72 bytes.']);
        }
        $identities->changePassword($current->user->id, $current->device, $input['current_password'], $input['new_password']);
        $this->sessions->forget($request);

        return response()->noContent();
    }

    public function resetAdminPassword(Request $request, int $account, AdminIdentity $identities): Response
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        $input = $request->validate([
            'new_password' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        if (strlen($input['new_password']) < 12 || strlen($input['new_password']) > 72 || str_contains($input['new_password'], "\0")) {
            throw ValidationException::withMessages(['new_password' => 'Password must have 12-72 bytes.']);
        }
        $identities->resetOtherAdmin($current->user->id, $account, $input['new_password'], $input['reason']);

        return response()->noContent();
    }

    public function localAdmins(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]);
        $admins = DB::table('users')->join('auth_identities', 'auth_identities.user_id', '=', 'users.id')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->where('user_roles.role', PortalRole::Admin->value)->where('auth_identities.provider', 'local')
            ->where('auth_identities.provider_subject', 'like', 'dev-admin:%')
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('users.name', '%'.$input['q'].'%')->orWhereLike('auth_identities.username', '%'.$input['q'].'%')))
            ->orderBy('users.id')->paginate(25, ['users.id', 'users.name', 'auth_identities.username', 'user_roles.access_enabled']);

        return response()->json($admins)->header('Cache-Control', 'private, no-store');
    }

    public function preferences(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        $preferences = DB::table('user_preferences')->where('user_id', $current->user->id)->first(['theme', 'language_code']);

        return response()->json($preferences ?? ['theme' => 'auto', 'language_code' => 'id']);
    }

    public function departments(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        abort_unless($current->role === PortalRole::Member && $current->provider === 'doran', 403);

        return response()->json(['departments' => DB::table('departments')->where('is_active', true)
            ->where('code', '!=', 'creative')->orderBy('name')->get(['code', 'name'])]);
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $preferences = $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->savePreferences($actor, fn () => $request->validate([
            'theme' => ['required', Rule::in(['auto', 'light', 'dark'])],
            'language_code' => ['sometimes', 'required', Rule::in(['id'])],
        ])));

        return response()->json($preferences);
    }

    public function devices(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return response()->json(['current_device_id' => $current->device, 'devices' => $this->devices->devices($current->user->id)]);
    }

    public function revokeDevice(Request $request, int $device): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($device): void {
            PortalAccountAccess::requireCompleted($current);
            abort_if($current->device === $device, 409);
            $user = $current->user->id;
            abort_unless($this->devices->revoke($user, $device) === 1, 404);
            $this->devices->audit('portal_device_revoked', $user, $current->provider);
        });

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request): void {
            PortalAccountAccess::requireCompleted($current);
            $request->validate(['confirm' => ['required', 'accepted']]);
            $user = $current->user->id;
            $this->devices->revokeAllCredentials($user);
            $this->devices->audit('portal_logout_all', $user, $current->provider);
        });
        $this->sessions->forget($request);

        return response()->noContent();
    }

    public function history(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));
        $events = DB::table('auth_audit_events')->where('user_id', $current->user->id)
            ->when($request->query('type') === 'sign-in', fn ($query) => $query->where('reason_code', 'signed_in'))
            ->orderByDesc('id')->paginate(25, ['id', 'reason_code', 'provider', 'created_at']);

        return response()->json($events);
    }

    private function validateProfile(Request $request, array $rules): array
    {
        if (array_diff_key($request->all(), $rules) !== []) {
            throw ValidationException::withMessages(['profile' => 'Send only the fields editable by this account.']);
        }

        return $request->validate($rules);
    }
}
