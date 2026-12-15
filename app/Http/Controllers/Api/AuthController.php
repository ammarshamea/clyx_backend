<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'Account is inactive.'], 403);
        }

        // Optional 2FA: only accounts that turned it on are asked for a code
        if ($user->hasTwoFactorEnabled()) {
            $code = $request->input('code');
            if ($code === null || $code === '') {
                return response()->json([
                    'message' => 'Two-factor code required.',
                    'two_factor_required' => true,
                ], 422);
            }
            if (! Totp::verify($user->two_factor_secret, (string) $code)) {
                throw ValidationException::withMessages([
                    'code' => ['The two-factor code is incorrect.'],
                ]);
            }
        }

        $token = $user->createToken('dashboard-token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json($this->userPayload($user));
    }

    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'avatar' => 'required|image|max:2048',
        ]);

        $user = $request->user();

        if ($user->avatar) {
            $old = str_replace(Storage::url(''), '', $user->avatar);
            if (Storage::disk('public')->exists($old)) {
                Storage::disk('public')->delete($old);
            }
        }

        $path = $request->file('avatar')->store('avatars', 'public');
        $user->update(['avatar' => Storage::url($path)]);

        return response()->json($this->userPayload($user->fresh()));
    }

    /** Super admin: start 2FA setup. Nothing changes at login until the code is confirmed. */
    public function twoFactorSetup(Request $request)
    {
        $user = $request->user();
        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'Two-factor authentication is already on.'], 409);
        }
        $secret = Totp::newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null])->save();

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => Totp::uri($secret, $user->email),
        ]);
    }

    public function twoFactorConfirm(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $user = $request->user();
        if (empty($user->two_factor_secret) || ! Totp::verify($user->two_factor_secret, $request->code)) {
            throw ValidationException::withMessages(['code' => ['The two-factor code is incorrect.']]);
        }
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        return response()->json($this->userPayload($user->fresh()));
    }

    public function twoFactorDisable(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $user = $request->user();
        if (! $user->hasTwoFactorEnabled() || ! Totp::verify($user->two_factor_secret, $request->code)) {
            throw ValidationException::withMessages(['code' => ['The two-factor code is incorrect.']]);
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        return response()->json($this->userPayload($user->fresh()));
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'avatar' => $user->avatar,
            'is_active' => $user->is_active,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
