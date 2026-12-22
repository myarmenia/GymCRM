<?php

use App\Models\User;
use App\Services\Access\GymPermissionContext;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    // Mobile Person IDs and employee IDs belong to separate identity spaces.
    return $user instanceof User && $user->exists
        && $user->getConnection()->getName() === DB::getDefaultConnection()
        && (int) $user->id === (int) $id
        && User::query()->whereKey($user->id)->where('active', true)->exists();
});


Broadcast::channel('adminEntryCodes.{clientId}', function ($user, $clientId) {
    return (int) $user?->client->id === (int) $clientId;
});

//==========================
Broadcast::channel('turnstile.{clientId}', function ($user, $clientId) {
    if (config('permission.teams')) {
        if (! $user instanceof User) {
            return false;
        }

        // Broadcast auth is a separate request outside the gym-scoped CRM routes.
        return app(GymPermissionContext::class)->forUser($user, fn (User $current): bool =>
            $current->hasRole('manager', 'web') && (int) $current->gym_id === (int) $clientId
        );
    }

    $isManager = method_exists($user, 'hasRole') && $user->hasRole('manager');

    if (!$isManager && isset($user->role_name)) {
        $isManager = $user->role_name === 'manager';
    }

    if (!$isManager && isset($user->role)) {
        $role = $user->role;
        $isManager = is_object($role)
            ? ($role->name ?? null) === 'manager'
            : $role === 'manager';
    }

    if (!$isManager) {
        return false;
    }

    return (int) $user->gym_id === (int) $clientId;
});
//==========================
