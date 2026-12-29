<?php

namespace App\Services\Access;

use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Each app observes its own committed publication epoch; no remote cache deletion. */
class GymRolePublicationCache
{
    public function refresh(): void
    {
        if (! config('permission.teams')) {
            return;
        }
        $db = DB::connection();
        $key = config('permission.cache.key');
        if ($db->getSchemaBuilder()->hasTable('gym_role_publications')) {
            $revisions = $db->table('gym_role_publications')->orderBy('uuid')->get(['uuid', 'version', 'fingerprint'])->toArray();
            if ($revisions !== []) {
                // Permission cache contains local IDs. Two databases must never share an epoch key.
                $identity = array_intersect_key($db->getConfig(), array_flip(['driver', 'host', 'port', 'unix_socket', 'database', 'prefix']));
                $key .= ':published:'.hash('sha256', json_encode([$db->getName(), $identity, $revisions], JSON_THROW_ON_ERROR));
            }
        }
        $registrar = app(PermissionRegistrar::class);
        if ($registrar->cacheKey !== $key) {
            $registrar->clearPermissionsCollection();
            $registrar->cacheKey = $key;
        }
    }
}
