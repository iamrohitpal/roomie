<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Roommate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function sendOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|numeric|digits:10',
        ]);

        $otp = (string) random_int(100000, 999999);
        $expiresAt = Carbon::now()->addMinutes(10);

        $user = User::firstOrCreate(['phone' => $request->phone]);
        $user->update([
            'otp' => $otp,
            'otp_expires_at' => $expiresAt,
        ]);

        $response = [
            'message' => 'OTP sent to your phone.',
            'phone' => $request->phone,
            'expires_in_minutes' => 10,
        ];

        if (config('app.debug')) {
            $response['debug_otp'] = $otp;
        }

        return response()->json($response);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|numeric|digits:10',
            'otp' => 'required|numeric|digits:6',
        ]);

        $user = User::where('phone', $request->phone)->first();

        if (! $user || $user->otp !== (string) $request->otp || ! $user->otp_expires_at || Carbon::now()->gt($user->otp_expires_at)) {
            return response()->json([
                'message' => 'Invalid or expired OTP.',
                'errors' => ['otp' => ['Invalid or expired OTP.']],
            ], 422);
        }

        $user->update(['otp' => null, 'otp_expires_at' => null]);

        $this->syncGroupMemberships($user);
        $user->refresh();

        $token = $user->createToken('roomie-mobile')->plainTextToken;
        $groups = $user->groups()->withCount('roommates')->get()->map(function ($group) use ($user) {
            return array_merge($group->toArray(), [
                'is_owner' => $group->created_by === $user->id,
            ]);
        });

        return response()->json([
            'token' => $token,
            'user' => $user,
            'needs_profile_setup' => empty($user->name),
            'groups' => $groups,
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $groups = $user->groups()->withCount('roommates')->get()->map(function ($group) use ($user) {
            return array_merge($group->toArray(), [
                'is_owner' => $group->created_by === $user->id,
            ]);
        });

        return response()->json([
            'user' => $user,
            'needs_profile_setup' => empty($user->name),
            'groups' => $groups,
        ]);
    }

    public function updateProfile(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:50|min:2',
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        $user = $request->user();
        $data = ['name' => $request->name];

        if ($request->hasFile('avatar')) {
            $path = $request->file('avatar')->store('avatars', 'public');
            $data['avatar'] = asset('storage/'.$path);
        }

        $user->update($data);
        $this->syncGroupMemberships($user);
        $user->refresh();

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => $user,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    private function syncGroupMemberships(User $user): void
    {
        $roommates = Roommate::where('phone', $user->phone)
            ->orWhere('user_id', $user->id)
            ->get();

        foreach ($roommates as $roommate) {
            if (empty($user->name) && ! empty($roommate->name)) {
                $user->update([
                    'name' => $roommate->name,
                    'avatar' => $user->avatar ?? $roommate->avatar,
                ]);
            }

            $roommate->update([
                'user_id' => $user->id,
                'name' => $user->name ?? $roommate->name,
                'avatar' => $user->avatar ?? $roommate->avatar,
                'email' => $user->email ?? $roommate->email,
            ]);

            if ($roommate->group_id && ! $user->groups()->where('group_id', $roommate->group_id)->exists()) {
                $user->groups()->attach($roommate->group_id, ['role' => 'member']);
            }
        }
    }
}
