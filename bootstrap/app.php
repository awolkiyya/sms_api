<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\LogAuthenticationRequest;
use App\Modules\Auth\Exceptions\AccountLockedException;
use App\Services\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))

    /*
    |--------------------------------------------------------------------------
    | Routing
    |--------------------------------------------------------------------------
    */

    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    /*
    |--------------------------------------------------------------------------
    | Middleware
    |--------------------------------------------------------------------------
    */

    ->withMiddleware(function (Middleware $middleware): void {

        /*
        |--------------------------------------------------------------------------
        | API Request ID
        |--------------------------------------------------------------------------
        |
        | Attach a unique request ID to API requests.
        | This ID can be used to correlate application logs and API responses.
        |
        */

        $middleware->api(prepend: [
            AssignRequestId::class,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Sanctum Stateful API
        |--------------------------------------------------------------------------
        |
        | Enables cookie-based SPA authentication.
        |
        | Required for Laravel session authentication with a Next.js frontend.
        |
        */

        $middleware->statefulApi();

        /*
        |--------------------------------------------------------------------------
        | Cookie Encryption
        |--------------------------------------------------------------------------
        |
        | The role cookie is intentionally excluded from encryption because
        | Next.js middleware needs to read it.
        |
        | IMPORTANT:
        | This cookie is only for frontend navigation and UI decisions.
        | Never use it as an authorization mechanism.
        |
        */

        $middleware->encryptCookies(except: [
            'role',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Middleware Aliases
        |--------------------------------------------------------------------------
        */

        $middleware->alias([

            /*
            |--------------------------------------------------------------------------
            | Application Middleware
            |--------------------------------------------------------------------------
            */

            'log.auth' => LogAuthenticationRequest::class,

            /*
            |--------------------------------------------------------------------------
            | Spatie Permission Middleware
            |--------------------------------------------------------------------------
            |
            | Example:
            | ->middleware('permission:users.view')
            |
            */

            'permission' => PermissionMiddleware::class,

            /*
            |--------------------------------------------------------------------------
            | Spatie Role Middleware
            |--------------------------------------------------------------------------
            |
            | Example:
            | ->middleware('role:SYSTEM_ADMIN')
            |
            */

            'role' => RoleMiddleware::class,

            /*
            |--------------------------------------------------------------------------
            | Spatie Role OR Permission Middleware
            |--------------------------------------------------------------------------
            |
            | Example:
            | ->middleware('role_or_permission:SYSTEM_ADMIN|users.view')
            |
            */

            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })

    /*
    |--------------------------------------------------------------------------
    | Exception Handling
    |--------------------------------------------------------------------------
    */

    ->withExceptions(function (Exceptions $exceptions): void {

        /*
        |--------------------------------------------------------------------------
        | API Request Detection
        |--------------------------------------------------------------------------
        |
        | API requests must always receive JSON responses, even when the
        | client does not explicitly send an Accept: application/json header.
        |
        | Normal web requests retain Laravel's standard HTML error handling.
        |
        */

        $isApiRequest = static function (Request $request): bool {
            return $request->is('api/*')
                || $request->expectsJson();
        };

        /*
        |--------------------------------------------------------------------------
        | Default JSON Rendering
        |--------------------------------------------------------------------------
        |
        | Ensure Laravel treats API requests as JSON requests.
        |
        */

        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, \Throwable $exception): bool =>
                $isApiRequest($request)
        );

        /*
        |--------------------------------------------------------------------------
        | Validation Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 422
        |
        */

        $exceptions->render(
            function (
                ValidationException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::validation(
                    $exception->errors(),
                    'The given data was invalid'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Account Locked Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 423
        |
        | This is a security/business condition rather than a server error.
        |
        */

        $exceptions->render(
            function (
                AccountLockedException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::error(
                    $exception->getMessage(),
                    [
                        'remaining_seconds' => $exception->remainingSeconds,
                        'locked_until' => $exception->lockedUntil?->toIso8601String(),
                    ],
                    423,
                    'ACCOUNT_LOCKED'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Authentication Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 401
        |
        */

        $exceptions->render(
            function (
                AuthenticationException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::unauthorized(
                    'Authentication required'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Authorization Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 403
        |
        */

        $exceptions->render(
            function (
                AuthorizationException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::forbidden(
                    'You do not have permission to perform this action'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Model Not Found Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 404
        |
        */

        $exceptions->render(
            function (
                ModelNotFoundException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::notFound(
                    'The requested resource was not found'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Route Not Found Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 404
        |
        */

        $exceptions->render(
            function (
                NotFoundHttpException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::notFound(
                    'The requested endpoint does not exist'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Method Not Allowed Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 405
        |
        */

        $exceptions->render(
            function (
                MethodNotAllowedHttpException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::error(
                    'This HTTP method is not supported for this endpoint',
                    null,
                    405,
                    'METHOD_NOT_ALLOWED'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Too Many Requests Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 429
        |
        */

        $exceptions->render(
            function (
                TooManyRequestsHttpException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                return ApiResponse::tooManyRequests(
                    'Too many requests, please slow down',
                    $exception->getHeaders()['Retry-After'] ?? null
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Database Exception
        |--------------------------------------------------------------------------
        |
        | HTTP 500
        |
        | Never expose SQL queries, database structure, table names,
        | credentials, or internal database errors to API clients.
        |
        */

        $exceptions->render(
            function (
                QueryException $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                report($exception);

                return ApiResponse::serverError(
                    'A database error occurred. Please try again later.'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Generic HTTP Exception
        |--------------------------------------------------------------------------
        |
        | Handles remaining HTTP exceptions.
        |
        | Do not expose internal exception messages to API clients.
        |
        */

        $exceptions->render(
            function (
                HttpExceptionInterface $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                $statusCode = $exception->getStatusCode();

                $message = match ($statusCode) {
                    400 => 'The request could not be processed',
                    401 => 'Authentication required',
                    403 => 'You do not have permission to perform this action',
                    404 => 'The requested resource was not found',
                    405 => 'This HTTP method is not supported for this endpoint',
                    408 => 'The request timed out',
                    409 => 'The request conflicts with the current resource state',
                    419 => 'Your session has expired. Please refresh and try again',
                    422 => 'The given data was invalid',
                    429 => 'Too many requests, please slow down',
                    503 => 'The service is temporarily unavailable',
                    default => 'An error occurred while processing your request',
                };

                if ($statusCode >= 500) {
                    report($exception);

                    return ApiResponse::serverError(
                        $statusCode === 503
                            ? 'The service is temporarily unavailable'
                            : 'Something went wrong on our end. Please try again later.'
                    );
                }

                return ApiResponse::error(
                    $message,
                    null,
                    $statusCode,
                    'HTTP_ERROR'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Final Safety Net
        |--------------------------------------------------------------------------
        |
        | Handles unexpected exceptions that have not been handled above.
        |
        | Full exception details are reported internally.
        | API clients receive only a safe generic message.
        |
        */

        $exceptions->render(
            function (
                \Throwable $exception,
                Request $request
            ) use ($isApiRequest) {

                if (! $isApiRequest($request)) {
                    return null;
                }

                report($exception);

                return ApiResponse::serverError(
                    'Something went wrong on our end. Please try again later.'
                );
            }
        );
    })

    ->create();
