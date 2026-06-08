<?php

use App\Exceptions\DomainException;
use App\Http\Middleware\EnsureIdempotency;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'idempotency' => EnsureIdempotency::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One JSON error envelope for the whole API: {"error": {"code": "...", "message": "..."}}.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            [$code, $status, $extra] = match (true) {
                $e instanceof DomainException => [$e->errorCode(), $e->statusCode(), []],
                $e instanceof ValidationException => ['VALIDATION_ERROR', 422, ['details' => $e->errors()]],
                $e instanceof AuthenticationException => ['UNAUTHENTICATED', 401, []],
                $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => ['UNAUTHORIZED_WALLET', 403, []],
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => ['NOT_FOUND', 404, []],
                default => [null, null, []],
            };

            if ($code === null) {
                return null; // fall back to the framework's default rendering
            }

            $message = $e instanceof DomainException || $e instanceof HttpExceptionInterface
                ? $e->getMessage()
                : match ($code) {
                    'VALIDATION_ERROR' => 'The given data was invalid.',
                    'UNAUTHENTICATED' => 'Authentication is required.',
                    'UNAUTHORIZED_WALLET' => 'You are not allowed to access this resource.',
                    'NOT_FOUND' => 'Resource not found.',
                    default => 'Request could not be processed.',
                };

            return response()->json(['error' => array_merge(['code' => $code, 'message' => $message], $extra)], $status);
        });
    })->create();
