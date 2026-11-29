<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseSplit;
use App\Models\Roommate;
use App\Services\FirebaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public function __construct(protected FirebaseService $firebase) {}

    public function index(Request $request)
    {
        $group = $request->attributes->get('active_group');
        $groupId = $group->id;
        $user = $request->user();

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

        $expenses = $query->latest()->simplePaginate(20);
        $items = collect($expenses->items())->map(fn ($expense) => $this->formatExpense($expense, $user->id, $group->created_by));

        return response()->json([
            'data' => $items,
            'next_page_url' => $expenses->nextPageUrl(),
            'has_more' => $expenses->hasMorePages(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $group = $request->attributes->get('active_group');
        $expense = Expense::where('group_id', $group->id)
            ->with(['payer', 'splits.roommate'])
            ->findOrFail($id);

        return response()->json([
            'expense' => $this->formatExpense($expense, $request->user()->id, $group->created_by),
        ]);
    }

    public function store(Request $request)
    {
        $group = $request->attributes->get('active_group');
        $groupId = $group->id;
        $user = $request->user();

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'splits' => 'required|array|min:1',
            'splits.*' => 'required|numeric|min:0',
            'date' => 'required|date',
            'category' => 'nullable|string|max:100',
        ]);

        $totalSplits = array_sum($request->splits);
        if (abs($totalSplits - (float) $request->amount) > 0.1) {
            return response()->json([
                'message' => 'Sum of splits (₹'.number_format($totalSplits, 2).') must equal total amount (₹'.number_format((float) $request->amount, 2).').',
                'errors' => ['amount' => ['Sum of splits must equal total amount.']],
            ], 422);
        }

        $roommate = Roommate::where('group_id', $groupId)
            ->where('user_id', $user->id)
            ->first();

        if (! $roommate) {
            return response()->json(['message' => 'User roommate record not found in this group.'], 422);
        }

        $validRoommateIds = Roommate::where('group_id', $groupId)->pluck('id')->toArray();
        foreach (array_keys($request->splits) as $splitRoommateId) {
            if (! in_array((int) $splitRoommateId, $validRoommateIds, true)) {
                return response()->json([
                    'message' => 'One or more split roommates do not belong to this group.',
                ], 422);
            }
        }

        $expense = DB::transaction(function () use ($request, $roommate, $groupId) {
            $expense = Expense::create([
                'group_id' => $groupId,
                'description' => $request->description,
                'amount' => $request->amount,
                'payer_id' => $roommate->id,
                'date' => $request->date,
                'category' => $request->category ?: 'General',
            ]);

            foreach ($request->splits as $roommateId => $amount) {
                if ((float) $amount > 0) {
                    ExpenseSplit::create([
                        'expense_id' => $expense->id,
                        'roommate_id' => (int) $roommateId,
                        'amount' => $amount,
                    ]);
                }
            }

            return $expense;
        });

        $this->firebase->notifyGroup(
            $groupId,
            'New Expense in '.$group->name,
            ($user->name ?: $user->phone).' added: '.$request->description.' (₹'.$request->amount.')',
            ['type' => 'expense', 'expense_id' => (string) $expense->id, 'group_id' => (string) $groupId],
            $user->id
        );

        $expense->load(['payer', 'splits.roommate']);

        return response()->json([
            'message' => 'Expense added!',
            'expense' => $this->formatExpense($expense, $user->id, $group->created_by),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $group = $request->attributes->get('active_group');
        $user = $request->user();
        $expense = Expense::where('group_id', $group->id)->with('payer')->findOrFail($id);

        if ($expense->payer?->user_id !== $user->id) {
            return response()->json(['message' => 'You can only edit your own expenses.'], 403);
        }

        if ($expense->created_at->diffInMinutes(now()) > 10) {
            return response()->json(['message' => 'You can only edit expenses within 10 minutes of adding them.'], 403);
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'splits' => 'required|array|min:1',
            'splits.*' => 'required|numeric|min:0',
            'date' => 'required|date',
            'category' => 'nullable|string|max:100',
        ]);

        $totalSplits = array_sum($request->splits);
        if (abs($totalSplits - (float) $request->amount) > 0.1) {
            return response()->json([
                'message' => 'Sum of splits must equal total amount.',
                'errors' => ['amount' => ['Sum of splits must equal total amount.']],
            ], 422);
        }

        DB::transaction(function () use ($request, $expense) {
            $expense->update([
                'description' => $request->description,
                'amount' => $request->amount,
                'date' => $request->date,
                'category' => $request->category ?: 'General',
            ]);

            $expense->splits()->delete();
            foreach ($request->splits as $roommateId => $amount) {
                if ((float) $amount > 0) {
                    ExpenseSplit::create([
                        'expense_id' => $expense->id,
                        'roommate_id' => (int) $roommateId,
                        'amount' => $amount,
                    ]);
                }
            }
        });

        $expense->load(['payer', 'splits.roommate']);

        return response()->json([
            'message' => 'Expense updated!',
            'expense' => $this->formatExpense($expense, $user->id, $group->created_by),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $group = $request->attributes->get('active_group');
        $expense = Expense::where('group_id', $group->id)->findOrFail($id);

        if ($group->created_by !== $request->user()->id) {
            return response()->json(['message' => 'Only the group owner can delete expenses.'], 403);
        }

        DB::transaction(function () use ($expense) {
            $expense->splits()->delete();
            $expense->delete();
        });

        return response()->json(['message' => 'Expense deleted successfully.']);
    }

    private function formatExpense(Expense $expense, int $userId, int $groupCreatorId): array
    {
        return array_merge($expense->toArray(), [
            'can_edit' => $expense->payer?->user_id === $userId && $expense->created_at->diffInMinutes(now()) <= 10,
            'can_delete' => $groupCreatorId === $userId,
        ]);
    }
}
