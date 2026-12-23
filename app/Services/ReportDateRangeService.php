<?php

namespace App\Services;

use App\Models\CompanyInfo;
use App\Models\TimeSittings;
use Carbon\Carbon;

class ReportDateRangeService
{
    public const VALID_ORDER_STATUSES = [
        'pending',
        'confirmed',
        'processing',
        'out_for_delivery',
        'delivered',
        'scheduled',
    ];

    /**
     * Resolve a [Carbon $start, Carbon $end] range from TimeSittings for explicit from/to filters.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveDateRange(?string $from, ?string $to): array
    {
        $fromDate = $from ?? '1990-01-01';
        $toDate = $to ?? date('Y-m-d');

        $bounds = $this->getTimeSittingBounds();
        if ($bounds === null) {
            return [
                Carbon::parse($fromDate . ' 00:00:00'),
                Carbon::parse($toDate . ' 23:59:59'),
            ];
        }

        [$first, $last] = $bounds;

        $start = Carbon::parse($fromDate . ' ' . $first->from);
        $end = Carbon::parse($toDate . ' ' . $last->from)
            ->addHours((int) $last->hours)
            ->addMinutes((int) $last->minutes);

        if ($start >= $end) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    /**
     * Resolve [Carbon $start, Carbon $end] for the current active business day (used by live/instant reports).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveCurrentBusinessDay(): array
    {
        $bounds = $this->getTimeSittingBounds();
        $today = date('Y-m-d');

        if ($bounds === null) {
            return [
                Carbon::parse($today . ' 00:00:00'),
                Carbon::parse($today . ' 23:59:59'),
            ];
        }

        [$first] = $bounds;
        $reportTime = (int) (CompanyInfo::first()?->report_time ?? 1);

        $start = Carbon::parse($today . ' ' . $first->from);
        $end = $start->copy()->subHours($reportTime)->addDay();

        if ($start > now()) {
            $start = $start->subDay();
            $end = $end->subDay();
        }

        return [$start, $end];
    }

    /**
     * Find earliest opening sitting and latest closing sitting across branches.
     *
     * @return array{0: TimeSittings, 1: TimeSittings}|null
     */
    private function getTimeSittingBounds(): ?array
    {
        $timeSittings = TimeSittings::get();
        if ($timeSittings->isEmpty()) {
            return null;
        }

        $byBranch = [];
        foreach ($timeSittings as $item) {
            $byBranch[$item->branch_id][] = $item;
        }

        $count = 0;
        $to = $timeSittings[0];
        $from = $timeSittings[0];

        foreach ($byBranch as $branchSittings) {
            $branchCount = count($branchSittings);
            $branchLast = $branchSittings[$branchCount - 1];
            if ($branchCount > $count || ($branchCount === $count && $branchLast->from > $to->from)) {
                $count = $branchCount;
                $to = $branchLast;
            }
            if ($from->from > $branchSittings[0]->from) {
                $from = $branchSittings[0];
            }
        }

        return [$from, $to];
    }
}
