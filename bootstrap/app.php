<?php

use App\Helpers\ResponseHelper;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxiesRaw = trim((string) env('TRUSTED_PROXIES', ''));
        $trustedProxies = $trustedProxiesRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $trustedProxiesRaw))));

        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO |
                Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        $middleware->api(prepend: [
            \App\Http\Middleware\RecordAuditLog::class,
        ]);
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\RecordAuditLog::class,
        );
        $middleware->alias([
            'project.member' => \App\Http\Middleware\EnsureProjectMembership::class,
            'mfa.enrolled' => \App\Http\Middleware\EnsureMfaEnrolled::class,
            'active.user' => \App\Http\Middleware\EnsureUserIsActive::class,
            'password.changed' => \App\Http\Middleware\EnsurePasswordChanged::class,
            'feature' => \App\Http\Middleware\EnsureFeatureEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            if ($e instanceof ValidationException) {
                return null;
            }

            if ($e instanceof AuthenticationException) {
                return ResponseHelper::jsonResponse(false, 'Unauthenticated.', null, 401);
            }

            if ($e instanceof AuthorizationException) {
                return ResponseHelper::jsonResponse(false, 'You do not have permission to perform this action.', null, 403);
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return ResponseHelper::jsonResponse(false, 'Resource not found.', null, 404);
            }

            if ($e instanceof MethodNotAllowedHttpException) {
                return ResponseHelper::jsonResponse(false, 'Method not allowed.', null, 405);
            }

            if ($e instanceof TooManyRequestsHttpException) {
                $headers = $e->getHeaders();
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));

                return ResponseHelper::jsonResponse(
                    false,
                    'Too many requests. Please try again later.',
                    ['retry_after' => $retryAfter],
                    429
                )->withHeaders($headers);
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                if ($status >= 500) {
                    return ResponseHelper::serverError($e);
                }

                $isDebug = (bool) config('app.debug');
                $defaultMessages = [
                    400 => 'Bad request.',
                    401 => 'Unauthenticated.',
                    403 => 'You do not have permission to perform this action.',
                    404 => 'Resource not found.',
                    405 => 'Method not allowed.',
                    409 => 'Conflict.',
                    422 => 'The given data was invalid.',
                    423 => 'Resource is temporarily locked.',
                    429 => 'Too many requests. Please try again later.',
                ];

                // Never leak internal exception messages on 404 or when APP_DEBUG=false
                $rawMessage = trim((string) $e->getMessage());
                $message = ($isDebug && $rawMessage !== '' && $status !== 404)
                    ? $rawMessage
                    : ($defaultMessages[$status] ?? 'Request could not be processed.');

                return ResponseHelper::jsonResponse(false, $message, null, $status)
                    ->withHeaders($e->getHeaders());
            }

            return ResponseHelper::serverError($e);
        });
    })->create();
