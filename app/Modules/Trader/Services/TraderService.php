<?php

namespace App\Modules\Trader\Services;

use App\Models\AnnualTrader;
use App\Models\Trader;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class TraderService
{
    /**
     * Paginate traders with optional search, license count,
     * annual period, and license payment filters.
     */
    public function paginate(array $filters = []): CursorPaginator
    {
        $query = Trader::query();

        $this->applySearch($query, $filters);

        $this->applyLicenseCountFilters($query, $filters);

        $this->applyAnnualFilters($query, $filters);

        $allowedSortColumns = [
            'tin',
            'owner_name',
            'phone_number',
            'last_imported_at',
            'created_at',
        ];

        $sortBy = $filters['sort_by'] ?? 'created_at';

        if (!in_array($sortBy, $allowedSortColumns, true)) {
            $sortBy = 'created_at';
        }

        $sortDirection = strtolower(
            $filters['sort_direction'] ?? 'desc'
        );

        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = 'desc';
        }

        $perPage = min(
            max((int) ($filters['per_page'] ?? 25), 1),
            100
        );

        $query
            ->withCount([
                'licenses',
                'annualTraders',
            ])
            ->orderBy($sortBy, $sortDirection);

        // Stable ordering for cursor pagination.
        if ($sortBy !== 'id') {
            $query->orderBy('id', $sortDirection);
        }

        return $query
            ->cursorPaginate($perPage)
            ->appends(Arr::except($filters, ['cursor']));
    }

    /**
     * Retrieve a trader with complete license and annual history.
     */
    public function find(string $id): Trader
    {
        return Trader::query()
            ->with([
                'licenses' => function ($query) {
                    $query->orderBy('license_number');
                },

                'annualTraders' => function ($query) {
                    $query
                        ->with([
                            'annualPeriod',

                            'licenses' => function ($licenseQuery) {
                                $licenseQuery->with('traderLicense');
                            },
                        ])
                        ->orderByDesc('created_at');
                },
            ])
            ->withCount([
                'licenses',
                'annualTraders',
            ])
            ->findOrFail($id);
    }

    /**
     * Global trader summary.
     *
     * Payment counts represent annual traders with at least
     * one license in the corresponding payment status.
     */
    public function summary(): array
    {
        return [
            'total_traders' => Trader::count(),

            'total_annual_registrations' => AnnualTrader::count(),

            'paid_annual_registrations' => AnnualTrader::whereHas(
                'licenses',
                function (Builder $query) {
                    $query->where('payment_status', 'PAID');
                }
            )->count(),

            'unpaid_annual_registrations' => AnnualTrader::whereHas(
                'licenses',
                function (Builder $query) {
                    $query->where('payment_status', 'UNPAID');
                }
            )->count(),
        ];
    }

    /**
     * Apply global trader search.
     *
     * Trader identity fields are searched on traders.
     * Business and location fields are searched on trader_licenses.
     *
     * A trader is returned when any of their licenses matches
     * the searched business name, license number, or location.
     */
    private function applySearch(Builder $query, array $filters): void
    {
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search === '') {
            return;
        }

        $term = "%{$search}%";

        $query->where(function (Builder $builder) use ($term) {
            // Trader-level fields.
            $builder
                ->where('tin', 'ILIKE', $term)
                ->orWhere('owner_name', 'ILIKE', $term)
                ->orWhere('phone_number', 'ILIKE', $term)

                // License-level fields.
                ->orWhereHas(
                    'licenses',
                    function (Builder $licenseQuery) use ($term) {
                        $licenseQuery->where(
                            function (Builder $licenseBuilder) use ($term) {
                                $licenseBuilder
                                    ->where('license_number', 'ILIKE', $term)
                                    ->orWhere('business_name', 'ILIKE', $term)
                                    ->orWhere('city', 'ILIKE', $term)
                                    ->orWhere('subcity', 'ILIKE', $term)
                                    ->orWhere('wereda', 'ILIKE', $term);
                            }
                        );
                    }
                );
        });
    }

    /**
     * Apply minimum and maximum license count filters.
     *
     * Counts actual trader license records.
     */
    private function applyLicenseCountFilters(
        Builder $query,
        array $filters
    ): void {
        if (
            isset($filters['min_license_count']) &&
            $filters['min_license_count'] !== ''
        ) {
            $query->has(
                'licenses',
                '>=',
                (int) $filters['min_license_count']
            );
        }

        if (
            isset($filters['max_license_count']) &&
            $filters['max_license_count'] !== ''
        ) {
            $query->has(
                'licenses',
                '<=',
                (int) $filters['max_license_count']
            );
        }
    }

    /**
     * Apply annual period and license payment filters.
     *
     * Payment status belongs to annual_trader_licenses,
     * not annual_traders.
     */
    private function applyAnnualFilters(
        Builder $query,
        array $filters
    ): void {
        $hasAnnualFilter =
            !empty($filters['annual_period_id']) ||
            !empty($filters['payment_status']);

        if (!$hasAnnualFilter) {
            return;
        }

        $query->whereHas(
            'annualTraders',
            function (Builder $annualTraderQuery) use ($filters) {
                if (!empty($filters['annual_period_id'])) {
                    $annualTraderQuery->where(
                        'annual_period_id',
                        $filters['annual_period_id']
                    );
                }

                if (!empty($filters['payment_status'])) {
                    $annualTraderQuery->whereHas(
                        'licenses',
                        function (Builder $licenseQuery) use ($filters) {
                            $licenseQuery->where(
                                'payment_status',
                                $filters['payment_status']
                            );
                        }
                    );
                }
            }
        );
    }
}
