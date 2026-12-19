<?php

namespace App\Modules\Trader\Services;

use App\Models\AnnualTrader;
use App\Models\AnnualTraderLicense;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class AnnualTraderService
{
    /**
     * Cursor-paginated annual traders.
     */
    public function paginate(array $filters): CursorPaginator
    {
        $query = AnnualTrader::query()
            ->where('annual_period_id', $filters['annual_period_id'])
            ->with('trader')
            ->withCount([
                'licenses',

                'paidLicenses as paid_licenses_count',

                'unpaidLicenses as unpaid_licenses_count',

                // PAID means RENEWED.
                'paidLicenses as renewed_licenses_count',

                // UNPAID means NOT_RENEWED.
                'unpaidLicenses as not_renewed_licenses_count',
            ]);

        $this->applySearch($query, $filters);

        $this->applyPaymentStatusFilter($query, $filters);

        $this->applyLicenseCountFilters($query, $filters);

        // Stable ordering for cursor pagination.
        $query->orderBy('id');

        $perPage = (int) ($filters['per_page'] ?? 10);

        return $query
            ->cursorPaginate($perPage)
            ->withQueryString();
    }

    /**
     * Search trader and license information.
     */
    private function applySearch(
        Builder $query,
        array $filters
    ): void {
        $search = trim($filters['search'] ?? '');

        if ($search === '') {
            return;
        }

        $query->where(function (Builder $builder) use ($search) {
            $builder
                ->whereHas(
                    'trader',
                    function (Builder $traderQuery) use ($search) {
                        $traderQuery
                            ->where('tin', 'ILIKE', "%{$search}%")
                            ->orWhere('owner_name', 'ILIKE', "%{$search}%")
                            ->orWhere('phone_number', 'ILIKE', "%{$search}%");
                    }
                )
                ->orWhereHas(
                    'licenses.traderLicense',
                    function (Builder $licenseQuery) use ($search) {
                        $licenseQuery
                            ->where('license_number', 'ILIKE', "%{$search}%")
                            ->orWhere('business_name', 'ILIKE', "%{$search}%")
                            ->orWhere('city', 'ILIKE', "%{$search}%")
                            ->orWhere('subcity', 'ILIKE', "%{$search}%")
                            ->orWhere('wereda', 'ILIKE', "%{$search}%");
                    }
                );
        });
    }

    /**
     * Filter annual traders by individual license payment status.
     *
     * PAID = RENEWED.
     * UNPAID = NOT_RENEWED.
     */
    private function applyPaymentStatusFilter(
        Builder $query,
        array $filters
    ): void {
        $paymentStatus = $filters['payment_status'] ?? null;

        if (!$paymentStatus) {
            return;
        }

        $query->whereHas(
            'licenses',
            function (Builder $licenseQuery) use ($paymentStatus) {
                $licenseQuery->where(
                    'payment_status',
                    $paymentStatus
                );
            }
        );
    }

    /**
     * Filter by the total number of licenses.
     */
    private function applyLicenseCountFilters(
        Builder $query,
        array $filters
    ): void {
        if (isset($filters['min_license_count'])) {
            $query->has(
                'licenses',
                '>=',
                (int) $filters['min_license_count']
            );
        }

        if (isset($filters['max_license_count'])) {
            $query->has(
                'licenses',
                '<=',
                (int) $filters['max_license_count']
            );
        }
    }

    /**
     * Retrieve one annual trader with all license details.
     */
    public function find(string $id): AnnualTrader
    {
        $annualTrader = AnnualTrader::query()
            ->with([
                'trader',
                'annualPeriod',
                'licenses' => function ($query) {
                    $query->orderBy('id');
                },
                'licenses.traderLicense',
            ])
            ->withCount([
                'licenses',

                'paidLicenses as paid_licenses_count',

                'unpaidLicenses as unpaid_licenses_count',

                'paidLicenses as renewed_licenses_count',

                'unpaidLicenses as not_renewed_licenses_count',
            ])
            ->find($id);

        if (!$annualTrader) {
            throw (new ModelNotFoundException())
                ->setModel(AnnualTrader::class, [$id]);
        }

        return $annualTrader;
    }

    /**
     * Retrieve annual-period-wide summary statistics.
     */
    public function summary(string $annualPeriodId): array
    {
        $totalTraders = AnnualTrader::query()
            ->where('annual_period_id', $annualPeriodId)
            ->count();

        $licenseStats = AnnualTraderLicense::query()
            ->join(
                'annual_traders',
                'annual_traders.id',
                '=',
                'annual_trader_licenses.annual_trader_id'
            )
            ->where(
                'annual_traders.annual_period_id',
                $annualPeriodId
            )
            ->selectRaw('COUNT(*) AS total_licenses')

            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE annual_trader_licenses.payment_status = ?
                ) AS paid_licenses',
                [AnnualTraderLicense::PAYMENT_PAID]
            )

            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE annual_trader_licenses.payment_status = ?
                ) AS unpaid_licenses',
                [AnnualTraderLicense::PAYMENT_UNPAID]
            )

            // Renewal counts are derived from payment status.
            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE annual_trader_licenses.payment_status = ?
                ) AS renewed_licenses',
                [AnnualTraderLicense::PAYMENT_PAID]
            )

            ->selectRaw(
                'COUNT(*) FILTER (
                    WHERE annual_trader_licenses.payment_status = ?
                ) AS not_renewed_licenses',
                [AnnualTraderLicense::PAYMENT_UNPAID]
            )

            ->first();

        return [
            'total_traders' => (int) $totalTraders,

            'total_licenses' => (int) (
                $licenseStats->total_licenses ?? 0
            ),

            'paid_licenses' => (int) (
                $licenseStats->paid_licenses ?? 0
            ),

            'unpaid_licenses' => (int) (
                $licenseStats->unpaid_licenses ?? 0
            ),

            'renewed_licenses' => (int) (
                $licenseStats->renewed_licenses ?? 0
            ),

            'not_renewed_licenses' => (int) (
                $licenseStats->not_renewed_licenses ?? 0
            ),

            // No separate renewal state exists.
            'unknown_renewal_licenses' => 0,
        ];
    }
}
