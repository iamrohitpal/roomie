<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Roommate;
use App\Models\Settlement;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function index(Request $request)
    {
        $groupId = $request->attributes->get('active_group_id');

        $settlements = Settlement::where('group_id', $groupId)
            ->with(['sender', 'receiver'])
            ->latest()
            ->simplePaginate(20);

        return response()->json([
            'data' => $settlements->items(),
            'next_page_url' => $settlements->nextPageUrl(),
            'has_more' => $settlements->hasMorePages(),
        ]);
    }

    public function store(Request $request)
    {
        $groupId = $request->attributes->get('active_group_id');

        $request->validate([
            'sender_id' => 'required|exists:roommates,id',
            'receiver_id' => 'required|exists:roommates,id|different:sender_id',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'nullable|date',
        ]);

        $sender = Roommate::where('group_id', $groupId)->find($request->sender_id);
        $receiver = Roommate::where('group_id', $groupId)->find($request->receiver_id);

        if (! $sender || ! $receiver) {
            return response()->json([
                'message' => 'Both sender and receiver must belong to the active group.',
            ], 422);
        }

        $settlement = Settlement::create([
            'group_id' => $groupId,
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'amount' => $request->amount,
            'date' => $request->date ?? now()->toDateString(),
        ]);

        $settlement->load(['sender', 'receiver']);

        return response()->json([
            'message' => 'Settlement recorded!',
            'settlement' => $settlement,
        ], 201);
    }
}
