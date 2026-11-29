<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Roommate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoommateController extends Controller
{
    public function index(Request $request)
    {
        $group = $request->attributes->get('active_group');
        $groupId = $group->id;

        $roommates = Roommate::where('group_id', $groupId)->get()->map(function ($roommate) {
            return array_merge($roommate->toArray(), [
                'balance' => round((float) $roommate->balance, 2),
            ]);
        });

        $groupUserIds = $group->users()->pluck('users.id');
        $existingRoommateUserIds = $roommates->pluck('user_id')->filter()->toArray();
        $otherUsersInGroup = User::whereIn('id', $groupUserIds)
            ->whereNotIn('id', $existingRoommateUserIds)
            ->get();

        return response()->json([
            'roommates' => $roommates,
            'other_users_in_group' => $otherUsersInGroup,
        ]);
    }

    public function store(Request $request)
    {
        $groupId = $request->attributes->get('active_group_id');

        $request->validate([
            'name' => 'required|string|max:50|min:2',
            'phone' => [
                'required',
                'numeric',
                'digits:10',
                Rule::unique('roommates')->where(fn ($query) => $query->where('group_id', $groupId)),
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('roommates')->where(fn ($query) => $query->where('group_id', $groupId)),
            ],
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        $data = $request->only(['name', 'phone', 'email']);
        $data['group_id'] = $groupId;

        if ($request->hasFile('avatar')) {
            $path = $request->file('avatar')->store('avatars', 'public');
            $data['avatar'] = asset('storage/'.$path);
        }

        // Link to existing User if phone already exists
        $existingUser = User::where('phone', $request->phone)->first();
        if ($existingUser) {
            $data['user_id'] = $existingUser->id;
        }

        $roommate = Roommate::create($data);

        return response()->json([
            'message' => 'Roommate added successfully!',
            'roommate' => array_merge($roommate->toArray(), ['balance' => 0.0]),
        ], 201);
    }

    public function addFromUser(Request $request, User $user)
    {
        $group = $request->attributes->get('active_group');

        if (! $group->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['message' => 'User is not a member of this group.'], 403);
        }

        $roommate = Roommate::firstOrCreate(
            ['user_id' => $user->id, 'group_id' => $group->id],
            [
                'name' => $user->name ?: $user->phone,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'phone' => $user->phone,
            ]
        );

        return response()->json([
            'message' => ($user->name ?: $user->phone).' added to roommate list!',
            'roommate' => array_merge($roommate->toArray(), ['balance' => round((float) $roommate->balance, 2)]),
        ], 201);
    }

    public function destroy(Request $request, Roommate $roommate)
    {
        $groupId = $request->attributes->get('active_group_id');

        if ((int) $roommate->group_id !== (int) $groupId) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $roommate->delete();

        return response()->json(['message' => 'Roommate removed from the group splitting list.']);
    }
}
