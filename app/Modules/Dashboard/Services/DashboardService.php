<?php

namespace App\Modules\Dashboard\Services;

use App\Models\AnnualPeriod;
use App\Models\AnnualTrader;
use App\Models\AnnualTraderLicense;
use App\Models\SmsCampaignRecipient;
use App\Models\Trader;
use App\Models\TraderLicense;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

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
     * Global statistics:
     * - Total traders
     * - Total master licenses
     *
     * Selected annual period statistics:
     * - Annual traders
     * - Annual renewed licenses
     * - Annual not renewed licenses
     * - Submitted SMS messages
     */
    private function getStatistics(?AnnualPeriod $period): array
    {
        $totalTraders = Trader::query()->count();

        $totalLicenses = TraderLicense::query()->count();

        if (!$period) {
            return [
                'total_traders' => $totalTraders,
                'total_licenses' => $totalLicenses,
                'annual_traders' => 0,
                'annual_renewed' => 0,
                'annual_not_renewed' => 0,
                'sms_submitted' => 0,
            ];
        }

        $annualTraders = AnnualTrader::query()
            ->where('annual_period_id', $period->id)
            ->count();

        $paidStatus = AnnualTraderLicense::PAYMENT_PAID;
        $unpaidStatus = AnnualTraderLicense::PAYMENT_UNPAID;

        $annualLicenseStatistics = DB::table('annual_trader_licenses as atl')
            ->join(
                'annual_traders as at',
                'at.id',
                '=',
                'atl.annual_trader_id'
            )
            ->where('at.annual_period_id', $period->id)
            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE atl.payment_status = ?
                ) AS annual_renewed',
                [$paidStatus]
            )
            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE atl.payment_status = ?
                ) AS annual_not_renewed',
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

            'total_licenses' => $totalLicenses,

            'annual_traders' => $annualTraders,

            'annual_renewed' => (int) (
                $annualLicenseStatistics->annual_renewed ?? 0
            ),

            'annual_not_renewed' => (int) (
                $annualLicenseStatistics->annual_not_renewed ?? 0
            ),

            'sms_submitted' => $smsSubmitted,
        ];
    }
}
