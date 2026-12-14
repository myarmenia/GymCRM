<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Access\GymPermissionContext;
use Closure;
use Illuminate\Http\Request;

/** Prepared alias for reviewed authenticated routes, not a global team rollout. */
class SetGymPermissionContext
{
    public function __construct(private readonly GymPermissionContext $context) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->context->teamsEnabled()) {
            return $next($request);
        }
        // Invalid/migrating identities must always be able to end their session.
        if ($request->routeIs('logout')) {
            return $next($request);
        }
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $this->context->forUser($actor, function (User $current) use ($actor, $request, $next) {
            // Preserve guard/token identity while updating stale gym/status attributes.
            $actor->setRawAttributes($current->getAttributes(), true)->unsetRelations();

            return $next($request);
        });
    }
}
