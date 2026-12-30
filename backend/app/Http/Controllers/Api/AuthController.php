<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SessionCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Hash of a discarded random password, compared when the account does
     * not exist. The cost must match the default of hashing.bcrypt.rounds.
     */
    private const UNKNOWN_USER_HASH = '$2y$12$YTjcQrXBnqkkMgCwmTLb2utODNKtuSN5aak442qmR4e2RoHIS/pBC';

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        // Always compare a hash, so both cases do the same work
        $passwordMatches = Hash::check($request->password, $user->password ?? self::UNKNOWN_USER_HASH);

        if (! $user || ! $passwordMatches) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        return SessionCookie::signIn($request, $user->issueAuthToken(), [
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ])->withCookie(SessionCookie::forget($request));
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json($this->userPayload($request->user()));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $changesEmail = $request->input('email') !== $user->email;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => [Rule::requiredIf($changesEmail), 'nullable', 'string'],
        ]);

        // The email is the identity used to sign in and to accept
        // invitations, so a session alone is not enough to change it.
        if ($changesEmail && ! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ]);

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if (! Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        // The hashed cast takes care of hashing the plaintext.
        $user->update(['password' => $request->password]);

        $this->deleteOtherTokens($request);

        return response()->json([
            'message' => 'Password updated. Other sessions have been signed out.',
        ]);
    }

    public function logoutOthers(Request $request): JsonResponse
    {
        $this->deleteOtherTokens($request);

        return response()->json([
            'message' => 'Other sessions have been signed out.',
        ]);
    }

    /**
     * Revoke every token except the one authenticating this request. The
     * guard matters: under cookie auth currentAccessToken() is a
     * TransientToken with no id, in which case all rows go.
     */
    private function deleteOtherTokens(Request $request): void
    {
        $current = $request->user()->currentAccessToken();

        $query = $request->user()->tokens();

        if ($current instanceof PersonalAccessToken) {
            $query->whereKeyNot($current->id);
        }

        $query->delete();
    }

    /**
     * The user plus their organization memberships; the SPA reads
     * organizations/current_organization straight off the user object.
     */
    private function userPayload(User $user): array
    {
        $organizations = $user->organizations()->get();
        $current = $organizations->firstWhere('id', $user->current_organization_id);

        $shape = fn ($organization) => [
            'id' => $organization->id,
            'name' => $organization->name,
            'role' => $organization->pivot->role,
        ];

        return [
            ...$user->toArray(),
            'organizations' => $organizations->map($shape)->values(),
            'current_organization' => $current ? $shape($current) : null,
        ];
    }
}
