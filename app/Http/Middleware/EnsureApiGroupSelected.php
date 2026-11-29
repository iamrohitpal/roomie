<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiGroupSelected
{
    /**
     * Resolve and validate the active group from the X-Group-Id header (or fallback if user has 1 group).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $groupId = $request->header('X-Group-Id') ?? $request->query('group_id');

        if (! $groupId) {
            $userGroups = $user->groups()->get();

            if ($userGroups->count() === 1) {
                $group = $userGroups->first();
                $request->attributes->set('active_group', $group);
                $request->attributes->set('active_group_id', $group->id);

                return $next($request);
            }

            return response()->json([
                'message' => $userGroups->isEmpty()
                    ? 'Please create or join a group to get started.'
                    : 'Please select an active group.',
                'code' => 'GROUP_REQUIRED',
            ], 422);
        }

        $group = $user->groups()->where('groups.id', $groupId)->first();

        if (! $group) {
            return response()->json([
                'message' => 'You do not have access to this group.',
                'code' => 'GROUP_FORBIDDEN',
            ], 403);
        }

        $request->attributes->set('active_group', $group);
        $request->attributes->set('active_group_id', $group->id);

        return $next($request);
    }
}
