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
     * Paginate traders with optional search and annual filters.
     *
     * Uses cursor pagination to efficiently navigate
     * large trader datasets.
     */
    public function paginate(array $filters = []): CursorPaginator
    {
        $query = Trader::query();

        $this->applySearch($query, $filters);

        $this->applyAnnualFilters($query, $filters);

        $allowedSortColumns = [
            'tin',
            'business_name',
            'owner_name',
            'phone_number',
            'city',
            'subcity',
            'wereda',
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

        // Deterministic ordering for cursor pagination.
        $query->orderBy($sortBy, $sortDirection);

        // Add a unique secondary column to ensure stable pagination.
        if ($sortBy !== 'id') {
            $query->orderBy('id', $sortDirection);
        }

        // Preserve filters in generated pagination URLs.
        return $query
            ->cursorPaginate($perPage)
            ->appends(Arr::except($filters, ['cursor']));
    }

    /**
     * Retrieve a trader with complete annual history.
     */
    public function find(string $id): Trader
    {
        return Trader::query()
            ->with([
                'annualTraders' => function ($query) {
                    $query->with('annualPeriod')
                        ->orderByDesc('created_at');
                },
            ])
            ->withCount('annualTraders')
            ->findOrFail($id);
    }

    /**
     * Global trader summary, independent of listing filters.
     */
    public function summary(): array
    {
        return [
            'total_traders' => Trader::count(),

            'total_annual_registrations' => AnnualTrader::count(),

            'active_annual_registrations' => AnnualTrader::where(
                'registration_status',
                'ACTIVE'
            )->count(),

            'paid_annual_registrations' => AnnualTrader::where(
                'registration_status',
                'ACTIVE'
            )->where(
                'payment_status',
                'PAID'
            )->count(),

            'unpaid_annual_registrations' => AnnualTrader::where(
                'registration_status',
                'ACTIVE'
            )->where(
                'payment_status',
                'UNPAID'
            )->count(),
        ];
    }

    /**
     * Apply global trader search.
     *
     * Searches across:
     * - TIN
     * - Business name
     * - Owner name
     * - Phone number
     * - City
     * - Subcity
     * - Wereda
     */
    private function applySearch(Builder $query, array $filters): void
    {
        $search = trim($filters['search'] ?? '');

        if ($search === '') {
            return;
        }

        $query->where(function (Builder $builder) use ($search) {
            $builder
                ->where('tin', 'ILIKE', "%{$search}%")
                ->orWhere('business_name', 'ILIKE', "%{$search}%")
                ->orWhere('owner_name', 'ILIKE', "%{$search}%")
                ->orWhere('phone_number', 'ILIKE', "%{$search}%")
                ->orWhere('city', 'ILIKE', "%{$search}%")
                ->orWhere('subcity', 'ILIKE', "%{$search}%")
                ->orWhere('wereda', 'ILIKE', "%{$search}%");
        });
    }

    /**
     * Apply annual registration and payment filters.
     */
    private function applyAnnualFilters(
        Builder $query,
        array $filters
    ): void {
        $hasAnnualFilter =
            !empty($filters['annual_period_id']) ||
            !empty($filters['payment_status']) ||
            !empty($filters['registration_status']);

        if (!$hasAnnualFilter) {
            return;
        }

        $query->whereHas(
            'annualTraders',
            function (Builder $builder) use ($filters) {

                if (!empty($filters['annual_period_id'])) {
                    $builder->where(
                        'annual_period_id',
                        $filters['annual_period_id']
                    );
                }

                if (!empty($filters['payment_status'])) {
                    $builder->where(
                        'payment_status',
                        $filters['payment_status']
                    );
                }

                if (!empty($filters['registration_status'])) {
                    $builder->where(
                        'registration_status',
                        $filters['registration_status']
                    );
                }
            }
        );
    }
}
