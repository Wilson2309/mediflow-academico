<?php

use App\Http\Middleware\ClinicPermission;
use App\Http\Middleware\EnsureActiveClinic;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToGroup('web', [
            SecurityHeaders::class,
            EnsureActiveUser::class,
            EnsureMfaVerified::class,
        ]);

        $middleware->prependToPriorityList(
            before: [EnsureMfaVerified::class, SubstituteBindings::class],
            prepend: EnsureActiveUser::class,
        );
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsureMfaVerified::class,
        );

        $middleware->alias([
            'active_clinic' => EnsureActiveClinic::class,
            'clinic_permission' => ClinicPermission::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->respond(function (Response $response, \Throwable $exception, Request $request): Response {
            return SecurityHeaders::apply($response, $request);
        });

        $exceptions->render(function (InvalidSignatureException $exception, Request $request) {
            if (! $request->routeIs('verification.verify')) {
                return null;
            }

            $user = $request->user();
            $state = $user === null
                ? 'guest'
                : ($user->hasVerifiedEmail() ? 'verified' : 'unverified');
            $continueUrl = $state === 'verified'
                ? ($user->hasRole('super_admin', 'web')
                    ? route('profile.edit')
                    : route('dashboard'))
                : null;

            return response()
                ->view('auth.invalid-verification-link', [
                    'state' => $state,
                    'continueUrl' => $continueUrl,
                ], 403)
                ->withHeaders([
                    'Cache-Control' => 'no-store, private, max-age=0',
                    'Pragma' => 'no-cache',
                    'Referrer-Policy' => 'no-referrer',
                    'X-Robots-Tag' => 'noindex, nofollow, noarchive',
                ]);
        });
    })->create();
