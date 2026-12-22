<?php

use App\Http\Middleware\CheckGymAccess;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureGymSubscriptionIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MyGuest;
use App\Http\Middleware\IsolatePermissionContext;
use App\Http\Middleware\SetGymPermissionContext;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        channels: __DIR__.'/../routes/channels.php',
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(IsolatePermissionContext::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, SetGymPermissionContext::class);
        $middleware->redirectGuestsTo(
            fn (Request $request) => '/'.($request->route('locale') ?? config('app.locale')).'/login',
        );

        $middleware->web(append: [
            SetLocale::class,
            EnsureUserIsActive::class,
            EnsureGymSubscriptionIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'my_guest' => MyGuest::class,
            'setLocale' => SetLocale::class,
            'check.gym' => CheckGymAccess::class,
            'gym.permissions' => SetGymPermissionContext::class,
            'mobile.person' => \App\Http\Middleware\EnsureMobilePerson::class,

        ]);
        $middleware->validateCsrfTokens(except: [
            'http://127.0.0.1:8000/*',
            'http://localhost:8000/*',
            env('APP_URL').'/*',

        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
