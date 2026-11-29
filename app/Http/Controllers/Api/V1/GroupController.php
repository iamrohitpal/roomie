<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseSplit;
use App\Models\Group;
use App\Models\Roommate;
use App\Models\Settlement;
use App\Services\FirebaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GroupController extends Controller
{
    public function __construct(protected FirebaseService $firebase) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $query = $user->groups()->withCount(['roommates', 'users']);

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('invite_code', 'like', "%{$search}%");
            });
        }

        $groups = $query->latest()->simplePaginate(20);
        $items = collect($groups->items())->map(function ($group) use ($user) {
            return array_merge($group->toArray(), [
                'is_owner' => $group->created_by === $user->id,
            ]);
        });

        return response()->json([
            'data' => $items,
            'next_page_url' => $groups->nextPageUrl(),
            'has_more' => $groups->hasMorePages(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['name' => 'required|string|max:255']);
        $user = $request->user();

        $group = DB::transaction(function () use ($request, $user) {
            $group = Group::create([
                'name' => $request->name,
                'invite_code' => strtoupper(Str::random(6)),
                'created_by' => $user->id,
            ]);

            $group->users()->attach($user->id, ['role' => 'admin']);

            Roommate::create([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'name' => $user->name ?: $user->phone,
                'phone' => $user->phone,
                'avatar' => $user->avatar,
            ]);

            return $group;
        });

        $group->loadCount(['roommates', 'users']);

        return response()->json([
            'message' => "Group '{$group->name}' created!",
            'group' => array_merge($group->toArray(), ['is_owner' => true]),
        ], 201);
    }

    public function join(Request $request)
    {
        $request->validate(['invite_code' => 'required|string']);
        $user = $request->user();
        $code = strtoupper(trim($request->invite_code));

        $group = Group::where('invite_code', $code)->first();

        if (! $group) {
            return response()->json([
                'message' => 'Invalid invite code.',
                'errors' => ['invite_code' => ['Invalid invite code.']],
            ], 422);
        }

        if ($group->users()->where('user_id', $user->id)->exists()) {
            $group->loadCount(['roommates', 'users']);

            return response()->json([
                'message' => "You are already a member of {$group->name}.",
                'already_member' => true,
                'group' => array_merge($group->toArray(), ['is_owner' => $group->created_by === $user->id]),
            ]);
        }

        DB::transaction(function () use ($group, $user) {
            $group->users()->attach($user->id, ['role' => 'member']);

            Roommate::firstOrCreate(
                ['group_id' => $group->id, 'user_id' => $user->id],
                [
                    'name' => $user->name ?: $user->phone,
                    'phone' => $user->phone ?? '',
                    'avatar' => $user->avatar,
                ]
            );
        });

        $this->firebase->notifyGroup(
            $group->id,
            'New Roommate Joined!',
            ($user->name ?: $user->phone).' has joined '.$group->name.'.',
            ['type' => 'new_member', 'group_id' => $group->id],
            $user->id
        );

        $group->loadCount(['roommates', 'users']);

        return response()->json([
            'message' => 'Joined group successfully!',
            'already_member' => false,
            'group' => array_merge($group->toArray(), ['is_owner' => false]),
        ]);
    }

    public function clearData(Request $request, int $id)
    {
        $user = $request->user();
        $group = $user->groups()->where('groups.id', $id)->where('created_by', $user->id)->first();

        if (! $group) {
            return response()->json([
                'message' => 'Only the group creator can clear group data.',
            ], 403);
        }

        DB::transaction(function () use ($id) {
            ExpenseSplit::whereIn('expense_id', Expense::where('group_id', $id)->pluck('id'))->delete();
            Expense::where('group_id', $id)->delete();
            Settlement::where('group_id', $id)->delete();
        });

        return response()->json(['message' => 'All group data has been cleared successfully.']);
    }

    public function exportCsv(Request $request, int $id)
    {
        $group = $request->user()->groups()->findOrFail($id);
        $filename = 'Roomie_Report_'.Str::slug($group->name).'_'.date('Y-m-d').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename={$filename}",
        ];

        $callback = function () use ($group) {
            $file = fopen('php://output', 'w');

            fputcsv($file, ['GROUP REPORT: '.$group->name]);
            fputcsv($file, ['Generated on: '.date('Y-m-d H:i:s')]);
            fputcsv($file, []);

            fputcsv($file, ['--- EXPENSES ---']);
            fputcsv($file, ['Date', 'Description', 'Payer', 'Category', 'Amount (INR)', 'Splits']);
            $expenses = Expense::where('group_id', $group->id)->with(['payer', 'splits.roommate'])->latest()->get();
            foreach ($expenses as $e) {
                $splitInfo = $e->splits->map(fn ($s) => ($s->roommate?->name ?? 'Unknown').': '.$s->amount)->join('; ');
                fputcsv($file, [$e->date, $e->description, $e->payer?->name ?? 'Unknown', $e->category, $e->amount, $splitInfo]);
            }
            fputcsv($file, []);

            fputcsv($file, ['--- SETTLEMENTS ---']);
            fputcsv($file, ['Date', 'From', 'To', 'Amount (INR)']);
            $settlements = Settlement::where('group_id', $group->id)->with(['sender', 'receiver'])->latest()->get();
            foreach ($settlements as $s) {
                fputcsv($file, [$s->date, $s->sender?->name ?? 'Unknown', $s->receiver?->name ?? 'Unknown', $s->amount]);
            }
            fputcsv($file, []);

            fputcsv($file, ['--- USER SUMMARY ---']);
            fputcsv($file, ['Roommate', 'Phone', 'Total Paid', 'Total Borrowed', 'Net Balance']);
            $roommates = Roommate::where('group_id', $group->id)->get();
            foreach ($roommates as $r) {
                $paid = Expense::where('group_id', $group->id)->where('payer_id', $r->id)->sum('amount');
                $borrowed = ExpenseSplit::whereHas('expense', fn ($q) => $q->where('group_id', $group->id))
                    ->where('roommate_id', $r->id)->sum('amount');
                fputcsv($file, [$r->name, $r->phone, $paid, $borrowed, $paid - $borrowed]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
