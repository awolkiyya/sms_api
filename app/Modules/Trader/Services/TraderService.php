<?php

namespace App\Modules\Trader\Services;

use App\Models\AnnualTrader;
use App\Models\Trader;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class TraderService
{
    /**
     * Paginate traders with optional filters.
     */
    public function paginate(array $filters = []): LengthAwarePaginator
    {
        $query = Trader::query()
            ->withCount('annualTraders');

        $this->applySearch($query, $filters);

        $this->applyAnnualFilters($query, $filters);

        $sortBy = $filters['sort_by'] ?? 'created_at';

        $sortDirection = $filters['sort_direction'] ?? 'desc';

        $allowedSortColumns = [
            'tin',
            'business_name',
            'owner_name',
            'phone_number',
            'last_imported_at',
            'created_at',
        ];

        if (!in_array($sortBy, $allowedSortColumns, true)) {
            $sortBy = 'created_at';
        }

        $query->orderBy($sortBy, $sortDirection);

        $perPage = min(
            max((int) ($filters['per_page'] ?? 10), 1),
            100
        );

        return $query->paginate($perPage);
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
     * Apply trader search.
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
                ->orWhere('phone_number', 'ILIKE', "%{$search}%");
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

        $query->whereHas('annualTraders', function (Builder $builder) use ($filters) {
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
        });
    }
}
