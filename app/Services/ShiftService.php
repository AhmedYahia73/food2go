<?php

namespace App\Services;

use App\Models\CashierGap;
use App\Models\CashierMan;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\FinantiolAcounting;
use App\Models\Order;
use App\Models\OrderFinancial;
use App\Models\TablePeople;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class ShiftService
{
    /**
     * Ensure we have a valid active shift_number for a cashier_man.
     * If shift_number is null, attempt to recover the latest unclosed CashierShift and sync it back.
     */
    public function resolveActiveShiftNumber(CashierMan $cashierMan): ?int
    {
        if (!empty($cashierMan->shift_number)) {
            return (int) $cashierMan->shift_number;
        }

        $openShift = CashierShift::where('cashier_man_id', $cashierMan->id)
            ->whereNull('end_time')
            ->orderByDesc('id')
            ->first();

        if ($openShift && !empty($openShift->shift)) {
            $cashierMan->shift_number = $openShift->shift;
            if (empty($cashierMan->cashier_id) && !empty($openShift->cashier_id)) {
                $cashierMan->cashier_id = $openShift->cashier_id;
            }
            $cashierMan->save();

            return (int) $openShift->shift;
        }

        return null;
    }

    /**
     * Close all open shifts for a cashier_man (optionally limited to a specific shift number).
     */
    public function closeOpenShiftsForCashierMan(int $cashierManId, ?int $shiftNumber = null): void
    {
        $query = CashierShift::where('cashier_man_id', $cashierManId)
            ->whereNull('end_time');

        if ($shiftNumber !== null) {
            $query->where('shift', $shiftNumber);
        }

        $query->update(['end_time' => now()]);
    }

    /**
     * Upsert a CashierGap record for (cashier_man_id, shift) to prevent duplicate gap entries.
     */
    public function recordCashierGap(
        ?int $cashierId,
        int $cashierManId,
        int $shiftNumber,
        float $gap,
        float $cashierAmount
    ): CashierGap {
        $existing = CashierGap::where('cashier_man_id', $cashierManId)
            ->where('shift', $shiftNumber)
            ->first();

        if ($existing) {
            $existing->update([
                'cashier_id' => $cashierId,
                'amount' => $gap,
                'cashier_amount' => $cashierAmount,
            ]);

            return $existing;
        }

        return CashierGap::create([
            'cashier_id' => $cashierId,
            'cashier_man_id' => $cashierManId,
            'amount' => $gap,
            'cashier_amount' => $cashierAmount,
            'shift' => $shiftNumber,
        ]);
    }

    /**
     * Base query for paid/collected valid orders belonging to a specific cashier_man and shift
     * (or legacy shift IS NULL strictly scoped to a single business-day date range).
     *
     * @param array{0: Carbon, 1: Carbon}|null $legacyDateRange
     */
    public function paidOrdersQuery(int $cashierManId, ?int $shiftNumber, ?array $legacyDateRange = null): Builder
    {
        $query = Order::where('cashier_man_id', $cashierManId)
            ->where('is_void', 0)
            ->where('due', 0)
            ->where('due_module', 0)
            ->where(function ($q) {
                $q->where('status', 1)->orWhereNull('status');
            })
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('order_type', 'delivery')->where('due_from_delivery', 0);
                })->orWhere(function ($sub) {
                    $sub->where('order_type', '!=', 'delivery');
                });
            })
            ->where(function ($q) {
                $q->where('pos', 1)
                    ->orWhere(function ($sub) {
                        $sub->where('pos', 0)->where('order_status', '!=', 'pending');
                    });
            })
            ->whereIn('order_status', ReportDateRangeService::VALID_ORDER_STATUSES);

        return $this->applyShiftScope($query, $shiftNumber, $legacyDateRange);
    }

    /**
     * Base query for valid (non-void, non-canceled) orders of a cashier_man and shift.
     *
     * @param array{0: Carbon, 1: Carbon}|null $legacyDateRange
     */
    public function validOrdersQuery(int $cashierManId, ?int $shiftNumber, ?array $legacyDateRange = null): Builder
    {
        $query = Order::where('cashier_man_id', $cashierManId)
            ->where('is_void', 0)
            ->where(function ($q) {
                $q->where('status', 1)->orWhereNull('status');
            })
            ->whereIn('order_status', ReportDateRangeService::VALID_ORDER_STATUSES);

        return $this->applyShiftScope($query, $shiftNumber, $legacyDateRange);
    }

    /**
     * Scope an Order query to either a concrete shift number or a date-bounded legacy NULL shift.
     *
     * @param array{0: Carbon, 1: Carbon}|null $legacyDateRange
     */
    private function applyShiftScope(Builder $query, ?int $shiftNumber, ?array $legacyDateRange = null): Builder
    {
        if ($shiftNumber !== null) {
            return $query->where('shift', $shiftNumber);
        }

        if ($legacyDateRange !== null) {
            return $query->whereNull('shift')
                ->whereBetween('created_at', [$legacyDateRange[0], $legacyDateRange[1]]);
        }

        return $query->where('shift', -999999);
    }

    /**
     * Resolve the main (Cash) financial account for a branch.
     */
    public function getMainFinancialAccount(?int $branchId): ?FinantiolAcounting
    {
        if (empty($branchId)) {
            return null;
        }

        return FinantiolAcounting::where('main', 1)
            ->whereHas('branch', function ($q) use ($branchId) {
                $q->where('branches.id', $branchId);
            })
            ->first();
    }

    /**
     * Compute complete, consistent end-of-shift financial metrics.
     *
     * @param array{0: Carbon, 1: Carbon}|null $legacyDateRange
     */
    public function calculateShiftSummary(
        int $cashierManId,
        ?int $branchId,
        ?int $shiftNumber,
        ?CashierShift $shift,
        float $cashierAmount = 0,
        ?array $legacyDateRange = null
    ): array {
        $paidBase = $this->paidOrdersQuery($cashierManId, $shiftNumber, $legacyDateRange);
        $totalOrders = (float) (clone $paidBase)->sum('amount');
        $totalDiscount = (float) (clone $paidBase)->sum('total_discount');
        $totalTax = (float) (clone $paidBase)->sum('total_tax');
        $serviceFees = (float) (clone $paidBase)->sum('service_fees');

        $principlePrice = $totalOrders + $totalDiscount - $totalTax;
        $priceAfterDiscount = $totalOrders - $totalTax;

        $startTime = $shift?->start_time ?? ($legacyDateRange[0] ?? now());
        $endTime = $shift?->end_time ?? ($legacyDateRange[1] ?? now());
        $startAmount = (float) ($shift?->amount ?? 0);

        $expensesQuery = Expense::where('created_at', '>=', $startTime)
            ->where('created_at', '<=', $endTime)
            ->where('cahier_man_id', $cashierManId);
        if ($branchId) {
            $expensesQuery->where('branch_id', $branchId);
        }

        $expensesDetail = (clone $expensesQuery)->with('financial_account')->get();
        $totalExpenses = (float) $expensesDetail->sum('amount');

        $mainFinancial = $this->getMainFinancialAccount($branchId);
        $mainFinancialId = $mainFinancial?->id ?? 0;

        $paidOrderIds = (clone $paidBase)->pluck('id')->toArray();

        $orderFinancialCash = empty($paidOrderIds) || !$mainFinancialId
            ? 0.0
            : (float) OrderFinancial::where('financial_id', $mainFinancialId)
                ->whereIn('order_id', $paidOrderIds)
                ->sum('amount');

        $cashExpenses = $mainFinancialId
            ? (float) (clone $expensesQuery)->where('financial_account_id', $mainFinancialId)->sum('amount')
            : 0.0;

        $actualTotal = $totalOrders + $startAmount - $totalExpenses;
        $netCashDrawer = $actualTotal;
        $netCashDrawer2 = $orderFinancialCash + $startAmount - $cashExpenses;
        $gap = $netCashDrawer2 - $cashierAmount;

        // Counts and amounts by order_type
        $validBase = $this->validOrdersQuery($cashierManId, $shiftNumber, $legacyDateRange);
        $ordersCount = [
            'dine_in_orders_count' => (clone $validBase)->where('order_type', 'dine_in')->count(),
            'take_away_orders_count' => (clone $validBase)->where('order_type', 'take_away')->count(),
            'delivery_orders_count' => (clone $validBase)->where('order_type', 'delivery')->count(),
        ];
        $ordersAmount = [
            'dine_in_amount' => (float) (clone $validBase)->where('order_type', 'dine_in')->sum('amount'),
            'take_away_amount' => (float) (clone $validBase)->where('order_type', 'take_away')->sum('amount'),
            'delivery_amount' => (float) (clone $validBase)->where('order_type', 'delivery')->sum('amount'),
        ];

        $orderCount = (clone $validBase)->count();
        $voidBase = $this->applyShiftScope(
            Order::where('cashier_man_id', $cashierManId)->where('is_void', 1),
            $shiftNumber,
            $legacyDateRange
        );
        if ($branchId) {
            $voidBase->where('branch_id', $branchId);
        }
        $voidOrderCount = (clone $voidBase)->count();
        $voidOrderSum = (float) (clone $voidBase)->sum('amount');

        $dueModule = (float) (clone $validBase)->where('due_module', '>', 0)->sum('due_module');
        $dueUser = (float) (clone $validBase)->where('due', 1)->sum('amount');

        // Financial accounts breakdown by order_type (consistent paid/collected filter)
        $takeAwayIds = (clone $paidBase)->where('order_type', 'take_away')->pluck('id')->toArray();
        $deliveryIds = (clone $paidBase)->where('order_type', 'delivery')->pluck('id')->toArray();
        $dineInIds = (clone $paidBase)->where('order_type', 'dine_in')->pluck('id')->toArray();

        $financialAccounts = [];
        $financialAccountsBeforeExpenses = [];
        $totalAmountFa = 0.0;

        $accumulateFa = function (array $orderIds, string $bucketKey) use (&$financialAccounts, &$financialAccountsBeforeExpenses, &$totalAmountFa) {
            if (empty($orderIds)) {
                return;
            }
            $rows = OrderFinancial::selectRaw('financial_id, SUM(amount) as total_amount')
                ->whereIn('order_id', $orderIds)
                ->with('financials')
                ->groupBy('financial_id')
                ->get();

            foreach ($rows as $item) {
                $amt = (float) $item->total_amount;
                $totalAmountFa += $amt;
                if (!isset($financialAccounts[$item->financial_id])) {
                    $entry = [
                        'financial_id' => $item->financial_id,
                        'financial_name' => $item?->financials?->name,
                        'total_amount_delivery' => 0.0,
                        'total_amount_take_away' => 0.0,
                        'total_amount_dine_in' => 0.0,
                    ];
                    $financialAccounts[$item->financial_id] = $entry;
                    $financialAccountsBeforeExpenses[$item->financial_id] = $entry;
                }
                $financialAccounts[$item->financial_id][$bucketKey] += $amt;
                $financialAccountsBeforeExpenses[$item->financial_id][$bucketKey] += $amt;
            }
        };

        $accumulateFa($deliveryIds, 'total_amount_delivery');
        $accumulateFa($takeAwayIds, 'total_amount_take_away');
        $accumulateFa($dineInIds, 'total_amount_dine_in');

        foreach ($expensesDetail as $item) {
            $amt = (float) $item->amount;
            $totalAmountFa -= $amt;
            $accId = $item->financial_account_id;
            if (isset($financialAccounts[$accId])) {
                $financialAccounts[$accId]['total_amount_delivery'] -= $amt;
            } else {
                $financialAccounts[$accId] = [
                    'financial_id' => $accId,
                    'financial_name' => $item?->financial_account?->name,
                    'total_amount_delivery' => -$amt,
                    'total_amount_take_away' => 0.0,
                    'total_amount_dine_in' => 0.0,
                ];
            }
        }

        $expensesGrouped = (clone $expensesQuery)
            ->selectRaw('financial_account_id, category_id, SUM(amount) AS total')
            ->with('financial_account', 'category')
            ->groupBy('financial_account_id')
            ->groupBy('category_id')
            ->get()
            ->map(fn ($item) => [
                'financial_account' => $item?->financial_account?->name,
                'category' => $item?->category?->name,
                'total' => (float) $item->total,
            ]);

        // Online orders for this shift (valid non-void only)
        $onlinePaidRows = $this->applyShiftScope(
            Order::selectRaw('payment_method_id, SUM(amount) AS amount')
                ->where('pos', 0)
                ->where('is_void', 0)
                ->whereIn('order_status', ReportDateRangeService::VALID_ORDER_STATUSES)
                ->where('cashier_man_id', $cashierManId),
            $shiftNumber,
            $legacyDateRange
        )
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('payment_method_id', '!=', 2)
                        ->where(function ($q2) {
                            $q2->where('status', 1)->orWhereNull('status');
                        });
                })->orWhereHas('financial_accountigs');
            })
            ->with('payment_method')
            ->groupBy('payment_method_id')
            ->get()
            ->map(fn ($i) => [
                'payment_method' => $i?->payment_method?->name,
                'payment_method_id' => $i->payment_method_id,
                'amount' => (float) $i->amount,
            ])
            ->values()
            ->all();

        $onlineUnpaidRows = $this->applyShiftScope(
            Order::selectRaw('payment_method_id, SUM(amount) AS amount')
                ->where('pos', 0)
                ->where('is_void', 0)
                ->whereIn('order_status', ReportDateRangeService::VALID_ORDER_STATUSES)
                ->where('cashier_man_id', $cashierManId),
            $shiftNumber,
            $legacyDateRange
        )
            ->where('payment_method_id', 2)
            ->whereDoesntHave('financial_accountigs')
            ->where(function ($q) {
                $q->where('status', 1)->orWhereNull('status');
            })
            ->with('payment_method')
            ->groupBy('payment_method_id')
            ->get()
            ->map(fn ($i) => [
                'payment_method' => $i?->payment_method?->name,
                'payment_method_id' => $i->payment_method_id,
                'amount' => (float) $i->amount,
            ])
            ->values()
            ->all();

        $people = $shiftNumber !== null
            ? (int) (TablePeople::where('is_active', 0)->where('shift_number', $shiftNumber)->sum('count') ?? 0)
            : 0;

        return [
            'principle_price' => $principlePrice,
            'price_after_discount' => $priceAfterDiscount,
            'actual_total' => $actualTotal,
            'start_amount' => $startAmount,
            'total_expenses' => $totalExpenses,
            'cash_expenses' => $cashExpenses,
            'expenses_grouped' => $expensesGrouped,
            'expenses_total' => $totalExpenses,
            'financial_accounts' => collect($financialAccounts)->values(),
            'financial_accounts2' => collect($financialAccountsBeforeExpenses)->values(),
            'order_count' => $orderCount,
            'total_amount' => $totalAmountFa,
            'total_orders' => $totalOrders,
            'total_tax' => $totalTax,
            'total_discount' => $totalDiscount,
            'service_fees' => $serviceFees,
            'net_cash_drawer' => $netCashDrawer,
            'net_cash_drawer2' => $netCashDrawer2,
            'order_financial_cash' => $orderFinancialCash,
            'gap' => $gap,
            'cashier_amount' => $cashierAmount,
            'online_order' => [
                'paid' => $onlinePaidRows,
                'un_paid' => $onlineUnpaidRows,
            ],
            'void_order_count' => $voidOrderCount,
            'void_order_sum' => $voidOrderSum,
            'due_module' => $dueModule,
            'due_user' => $dueUser,
            'start_balance' => [
                'amount' => $startAmount,
                'financial' => $shift?->financial?->name,
            ],
            'orders_count' => $ordersCount,
            'orders_amount' => $ordersAmount,
            'table_people' => $people,
        ];
    }
}
