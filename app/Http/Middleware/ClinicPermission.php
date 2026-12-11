<?php

namespace App\Http\Middleware;

use App\Services\ClinicAccessResolver;
use App\Support\ControlledResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ClinicPermission
{
    public function __construct(
        private readonly ClinicAccessResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return ControlledResponse::error($request, 403, 'OPERATION_NOT_AUTHORIZED');
        }

        foreach ($permissions as $permissionGroup) {
            foreach (explode('|', $permissionGroup) as $permission) {
                $permission = trim($permission);

                if ($permission !== '' && $this->resolver->allows($user, $permission)) {
                    return $next($request);
                }
            }
        }

        return ControlledResponse::error($request, 403, 'OPERATION_NOT_AUTHORIZED');
    }
}
