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

        $allowed = $area === 'catalog'
            ? $user?->hasAnyRole(['super_admin', 'sales_manager'])
            : ($user?->hasAnyRole(['sales_manager', 'manager']) && ! $user->hasRole('super_admin'));

        abort_unless($allowed, 403);

        return $next($request);
    }
}
