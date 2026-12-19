<?php

namespace App\Modules\Import\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ImportUpload;
use App\Modules\Import\Requests\CompleteImportUploadRequest;
use App\Modules\Import\Requests\CreateImportUploadRequest;
use App\Modules\Import\Requests\UploadImportChunkRequest;
use App\Modules\Import\Resources\ImportUploadResource;
use App\Modules\Import\Services\ImportUploadService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ImportUploadController extends Controller
{
    public function __construct(
        protected ImportUploadService $uploadService
    ) {
    }

    /**
     * Create a new chunked import upload.
     *
     * POST /api/v1/imports/uploads
     */
    public function store(
        CreateImportUploadRequest $request
    ): JsonResponse {
        $upload = $this->uploadService->create(
            $request->validated(),
            $request->user()
        );

        $upload->load([
            'chunks',
            'importBatch',
        ]);

        return ApiResponse::created(
            new ImportUploadResource($upload),
            'Import upload initialized successfully.'
        );
    }

    /**
     * Upload one file chunk.
     *
     * POST /api/v1/imports/uploads/{uploadId}/chunks/{chunkIndex}
     */
    public function uploadChunk(
        UploadImportChunkRequest $request,
        string $uploadId,
        int $chunkIndex
    ): JsonResponse {
        $upload = $this->uploadService->uploadChunk(
            $uploadId,
            $chunkIndex,
            $request->file('chunk'),
            $request->user()
        );

        $upload->load([
            'chunks',
            'importBatch',
        ]);

        return ApiResponse::success(
            new ImportUploadResource($upload),
            'Import file chunk uploaded successfully.'
        );
    }

    /**
     * Get upload information and chunk progress.
     *
     * GET /api/v1/imports/uploads/{uploadId}
     */
    public function show(
        string $uploadId
    ): JsonResponse {
        $user = request()->user();

        $upload = ImportUpload::query()
            ->with([
                'chunks',
                'importBatch',
            ])
            ->whereKey($uploadId)
            ->where('uploaded_by', $user->getAuthIdentifier())
            ->firstOrFail();

        return ApiResponse::success(
            new ImportUploadResource($upload),
            'Import upload retrieved successfully.'
        );
    }

    /**
     * Complete the upload and dispatch file assembly.
     *
     * POST /api/v1/imports/uploads/{uploadId}/complete
     */
    public function complete(
        CompleteImportUploadRequest $request,
        string $uploadId
    ): JsonResponse {
        $upload = $this->uploadService->complete(
            $uploadId,
            $request->user(),
            $request->validated('checksum')
        );

        $upload->load([
            'chunks',
            'importBatch',
        ]);

        return ApiResponse::success(
            new ImportUploadResource($upload),
            'Import upload completed. File assembly and import processing will continue automatically.'
        );
    }

    /**
     * Cancel an upload that has not started assembly.
     *
     * DELETE /api/v1/imports/uploads/{uploadId}
     */
    public function destroy(
        Request $request,
        string $uploadId
    ): JsonResponse {
        $upload = $this->uploadService->cancel(
            $uploadId,
            $request->user()
        );

        $upload->load([
            'chunks',
            'importBatch',
        ]);

        return ApiResponse::success(
            new ImportUploadResource($upload),
            'Import upload cancelled successfully.'
        );
    }
}
