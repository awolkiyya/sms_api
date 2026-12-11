<?php

namespace App\Console\Commands;

use App\Modules\Sms\Services\GenerateSmsCampaignService;
use App\Modules\Sms\Services\SmsNotificationSchedulerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScheduleSmsCampaignsCommand extends Command
{
    /**
     * Artisan command signature.
     */
    protected $signature = 'sms:schedule-campaigns';

    /**
     * Command description.
     */
    protected $description = 'Generate SMS campaigns for due notification schedules.';

    public function __construct(
        protected SmsNotificationSchedulerService $schedulerService,
        protected GenerateSmsCampaignService $campaignGenerator
    ) {
        parent::__construct();
    }

    /**
     * Execute the command.
     */
    public function handle(): int
    {
        $this->info('Checking due SMS notification schedules...');

        try {
            $notifications = $this->schedulerService
                ->getDueNotifications();

            if ($notifications->isEmpty()) {
                $this->info('No due SMS notifications found.');

                return self::SUCCESS;
            }

            $generated = 0;
            $skipped = 0;
            $failed = 0;

            foreach ($notifications as $notification) {
                try {
                    $created = $this->campaignGenerator
                        ->generate($notification);

                    if ($created) {
                        $generated++;

                        $this->line(
                            sprintf(
                                'Campaign generated: %s | Period: %s | Date: %s',
                                $notification['notification_type'],
                                $notification['annual_period']->name,
                                $notification['scheduled_date']
                            )
                        );
                    } else {
                        $skipped++;
                    }
                } catch (Throwable $exception) {
                    $failed++;

                    Log::error(
                        'Failed to generate scheduled SMS campaign.',
                        [
                            'annual_period_id' => $notification['annual_period']->id,
                            'notification_type' => $notification['notification_type'],
                            'scheduled_date' => $notification['scheduled_date'],
                            'setting_id' => $notification['setting']->id,
                            'exception' => $exception->getMessage(),
                        ]
                    );

                    $this->error(
                        sprintf(
                            'Failed: %s | Period: %s | %s',
                            $notification['notification_type'],
                            $notification['annual_period']->name,
                            $exception->getMessage()
                        )
                    );
                }
            }

            $this->newLine();

            $this->table(
                ['Result', 'Count'],
                [
                    ['Generated', $generated],
                    ['Skipped', $skipped],
                    ['Failed', $failed],
                ]
            );

            Log::info('SMS campaign scheduling completed.', [
                'generated' => $generated,
                'skipped' => $skipped,
                'failed' => $failed,
            ]);

            return $failed > 0
                ? self::FAILURE
                : self::SUCCESS;
        } catch (Throwable $exception) {
            Log::critical(
                'SMS campaign scheduling command failed.',
                [
                    'exception' => $exception->getMessage(),
                ]
            );

            $this->error(
                'SMS campaign scheduling failed: ' .
                $exception->getMessage()
            );

            return self::FAILURE;
        }
    }
}
