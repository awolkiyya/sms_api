<?php

namespace App\Modules\Dashboard\Services;

use App\Models\AnnualPeriod;
use App\Models\AnnualTrader;
use App\Models\AnnualTraderLicense;
use App\Models\SmsCampaignRecipient;
use App\Models\Trader;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class DashboardService
{
    /**
     * Retrieve dashboard information.
     */
    public function getDashboard(?string $annualPeriodId = null): array
    {
        $annualPeriods = AnnualPeriod::query()
            ->select([
                'id',
                'name',
                'year',
                'status',
            ])
            ->orderByDesc('year')
            ->get();

        $selectedPeriod = $this->resolveSelectedPeriod(
            $annualPeriods,
            $annualPeriodId
        );

        return [
            'annual_periods' => $this->formatAnnualPeriods($annualPeriods),

            'selected_period' => $selectedPeriod
                ? $this->formatSelectedPeriod($selectedPeriod)
                : null,

            'statistics' => $this->getStatistics($selectedPeriod),
        ];
    }

    /**
     * Resolve the selected annual period.
     */
    private function resolveSelectedPeriod(
        Collection $annualPeriods,
        ?string $annualPeriodId
    ): ?AnnualPeriod {
        if ($annualPeriodId !== null) {
            $period = $annualPeriods->firstWhere('id', $annualPeriodId);

            if (!$period) {
                throw (new ModelNotFoundException())
                    ->setModel(AnnualPeriod::class, [$annualPeriodId]);
            }

            return $period;
        }

        return $annualPeriods->firstWhere('status', 'ACTIVE')
            ?? $annualPeriods->first();
    }

    /**
     * Format annual periods for the dashboard selector.
     */
    private function formatAnnualPeriods(Collection $annualPeriods): array
    {
        return $annualPeriods
            ->map(fn (AnnualPeriod $period) => [
                'id' => $period->id,
                'name' => $period->name,
                'status' => $period->status,
            ])
            ->values()
            ->all();
    }

    /**
     * Format the selected period.
     */
    private function formatSelectedPeriod(AnnualPeriod $period): array
    {
        return [
            'id' => $period->id,
            'name' => $period->name,
            'status' => $period->status,
        ];
    }

    /**
     * Calculate dashboard statistics.
     *
     * Payment statistics count annual traders with at least
     * one license in the corresponding payment status.
     */
    private function getStatistics(?AnnualPeriod $period): array
    {
        $totalTraders = Trader::query()->count();

        if (!$period) {
            return [
                'total_traders' => $totalTraders,
                'annual_traders' => 0,
                'paid_traders' => 0,
                'unpaid_traders' => 0,
                'sms_submitted' => 0,
            ];
        }

        $paidStatus = AnnualTraderLicense::PAYMENT_PAID;
        $unpaidStatus = AnnualTraderLicense::PAYMENT_UNPAID;

        $annualTraderStatistics = AnnualTrader::query()
            ->where('annual_period_id', $period->id)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw(
                "
                COUNT(*) FILTER (
                    WHERE EXISTS (
                        SELECT 1
                        FROM annual_trader_licenses AS atl
                        WHERE atl.annual_trader_id = annual_traders.id
                            AND atl.payment_status = ?
                    )
                ) AS paid
                ",
                [$paidStatus]
            )
            ->selectRaw(
                "
                COUNT(*) FILTER (
                    WHERE EXISTS (
                        SELECT 1
                        FROM annual_trader_licenses AS atl
                        WHERE atl.annual_trader_id = annual_traders.id
                            AND atl.payment_status = ?
                    )
                ) AS unpaid
                ",
                [$unpaidStatus]
            )
            ->first();

        $smsSubmitted = SmsCampaignRecipient::query()
            ->where('delivery_status', 'SENT')
            ->whereHas('campaign', function ($query) use ($period) {
                $query->where('annual_period_id', $period->id);
            })
            ->count();

        return [
            'total_traders' => $totalTraders,

            'annual_traders' => (int) ($annualTraderStatistics->total ?? 0),

            'paid_traders' => (int) ($annualTraderStatistics->paid ?? 0),

            'unpaid_traders' => (int) ($annualTraderStatistics->unpaid ?? 0),

            'sms_submitted' => $smsSubmitted,
        ];
    }
}
