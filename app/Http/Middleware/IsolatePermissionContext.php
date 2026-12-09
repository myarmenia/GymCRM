<?php

namespace App\Http\Middleware;

use App\Services\Access\GymPermissionContext;
use Closure;
use Illuminate\Http\Request;

class IsolatePermissionContext
{
    public function __construct(private readonly GymPermissionContext $context) {}

    public function handle(Request $request, Closure $next): mixed
    {
        return $this->context->isolated(fn () => $next($request));
    }
}
