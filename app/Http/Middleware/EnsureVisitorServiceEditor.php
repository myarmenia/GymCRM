<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureVisitorServiceEditor
{
    public function handle(Request $request, Closure $next, string $area = 'sales'): Response
    {
        $user = $request->user();

        if (config('permission.teams')) {
            $access = app(\App\Services\Access\VisitorServiceAccessService::class);
            $access->authorize($user, $access->action($request->route()->getActionMethod()));
            return $next($request);
        }

        $allowed = $area === 'view'
            ? $user?->hasAnyRole(['super_admin', 'sales_manager', 'manager'])
            : ($area === 'catalog'
            ? $user?->hasAnyRole(['super_admin', 'sales_manager'])
            : ($user?->hasAnyRole(['sales_manager', 'manager']) && ! $user->hasRole('super_admin')));

        abort_unless($allowed, 403);

        return $next($request);
    }
}
