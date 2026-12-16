<?php

use App\Http\Middleware\EnsureBusiness;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSupportAgent;
use App\Http\Middleware\ResolveBusiness;
use App\Http\Middleware\ThrottlePerRoute;
use App\Http\Middleware\WidgetCors;
use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Bearer-token (Sanctum) auth for private channels; the default would use the web session guard.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['auth:sanctum']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'business' => ResolveBusiness::class,
            'business.required' => EnsureBusiness::class,
            'role' => EnsureRole::class,
            'support.agent' => EnsureSupportAgent::class,
            'throttle' => ThrottlePerRoute::class,
        ]);
        // There is no "login" route here: API callers get a 401 (rendered below), anyone else goes to the app's sign-in page.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : rtrim((string) config('services.frontend_url'), '/').'/signin');
        $middleware->validateCsrfTokens(except: ['api/*']);
        $middleware->prepend(WidgetCors::class); // before the app's own CORS rules, which allow only our two sites
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error($e->getMessage(), 422, ['errors' => $e->errors()]);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('Unauthenticated.', 401);
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                $message = $e->getPrevious() instanceof ModelNotFoundException ? 'Record not found.' : 'Endpoint not found.';

                return ApiResponse::error($message, 404);
            }
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error($e->getMessage() ?: 'Request failed.', $e->getStatusCode());
            }
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') && ! config('app.debug')) {
                return ApiResponse::error('Something went wrong. Please try again.', 500);
            }
        });
    })->create();
