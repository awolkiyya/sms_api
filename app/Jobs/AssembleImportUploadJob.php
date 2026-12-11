<?php

namespace App\Jobs;

use App\Models\ImportUpload;
use App\Modules\Import\Services\ImportAssemblyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class AssembleImportUploadJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $uploadId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent simultaneous assembly of the same upload.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-assembly:{$this->uploadId}"
            ))
                ->dontRelease()
                ->expireAfter(3700),
        ];
    }

    /**
     * Execute assembly or recover validation dispatch.
     */
    public function handle(
        ImportAssemblyService $assemblyService
    ): void {
        $upload = ImportUpload::query()
            ->find($this->uploadId);

        if (!$upload) {
            return;
        }

        /*
         * COMPLETED is also accepted because assembly may have
         * completed successfully while validation dispatch failed.
         *
         * ImportAssemblyService handles the recovery safely.
         */
        if (!in_array(
            $upload->status,
            ['ASSEMBLING', 'COMPLETED'],
            true
        )) {
            return;
        }

        $assemblyService->assemble($this->uploadId);
    }

    /**
     * Handle a permanently failed job.
     */
    public function failed(?Throwable $exception): void
    {
        ImportUpload::query()
            ->whereKey($this->uploadId)
            ->where('status', 'ASSEMBLING')
            ->update([
                'status' => 'FAILED',
                'error_message' => $exception
                    ? mb_substr($exception->getMessage(), 0, 5000)
                    : 'Import file assembly failed.',
            ]);
    }
}
