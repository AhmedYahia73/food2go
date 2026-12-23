<?php

namespace App\Services;

use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class OrderReportService
{
    /**
     * Compute instant real-time order metrics for a time range (optionally scoped to a branch).
     */
    public function buildInstantMetrics(Carbon $start, Carbon $end, ?int $branchId = null, bool $includeModules = true): array
    {
        $validBase = function () use ($start, $end, $branchId): Builder {
            $query = Order::whereBetween('orders.created_at', [$start, $end])
                ->where('orders.is_void', 0)
                ->whereIn('orders.order_status', ReportDateRangeService::VALID_ORDER_STATUSES);

            if ($branchId !== null) {
                $query->where('orders.branch_id', $branchId);
            }

            return $query;
        };

        $countOrders = $validBase()->count();
        $totalOrders = (float) $validBase()->sum('amount');
        $avgOrders = $countOrders > 0 ? ($totalOrders / $countOrders) : 0;

        $discount = (float) $validBase()
            ->selectRaw('
                COALESCE(SUM(total_discount), 0) +
                COALESCE(SUM(coupon_discount), 0) +
                COALESCE(SUM(free_discount), 0) AS total
            ')
            ->value('total');

        $totalDiscount = (float) $validBase()->sum('total_discount');
        $totalTax = (float) $validBase()->sum('total_tax');
        $serviceFees = (float) $validBase()->sum('service_fees');
        $deliveryFees = (float) $validBase()->sum('delivery_fees');

        $onlineWeb = (float) $validBase()->where('pos', 0)->where('source', 'web')->sum('amount');
        $onlineMobile = (float) $validBase()->where('pos', 0)->where('source', 'mobile')->sum('amount');
        $dineIn = (float) $validBase()->where('order_type', 'dine_in')->sum('amount');
        $delivery = (float) $validBase()->where('order_type', 'delivery')->where('due_from_delivery', 0)->sum('amount');
        $outOfDelivery = (float) $validBase()->where('order_type', 'delivery')->where('due_from_delivery', 1)->sum('amount');
        $takeAway = (float) $validBase()->where('order_type', 'take_away')->sum('amount');

        $voidBase = Order::whereBetween('created_at', [$start, $end])->where('is_void', 1);
        if ($branchId !== null) {
            $voidBase->where('branch_id', $branchId);
        }
        $voidOrderCount = (clone $voidBase)->count();
        $voidOrderSum = (float) (clone $voidBase)->sum('amount');

        $result = [
            'total_orders' => $totalOrders,
            'principle_price' => $totalOrders + $totalDiscount - $totalTax,
            'price_after_discount' => $totalOrders - $totalTax,
            'service_fees' => $serviceFees,
            'avg_orders' => $avgOrders,
            'count_orders' => $countOrders,
            'discount' => $discount,
            'online_web' => $onlineWeb,
            'online_mobile' => $onlineMobile,
            'dine_in' => $dineIn,
            'delivery' => $delivery,
            'out_of_delivery' => $outOfDelivery,
            'take_away' => $takeAway,
            'void_order_count' => $voidOrderCount,
            'void_order_sum' => $voidOrderSum,
            'total_tax' => $totalTax,
            'total_discount' => $totalDiscount,
            'delivery_fees' => $deliveryFees,
        ];

        if ($includeModules) {
            $result['due_module'] = (float) $validBase()->where('due_module', '>', 0)->sum('due_module');
            $result['due_user'] = (float) $validBase()->where('due', 1)->sum('amount');
            $result['paid_module'] = $validBase()
                ->selectRaw('SUM(order_financials.amount) as total_amount, finantiol_acountings.name')
                ->leftJoin('order_financials', 'order_financials.order_id', 'orders.id')
                ->leftJoin('finantiol_acountings', 'finantiol_acountings.id', 'order_financials.financial_id')
                ->whereNotNull('orders.module_id')
                ->groupBy('order_financials.financial_id', 'finantiol_acountings.name')
                ->get();
            $result['order_module'] = $validBase()->whereNotNull('module_id')->count();
        }

        return $result;
    }
}
