<?php

namespace App\Http\Controllers\api\admin\cashier;

use App\Http\Controllers\Controller;
use App\Models\Cashier;
use App\Models\CashierGap;
use App\Models\CashierMan;
use App\Models\CashierShift;
use App\Models\Order;
use App\Services\ReportDateRangeService;
use App\Services\ShiftService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CashierGapController extends Controller
{
    public function __construct(private ShiftService $shiftService)
    {
    }

    public function lists(Request $request)
    {
        $cashiers = Cashier::select('id', 'name')->get();
        $cashier_men = CashierMan::select('id', 'user_name')->get();

        return response()->json([
            'cashiers' => $cashiers,
            'cashier_men' => $cashier_men,
        ]);
    }

    public function cashier_gap(Request $request)
    {
        $validation = Validator::make($request->all(), [
            'cashier_id' => 'exists:cashiers,id',
            'cashier_man_id' => 'exists:cashier_men,id',
            'from' => 'date',
            'to' => 'date',
        ]);
        if ($validation->fails()) {
            return response()->json([
                'errors' => $validation->errors(),
            ], 400);
        }

        $gaps = CashierGap::with('cashier', 'cashier_man', 'shift');
        if ($request->cashier_id) {
            $gaps = $gaps->where('cashier_id', $request->cashier_id);
        }
        if ($request->cashier_man_id) {
            $gaps = $gaps->where('cashier_man_id', $request->cashier_man_id);
        }
        if ($request->from) {
            $gaps = $gaps->whereDate('created_at', '>=', $request->from);
        }
        if ($request->to) {
            $gaps = $gaps->whereDate('created_at', '<=', $request->to);
        }

        $perPage = (int) ($request->per_page ?? 20);

        $paginated = $gaps
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $paginated->getCollection()->transform(function ($item) {
            $date = $item?->shift?->created_at ?? $item->created_at;

            return [
                'id' => $item->id,
                'amount' => $item->amount,
                'cashier_amount' => $item->cashier_amount,
                'cashier_id' => $item->cashier_id,
                'cashier_man_id' => $item->cashier_man_id,
                'cashier' => $item?->cashier?->name,
                'cashier_man' => $item?->cashier_man?->user_name,
                'shift' => $item->getRawOriginal('shift'),
                'date' => $date ? (is_string($date) ? Carbon::parse($date)->format('Y-m-d') : $date->format('Y-m-d')) : null,
            ];
        });

        return response()->json([
            'gaps' => $paginated->items(),
            'pagination' => [
                'total' => $paginated->total(),
                'per_page' => $paginated->perPage(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    public function end_shift_report(Request $request, $gap_id)
    {
        $gap = CashierGap::with(['cashier_man', 'cashier', 'shift'])->find($gap_id);

        if (!$gap && strlen((string) $gap_id) >= 14) {
            $prefix = substr((string) $gap_id, 0, 14);
            $query = CashierGap::with(['cashier_man', 'cashier', 'shift'])
                ->where('id', 'LIKE', $prefix . '%');
            if ($request->cashier_man_id) {
                $query->where('cashier_man_id', $request->cashier_man_id);
            }
            if ($request->cashier_amount !== null) {
                $query->where('cashier_amount', $request->cashier_amount);
            }
            $gap = $query->first();
        }

        if (!$gap && $request->cashier_man_id) {
            $gap = CashierGap::with(['cashier_man', 'cashier', 'shift'])
                ->where('cashier_man_id', $request->cashier_man_id)
                ->when($request->cashier_amount !== null, fn ($q) => $q->where('cashier_amount', $request->cashier_amount))
                ->when($request->amount !== null, fn ($q) => $q->where('amount', $request->amount))
                ->latest()
                ->first();
        }

        if (!$gap) {
            return response()->json(['errors' => 'Gap not found'], 404);
        }

        $cashierManId = (int) $gap->cashier_man_id;
        $cashierAmount = (float) ($gap->cashier_amount ?? 0);
        $rawShift = $gap->getRawOriginal('shift');
        $shiftRecord = null;

        if ($rawShift) {
            $shiftRecord = CashierShift::where('shift', $rawShift)
                ->where('cashier_man_id', $cashierManId)
                ->with('financial')
                ->first();
            if (!$shiftRecord) {
                $shiftRecord = CashierShift::where('shift', $rawShift)->with('financial')->first();
            }
        }

        // Only fall back to a shift on the same day as the gap (never grab an unrelated shift from days earlier)
        if (!$shiftRecord) {
            $gapDate = $gap->created_at ? $gap->created_at->format('Y-m-d') : ($request->date ?? date('Y-m-d'));
            $gapCreatedAt = $gap->created_at ?? now();

            $shiftRecord = CashierShift::where('cashier_man_id', $cashierManId)
                ->when($gap->cashier_id, fn ($q) => $q->where('cashier_id', $gap->cashier_id))
                ->whereDate('created_at', $gapDate)
                ->where('created_at', '<=', $gapCreatedAt)
                ->orderByDesc('created_at')
                ->with('financial')
                ->first();
        }

        $shift = $shiftRecord;
        $shiftNumber = $shift?->shift ?? $rawShift;

        $gapDate = $gap->created_at ? $gap->created_at->format('Y-m-d') : ($request->date ?? date('Y-m-d'));

        if (!$shiftNumber) {
            $shiftNumber = Order::where('cashier_man_id', $cashierManId)
                ->whereNotNull('shift')
                ->whereDate('created_at', $gapDate)
                ->orderByDesc('created_at')
                ->value('shift');

            if ($shiftNumber && !$shift) {
                $shift = CashierShift::where('shift', $shiftNumber)->with('financial')->first();
            }
        }

        // For legacy gaps recorded with shift = NULL (before shift enforcement),
        // scope strictly to that gap's business day so it shows that day's real orders without leaking other days.
        $resolvedShiftNumber = $shiftNumber ? (int) $shiftNumber : null;
        $legacyDateRange = null;
        if ($resolvedShiftNumber === null) {
            $legacyDateRange = app(ReportDateRangeService::class)->resolveDateRange($gapDate, $gapDate);
        }

        $branchId = $gap?->cashier_man?->branch_id;

        $summary = $this->shiftService->calculateShiftSummary(
            $cashierManId,
            $branchId,
            $resolvedShiftNumber,
            $shift,
            $cashierAmount,
            $legacyDateRange
        );

        return response()->json([
            'principle_price' => $summary['principle_price'],
            'price_after_discount' => $summary['price_after_discount'],
            'actual_total' => $summary['actual_total'],
            'start_amount' => $summary['start_amount'],
            'expenses' => $summary['expenses_grouped'],
            'perimission' => true,
            'financial_accounts' => $summary['financial_accounts'],
            'order_count' => $summary['order_count'],
            'total_amount' => $summary['total_amount'],
            'expenses_total' => $summary['expenses_total'],
            'total_orders' => $summary['total_orders'],
            'net_cash_drawer' => $summary['net_cash_drawer'],
            'net_cash_drawer2' => $summary['net_cash_drawer2'],
            'online_order' => $summary['online_order'],
            'void_order_count' => $summary['void_order_count'],
            'void_order_sum' => $summary['void_order_sum'],
            'due_module' => $summary['due_module'],
            'due_user' => $summary['due_user'],
            'start_balance' => $summary['start_balance'],
            'orders_count' => $summary['orders_count'],
            'orders_amount' => $summary['orders_amount'],
            'table_people' => $summary['table_people'],
            'gap' => $summary['gap'],
            'cashier_amount' => $cashierAmount,
            'cashier_man' => $gap?->cashier_man?->user_name,
            'cashier' => $gap?->cashier?->name,
            'shift_number' => $shiftNumber,
            'shift_start' => $shift?->start_time,
            'shift_end' => $shift?->end_time,
        ]);
    }
}
