<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseSplit;
use App\Models\Roommate;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $group = $request->attributes->get('active_group');
        $groupId = $group->id;
        $user = $request->user();

        $roommates = Roommate::where('group_id', $groupId)->get()->map(function ($roommate) {
            return array_merge($roommate->toArray(), [
                'balance' => round((float) $roommate->balance, 2),
            ]);
        });

        $query = Expense::where('group_id', $groupId)->with(['payer', 'splits.roommate']);

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhereHas('payer', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $recentExpenses = $query->latest()->simplePaginate(20);
        $expenseItems = collect($recentExpenses->items())->map(function ($expense) use ($user, $group) {
            return array_merge($expense->toArray(), [
                'can_edit' => $expense->payer?->user_id === $user->id && $expense->created_at->diffInMinutes(now()) <= 10,
                'can_delete' => $group->created_by === $user->id,
            ]);
        });

        $totalSpending = (float) Expense::where('group_id', $groupId)->sum('amount');

        $currentUserRoommate = Roommate::where('group_id', $groupId)
            ->where('user_id', $user->id)
            ->first();

        $myBalance = $currentUserRoommate ? round((float) $currentUserRoommate->balance, 2) : 0.0;

        return response()->json([
            'group' => array_merge($group->toArray(), [
                'is_owner' => $group->created_by === $user->id,
            ]),
            'total_spending' => round($totalSpending, 2),
            'my_balance' => $myBalance,
            'current_roommate_id' => $currentUserRoommate?->id,
            'roommates' => $roommates,
            'recent_expenses' => [
                'data' => $expenseItems,
                'next_page_url' => $recentExpenses->nextPageUrl(),
                'has_more' => $recentExpenses->hasMorePages(),
            ],
        ]);
    }
}
