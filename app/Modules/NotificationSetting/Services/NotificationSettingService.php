<?php

namespace App\Modules\NotificationSetting\Services;

use App\Models\SmsNotificationSetting;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class NotificationSettingService
{
    public function paginate(array $filters = []): LengthAwarePaginator
    {
        $query = SmsNotificationSetting::query();

        $this->applyFilters($query, $filters);

        $sortBy = $filters['sort_by'] ?? 'sort_order';
        $sortDirection = $filters['sort_direction'] ?? 'asc';

        $allowedSortColumns = [
            'name',
            'notification_type',
            'timing_type',
            'days_offset',
            'is_enabled',
            'sort_order',
            'created_at',
        ];

        if (!in_array($sortBy, $allowedSortColumns, true)) {
            $sortBy = 'sort_order';
        }

        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = 'asc';
        }

        $perPage = min(
            max((int) ($filters['per_page'] ?? 10), 1),
            100
        );

        return $query
            ->orderBy($sortBy, $sortDirection)
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function find(int $id): SmsNotificationSetting
    {
        return SmsNotificationSetting::query()->findOrFail($id);
    }

    public function create(array $data): SmsNotificationSetting
    {
        return DB::transaction(function () use ($data) {
            $data['notification_times'] = array_values(
                $data['notification_times']
            );

            return SmsNotificationSetting::query()->create($data);
        });
    }

    public function update(
        SmsNotificationSetting $setting,
        array $data
    ): SmsNotificationSetting {
        return DB::transaction(function () use ($setting, $data) {
            $setting = SmsNotificationSetting::query()
                ->lockForUpdate()
                ->findOrFail($setting->id);

            if (array_key_exists('notification_times', $data)) {
                $data['notification_times'] = array_values(
                    $data['notification_times']
                );
            }

            $setting->update($data);

            return $setting->refresh();
        });
    }

    public function delete(SmsNotificationSetting $setting): void
    {
        DB::transaction(function () use ($setting) {
            $setting = SmsNotificationSetting::query()
                ->lockForUpdate()
                ->findOrFail($setting->id);

            $setting->delete();
        });
    }

    private function applyFilters(
        Builder $query,
        array $filters
    ): void {
        if (!empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('name', 'ILIKE', "%{$search}%")
                    ->orWhere(
                        'notification_type',
                        'ILIKE',
                        "%{$search}%"
                    );
            });
        }

        if (!empty($filters['notification_type'])) {
            $query->where(
                'notification_type',
                $filters['notification_type']
            );
        }

        if (!empty($filters['timing_type'])) {
            $query->where(
                'timing_type',
                $filters['timing_type']
            );
        }

        if (array_key_exists('is_enabled', $filters)) {
            $query->where(
                'is_enabled',
                filter_var(
                    $filters['is_enabled'],
                    FILTER_VALIDATE_BOOLEAN
                )
            );
        }
    }
}
