<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Throwable;

/**
 * ApiResponse
 *
 * A single, predictable JSON envelope for every endpoint,
 * built for both web and mobile clients.
 *
 * Supports:
 * - Standard JSON responses.
 * - Length-aware pagination.
 * - Cursor pagination.
 * - API Resources and Resource Collections.
 * - Optional summary metadata.
 * - Consistent success and error responses.
 * - Request ID tracking.
 * - Debug-only exception details.
 */
class ApiResponse
{
    /**
     * Default API version.
     */
    protected static function version(): string
    {
        return config('api.version', 'v1');
    }

    /**
     * Reuse the current request ID or generate a new UUID.
     */
    protected static function requestId(): string
    {
        return request()->attributes->get('request_id')
            ?? request()->header('X-Request-Id')
            ?? (string) Str::uuid();
    }

    /**
     * Build common response metadata.
     */
    protected static function baseMeta(array $extra = []): array
    {
        return array_merge([
            'timestamp' => now()->toIso8601String(),
            'request_id' => static::requestId(),
            'version' => static::version(),
        ], $extra);
    }

    /**
     * Normalize response data and automatically extract
     * pagination metadata from Resource Collections.
     *
     * Supports:
     * - LengthAwarePaginator
     * - CursorPaginator
     * - JsonResource
     */
    protected static function normalizeData(
        mixed $data,
        array &$meta
    ): mixed {

        if ($data instanceof ResourceCollection) {

            $paginator = $data->resource;

            /**
             * Traditional offset pagination.
             */
            if ($paginator instanceof LengthAwarePaginator) {

                $meta['pagination'] = [
                    'type' => 'offset',
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'has_more' => $paginator->hasMorePages(),
                ];

                return $data;
            }

            /**
             * Cursor pagination.
             *
             * Suitable for large datasets where OFFSET queries
             * become expensive.
             */
            if ($paginator instanceof CursorPaginator) {

                $meta['pagination'] = [
                    'type' => 'cursor',
                    'per_page' => $paginator->perPage(),

                    'next_cursor' => $paginator
                        ->nextCursor()
                        ?->encode(),

                    'prev_cursor' => $paginator
                        ->previousCursor()
                        ?->encode(),

                    'next_page_url' => $paginator->nextPageUrl(),

                    'prev_page_url' => $paginator->previousPageUrl(),

                    'has_more' => $paginator->hasMorePages(),
                ];

                return $data;
            }
        }

        /**
         * Resolve individual API Resources.
         */
        if ($data instanceof JsonResource) {
            return $data->resolve(request());
        }

        return $data;
    }

    /**
     * Shared response envelope builder.
     */
    protected static function respond(
        bool $success,
        string $message,
        mixed $data = null,
        mixed $errors = null,
        int $status = 200,
        array $meta = [],
        ?string $errorCode = null,
        mixed $summary = null
    ): JsonResponse {

        /**
         * Normalize data and extract pagination metadata.
         */
        $data = static::normalizeData($data, $meta);

        /**
         * Attach optional summary.
         */
        if ($summary !== null) {
            $meta['summary'] = $summary;
        }

        /**
         * Build response payload.
         */
        $payload = [
            'success' => $success,
            'message' => $message,
            'data' => $data,
            'errors' => $errors,
            'meta' => static::baseMeta($meta),
        ];

        /**
         * Attach machine-readable error code.
         */
        if ($errorCode !== null) {
            $payload['error_code'] = $errorCode;
        }

        return response()
            ->json($payload, $status)
            ->header('X-Request-Id', static::requestId());
    }

    /* -------------------------------------------------------------
     |  2xx — SUCCESS RESPONSES
     | -------------------------------------------------------------
     */

    /**
     * Standard successful response.
     */
    public static function success(
        mixed $data = null,
        string $message = 'Success',
        array $meta = [],
        int $status = 200,
        mixed $summary = null
    ): JsonResponse {

        return static::respond(
            true,
            $message,
            $data,
            null,
            $status,
            $meta,
            null,
            $summary
        );
    }

    /**
     * Resource created successfully.
     */
    public static function created(
        mixed $data = null,
        string $message = 'Resource created successfully',
        array $meta = [],
        ?string $summary = null
    ): JsonResponse {

        return static::respond(
            true,
            $message,
            $data,
            null,
            201,
            $meta,
            null,
            $summary
        );
    }

    /**
     * Resource updated successfully.
     */
    public static function updated(
        mixed $data = null,
        string $message = 'Resource updated successfully',
        array $meta = [],
        ?string $summary = null
    ): JsonResponse {

        return static::respond(
            true,
            $message,
            $data,
            null,
            200,
            $meta,
            null,
            $summary
        );
    }

    /**
     * Resource deleted successfully.
     *
     * HTTP 204 must not contain a response body.
     */
    public static function deleted(
        string $message = 'Resource deleted successfully'
    ): JsonResponse {

        return response()->json(null, 204);
    }

    /* -------------------------------------------------------------
     |  4xx / 5xx — ERROR RESPONSES
     | -------------------------------------------------------------
     */

    /**
     * Generic error response.
     */
    public static function error(
        string $message = 'An error occurred',
        mixed $errors = null,
        int $status = 400,
        string $errorCode = 'ERROR',
        ?string $summary = null
    ): JsonResponse {

        return static::respond(
            false,
            $message,
            null,
            $errors,
            $status,
            [],
            $errorCode,
            $summary
        );
    }

    /**
     * Validation error.
     */
    public static function validation(
        mixed $errors,
        string $message = 'The given data was invalid'
    ): JsonResponse {

        return static::error(
            $message,
            $errors,
            422,
            'VALIDATION_ERROR'
        );
    }

    /**
     * Unauthorized response.
     */
    public static function unauthorized(
        string $message = 'Authentication required'
    ): JsonResponse {

        return static::error(
            $message,
            null,
            401,
            'UNAUTHORIZED'
        );
    }

    /**
     * Forbidden response.
     */
    public static function forbidden(
        string $message = 'You do not have permission to perform this action'
    ): JsonResponse {

        return static::error(
            $message,
            null,
            403,
            'FORBIDDEN'
        );
    }

    /**
     * Resource not found.
     */
    public static function notFound(
        string $message = 'Resource not found'
    ): JsonResponse {

        return static::error(
            $message,
            null,
            404,
            'NOT_FOUND'
        );
    }

    /**
     * Conflict response.
     */
    public static function conflict(
        string $message = 'Resource conflict',
        mixed $errors = null
    ): JsonResponse {

        return static::error(
            $message,
            $errors,
            409,
            'CONFLICT'
        );
    }

    /**
     * Rate-limited response.
     */
    public static function tooManyRequests(
        string $message = 'Too many requests, please slow down',
        ?int $retryAfterSeconds = null
    ): JsonResponse {

        $response = static::error(
            $message,
            null,
            429,
            'RATE_LIMITED'
        );

        if ($retryAfterSeconds !== null) {
            $response->header(
                'Retry-After',
                (string) $retryAfterSeconds
            );
        }

        return $response;
    }

    /**
     * Internal server error.
     *
     * Exception details are only exposed when APP_DEBUG=true.
     */
    public static function serverError(
        string $message = 'Something went wrong on our end. Please try again later.',
        ?Throwable $exception = null
    ): JsonResponse {

        $errors = null;

        if ($exception && config('app.debug')) {

            $errors = [
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => collect($exception->getTrace())
                    ->take(10)
                    ->toArray(),
            ];
        }

        return static::error(
            $message,
            $errors,
            500,
            'SERVER_ERROR'
        );
    }
}
