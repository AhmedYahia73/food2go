<?php

namespace App\Http\Controllers\api\admin\shifts;

use App\Http\Controllers\Controller;
use App\Models\CafeLocation;
use App\Models\Cashier;
use App\Models\CashierMan;
use App\Models\CashierShift;
use App\Models\Order;
use App\Services\ShiftService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ShiftPanelController extends Controller
{
    public function __construct(private ShiftService $shiftService)
    {
    }

    public function shifts(Request $request)
    {
        $cashier_shifts = CashierShift::whereNull('end_time')
            ->whereHas('cashier_man')
            ->with('cashier_man', 'cashier')
            ->orderByDesc('start_time')
            ->get()
            ->map(function ($item) {
                return [
                    'id' => (string) $item->id,
                    'shift' => $item->shift,
                    'start_time' => $item->start_time,
                    'cashier_man_id' => $item->cashier_man_id,
                    'cashier_man' => $item?->cashier_man?->user_name,
                    'cashier_id' => $item->cashier_id,
                    'cashier' => $item?->cashier?->name,
                ];
            });

        return response()->json([
            'cashier_shifts' => $cashier_shifts,
        ]);
    }

    public function end_shift(Request $request, $id)
    {
        $cashierShift = CashierShift::where('id', $id)
            ->with('cashier_man', 'cashier', 'financial')
            ->first();

        if (!$cashierShift) {
            return response()->json([
                'errors' => 'id is wrong',
            ], 400);
        }

        $cashierMan = $cashierShift->cashier_man;
        $cashierManId = $cashierMan?->id ?? $cashierShift->cashier_man_id;
        $branchId = $cashierMan?->branch_id;
        $shiftNumber = (int) $cashierShift->shift;
        $reportRole = $cashierMan?->report ?? 'unactive';
        $requiresAmount = ($reportRole === 'unactive') || (bool) ($cashierMan?->enter_amount ?? false);

        if ($requiresAmount && $cashierMan) {
            $validator = Validator::make($request->all(), [
                'amount' => ['required', 'numeric'],
            ]);
            if ($validator->fails()) {
                return response()->json([
                    'errors' => $validator->errors(),
                ], 400);
            }
        }

        $cashierAmount = (float) ($request->amount ?? 0);

        // Ensure end_time is set before computing shift window
        $cashierShift->end_time = now();
        $cashierShift->save();

        $summary = $cashierManId
            ? $this->shiftService->calculateShiftSummary(
                (int) $cashierManId,
                $branchId,
                $shiftNumber,
                $cashierShift,
                $cashierAmount
            )
            : null;

        if ($requiresAmount && $cashierManId && $summary) {
            $this->shiftService->recordCashierGap(
                $cashierShift->cashier_id ?? $cashierMan?->cashier_id,
                (int) $cashierManId,
                $shiftNumber,
                $summary['gap'],
                $cashierAmount
            );
        }

        $hallOrders = null;
        if ($cashierMan && $cashierMan->hall_orders) {
            $hallOrders = CafeLocation::query()
                ->selectRaw('
                    cafe_locations.id as hall_id,
                    cafe_locations.name as hall_name,
                    COUNT(orders.id) as order_count
                ')
                ->where('cafe_locations.branch_id', $branchId)
                ->leftJoin('cafe_tables', 'cafe_tables.location_id', '=', 'cafe_locations.id')
                ->leftJoin('orders', function ($join) use ($branchId, $cashierManId, $shiftNumber) {
                    $join->on('orders.table_id', '=', 'cafe_tables.id')
                        ->where('orders.branch_id', $branchId)
                        ->where('orders.cashier_man_id', $cashierManId)
                        ->where('orders.is_void', 0)
                        ->where('orders.shift', $shiftNumber);
                })
                ->groupBy('cafe_locations.id', 'cafe_locations.name')
                ->get();
        }

        $this->finalizeShiftClose($cashierShift, $cashierMan);

        if (!$summary) {
            return response()->json([
                'success' => 'Shift closed successfully',
            ]);
        }

        if ($reportRole === 'unactive') {
            $arr = [
                'principle_price' => $summary['principle_price'],
                'price_after_discount' => $summary['price_after_discount'],
                'start_amount' => $summary['start_amount'],
                'expenses' => $summary['total_expenses'],
                'total_orders' => $summary['total_orders'],
                'actual_total' => $summary['actual_total'],
                'gap' => $summary['gap'],
                'cashier_amount' => $cashierAmount,
                'net_cash_drawer' => $summary['net_cash_drawer'],
                'net_cash_drawer2' => $summary['net_cash_drawer2'],
                'orders_count' => $summary['orders_count'],
                'orders_amount' => $summary['orders_amount'],
                'table_people' => $summary['table_people'],
            ];
            if ($hallOrders !== null) {
                $arr['hall_orders'] = $hallOrders;
            }

            return response()->json($arr);
        }

        $captainOrder = Order::selectRaw('
                orders.captain_id,
                finantiol_acountings.id as financial_id,
                finantiol_acountings.name as financial_name,
                SUM(order_financials.amount) AS total_financial
            ')
            ->join('order_financials', 'orders.id', '=', 'order_financials.order_id')
            ->join('finantiol_acountings', 'finantiol_acountings.id', '=', 'order_financials.financial_id')
            ->where('orders.pos', 1)
            ->whereNotNull('orders.captain_id')
            ->where(function ($q) {
                $q->where('orders.status', 1)->orWhereNull('orders.status');
            })
            ->where('orders.shift', $shiftNumber)
            ->where('orders.is_void', 0)
            ->with('captain')
            ->groupBy('orders.captain_id', 'finantiol_acountings.id', 'finantiol_acountings.name')
            ->get();

        $arr = [
            'principle_price' => $summary['principle_price'],
            'price_after_discount' => $summary['price_after_discount'],
            'actual_total' => $summary['actual_total'],
            'start_amount' => $summary['start_amount'],
            'expenses' => $summary['expenses_grouped'],
            'perimission' => true,
            'financial_accounts' => $summary['financial_accounts'],
            'financial_accounts2' => $summary['financial_accounts2'],
            'report_role' => $reportRole,
            'captain_order' => $captainOrder,
            'due_module' => $summary['due_module'],
            'due_user' => $summary['due_user'],
            'start_balance' => $summary['start_balance'],
            'total_orders' => $summary['total_orders'],
            'net_cash_drawer' => $summary['net_cash_drawer'],
            'net_cash_drawer2' => $summary['net_cash_drawer2'],
            'orders_count' => $summary['orders_count'],
            'orders_amount' => $summary['orders_amount'],
            'table_people' => $summary['table_people'],
        ];

        if ($reportRole === 'all') {
            $groupModules = Order::selectRaw('module_id, SUM(amount) AS amount, SUM(due_module) AS due_module, group_products.name AS module_name')
                ->join('group_products', 'group_products.id', '=', 'orders.module_id')
                ->with('group_module')
                ->groupBy('module_id', 'group_products.name')
                ->where('shift', $shiftNumber)
                ->where('is_void', 0)
                ->get()
                ->map(fn ($item) => [
                    'amount' => $item->amount,
                    'due' => $item->due_module,
                    'module' => $item?->module_name,
                ]);

            $arr['order_count'] = $summary['order_count'];
            $arr['total_amount'] = $summary['total_amount'];
            $arr['expenses_total'] = $summary['expenses_total'];
            $arr['group_modules'] = $groupModules;
            $arr['online_order'] = $summary['online_order'];
            $arr['void_order_count'] = $summary['void_order_count'];
            $arr['void_order_sum'] = $summary['void_order_sum'];
        }

        if ($hallOrders !== null) {
            $arr['hall_orders'] = $hallOrders;
        }
        if ($cashierMan?->service_fees) {
            $arr['service_fees'] = $summary['service_fees'];
        }
        if ($cashierMan?->total_tax) {
            $arr['total_tax'] = $summary['total_tax'];
        }
        if ($cashierMan?->enter_amount) {
            $arr['gap'] = $summary['gap'];
            $arr['cashier_amount'] = $cashierAmount;
        }

        return response()->json($arr);
    }

    private function finalizeShiftClose(CashierShift $cashierShift, ?CashierMan $cashierMan): void
    {
        if ($cashierMan) {
            $cashierMan->tokens()->delete();

            // Check if the cashier still has another open shift; otherwise clear shift_number and cashier_id
            $otherOpenShift = CashierShift::where('cashier_man_id', $cashierMan->id)
                ->whereNull('end_time')
                ->orderByDesc('id')
                ->first();

            if ($otherOpenShift) {
                $cashierMan->shift_number = $otherOpenShift->shift;
                $cashierMan->cashier_id = $otherOpenShift->cashier_id;
            } else {
                $cashierMan->shift_number = null;
                $cashierMan->cashier_id = null;
            }
            $cashierMan->save();
        }

        if ($cashierShift->cashier_id) {
            $stillOpenOnCashier = CashierShift::where('cashier_id', $cashierShift->cashier_id)
                ->whereNull('end_time')
                ->exists();
            if (!$stillOpenOnCashier) {
                Cashier::where('id', $cashierShift->cashier_id)
                    ->update(['cashier_active' => 0]);
            }
        }
    }
}
