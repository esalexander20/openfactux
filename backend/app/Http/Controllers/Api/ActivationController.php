<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/** Invite-only onboarding: a one-time link (from openfactux:invite) sets the password. */
class ActivationController extends Controller
{
    public static function issueToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function activar(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|size:64|regex:/^[a-f0-9]+$/',
            'password' => ['required', 'string', 'max:255', Password::min(12)->letters()->numbers()],
        ]);

        // Look up by the hash: the raw token is never stored.
        $user = User::where('setup_token_hash', hash('sha256', $data['token']))->first();
        if (! $user || ! $user->setup_token_expires_at || now()->greaterThan($user->setup_token_expires_at)) {
            return response()->json(['message' => 'El enlace de activación no es válido o expiró.'], 422);
        }

        $user->forceFill(['password' => $data['password'], 'setup_token_hash' => null, 'setup_token_expires_at' => null])->save();
        $token = $user->createToken('frontend', ['*'], now()->addMinutes(config('sanctum.expiration')))->plainTextToken;

        return response()->json(['token' => $token]);
    }
}
