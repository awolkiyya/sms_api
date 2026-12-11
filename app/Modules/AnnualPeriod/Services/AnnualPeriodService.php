<?php

namespace App\Modules\AnnualPeriod\Services;

use App\Models\AnnualPeriod;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnualPeriodService
{
    /**
     * List annual periods with filters and pagination.
     */
    public function paginate(array $filters = []): LengthAwarePaginator
    {
        $query = AnnualPeriod::query()
            ->withCount([
                'annualTraders',
                'activeAnnualTraders',
                'paidAnnualTraders',
                'unpaidAnnualTraders',
            ]);

        // Search by annual period name or year.
        if (!empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('name', 'ILIKE', "%{$search}%")
                    ->orWhereRaw(
                        'CAST(year AS TEXT) ILIKE ?',
                        ["%{$search}%"]
                    );
            });
        }

        // Filter by status.
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Filter by year.
        if (!empty($filters['year'])) {
            $query->where('year', $filters['year']);
        }

        // Validate sorting column.
        $allowedSorts = [
            'name',
            'year',
            'start_date',
            'end_date',
            'status',
            'created_at',
        ];

        $sortBy = $filters['sort_by'] ?? 'year';

        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'year';
        }

        // Validate sorting direction.
        $sortDirection = strtolower(
            $filters['sort_direction'] ?? 'desc'
        );

        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = 'desc';
        }

        // Validate pagination size.
        $perPage = min(
            max((int) ($filters['per_page'] ?? 10), 1),
            100
        );

        return $query
            ->orderBy($sortBy, $sortDirection)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Get summary statistics for all annual periods.
     *
     * These values are independent of listing filters and pagination.
     */
    public function summary(): array
    {
        $counts = AnnualPeriod::query()
            ->selectRaw('
                COUNT(*) AS total_periods,
                COUNT(*) FILTER (WHERE status = ?) AS draft_periods,
                COUNT(*) FILTER (WHERE status = ?) AS active_periods,
                COUNT(*) FILTER (WHERE status = ?) AS closed_periods,
                COUNT(*) FILTER (WHERE status = ?) AS archived_periods
            ', [
                'DRAFT',
                'ACTIVE',
                'CLOSED',
                'ARCHIVED',
            ])
            ->first();

        return [
            'total_periods' => (int) $counts->total_periods,
            'draft_periods' => (int) $counts->draft_periods,
            'active_periods' => (int) $counts->active_periods,
            'closed_periods' => (int) $counts->closed_periods,
            'archived_periods' => (int) $counts->archived_periods,
        ];
    }

    /**
     * Find an annual period with trader statistics.
     */
    public function find(string $id): AnnualPeriod
    {
        return AnnualPeriod::query()
            ->withCount([
                'annualTraders',
                'activeAnnualTraders',
                'paidAnnualTraders',
                'unpaidAnnualTraders',
            ])
            ->findOrFail($id);
    }

    /**
     * Create a new annual period.
     *
     * New periods always start as DRAFT.
     */
    public function create(array $data): AnnualPeriod
    {
        $this->validateDateRange($data);

        return AnnualPeriod::create([
            ...$data,
            'status' => 'DRAFT',
        ]);
    }

    /**
     * Update a draft annual period.
     */
    public function update(
        AnnualPeriod $annualPeriod,
        array $data
    ): AnnualPeriod {
        return DB::transaction(function () use ($annualPeriod, $data) {
            $period = AnnualPeriod::query()
                ->lockForUpdate()
                ->findOrFail($annualPeriod->id);

            if ($period->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only draft annual periods can be updated.',
                    ],
                ]);
            }

            // Validate the complete date range, including unchanged dates.
            $this->validateDateRange([
                'start_date' => $data['start_date'] ?? $period->start_date,
                'end_date' => $data['end_date'] ?? $period->end_date,
            ]);

            $period->update($data);

            return $period->refresh();
        });
    }

    /**
     * Activate a draft annual period.
     *
     * Only one annual period can be active at a time.
     */
    public function activate(AnnualPeriod $annualPeriod): AnnualPeriod
    {
        return DB::transaction(function () use ($annualPeriod) {
            $period = AnnualPeriod::query()
                ->lockForUpdate()
                ->findOrFail($annualPeriod->id);

            if ($period->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only draft annual periods can be activated.',
                    ],
                ]);
            }

            // Check whether another annual period is already active.
            $activePeriod = AnnualPeriod::query()
                ->where('status', 'ACTIVE')
                ->lockForUpdate()
                ->first();

            if ($activePeriod) {
                throw ValidationException::withMessages([
                    'status' => [
                        "The annual period {$activePeriod->year} is already active. Close it before activating another period.",
                    ],
                ]);
            }

            $period->update([
                'status' => 'ACTIVE',
            ]);

            return $period->refresh();
        });
    }

    /**
     * Close an active annual period.
     *
     * Closing is allowed only after the payment deadline.
     */
    public function close(AnnualPeriod $annualPeriod): AnnualPeriod
    {
        return DB::transaction(function () use ($annualPeriod) {
            $period = AnnualPeriod::query()
                ->lockForUpdate()
                ->findOrFail($annualPeriod->id);

            if ($period->status !== 'ACTIVE') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only active annual periods can be closed.',
                    ],
                ]);
            }

            if (today()->lte($period->end_date)) {
                throw ValidationException::withMessages([
                    'end_date' => [
                        'An annual period cannot be closed before its payment deadline has passed.',
                    ],
                ]);
            }

            $period->update([
                'status' => 'CLOSED',
            ]);

            return $period->refresh();
        });
    }

    /**
     * Archive a closed annual period.
     */
    public function archive(AnnualPeriod $annualPeriod): AnnualPeriod
    {
        return DB::transaction(function () use ($annualPeriod) {
            $period = AnnualPeriod::query()
                ->lockForUpdate()
                ->findOrFail($annualPeriod->id);

            if ($period->status !== 'CLOSED') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Only closed annual periods can be archived.',
                    ],
                ]);
            }

            $period->update([
                'status' => 'ARCHIVED',
            ]);

            return $period->refresh();
        });
    }

    /**
     * Validate the start and end dates.
     */
    private function validateDateRange(array $data): void
    {
        $startDate = $data['start_date'] ?? null;
        $endDate = $data['end_date'] ?? null;

        if (!$startDate || !$endDate) {
            return;
        }

        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => [
                    'The payment deadline must be on or after the start date.',
                ],
            ]);
        }
    }
}
