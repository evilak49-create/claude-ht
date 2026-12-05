<?php

use App\Http\Middleware\AuthenticateMember;
use App\Http\Middleware\IdempotentMemberRequest;
use App\Services\BusinessRule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'member' => AuthenticateMember::class,
            'member.idempotent' => IdempotentMemberRequest::class,
        ]);
        $middleware->trimStrings(except: [
            fn (Request $request) => $request->is('api/v1/rentals/applications'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (BusinessRule $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'data' => $exception->data,
                ], 409);
            }
        });
    })->create();
