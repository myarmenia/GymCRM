# Permission context boundaries

This stage adds explicit gym/platform context, model-cache cleanup and request/queue/console isolation in both applications. **`permission.teams` remains false, assignments are not migrated, and no business route uses the new permission enforcement.** The draft editor and existing corrected role guards retain their behavior. No migration or environment flag is added.

## Explicit context API

`GymPermissionContext` is a shared singleton with callback-based scopes:

- `forUser($actor, $callback)` re-reads a persisted, active local user, resolves platform owner or the assigned existing gym, and passes a fresh user plus an owner boolean to the callback. Submitted/query/route gym IDs never select this actor scope. In team mode, existing scoped assignments are validated before entering: global fallback, foreign/inconsistent/null role contexts, scoped/API owners and mixed owner/gym assignments require migration review and receive 403.
- `gymUuid($uuid, $callback, ...$users)` maps a trusted shared gym UUID to the current database's local gym. Missing/deleted/ambiguous gyms are denied. This is the intended primitive for already-authorized background work; it does not authorize an actor to operate on that gym.
- `gym($localGym, $callback, ...$users)` and `platform($callback, ...$users)` are explicit low-level query contexts, not grants or delegation checks. In team mode, user/gym model identities must carry the explicit current connection name. Models with no pinned connection, foreign connection models and unsaved/deleted records cannot be used to infer local identity.
- `isolated($callback)` starts an execution boundary without inheriting unmanaged ambient permission scope. A managed outer callback is restored after nested execution; a dirty ID left outside the API is discarded.

Callbacks restore their previous context in `finally`, including errors. A changed default database connection prevents restoration of an ID belonging to the previous database. This does not automatically switch database connections or make arbitrary database changes inside a callback safe: select connections explicitly outside a boundary, then resolve UUIDs locally. A callback is synchronous; streaming/deferred/async work must open its own explicit boundary when it actually executes.

The actual Spatie registrar mode must match configuration; a hot configuration flip in a reused process is rejected. Restart/reload processes through the normal deployment workflow instead of changing mode mid-request/job. In legacy mode explicit gym scopes do not enable Spatie team filtering.

## Models and owner

On entry/exit the service clears `roles`, `permissions` and Spatie's per-model wildcard permission index for participating user instances. Nested scopes also invalidate the registered outer models, so an inner gym cannot leave a cached grant in the parent. A WeakMap avoids retaining otherwise discarded user models. Models supplied to `forUser` and its fresh callback user are registered automatically. Pass other reused user models to low-level callbacks or fetch them fresh; arbitrary unregistered model objects are not globally tracked. Global permission cache storage is not deleted on every context change.

The owner check reads a freshly active user's **global web owner role and global pivot**, independently of ambient team selection. Platform owner callbacks run with NULL team ID. Founder remains a gym role. This does not create owner accounts or transform scoped owner data into platform authority. Owner accounts with extra unmigrated/gym assignments still need an explicit cutover decision.

`AccessService` now performs its checks inside `forUser`, preserving the existing catalog/module/dependency ceiling, assigned-gym restrictions and known-owner behavior. It still has no business endpoint callers. Direct permission reads are filtered by Spatie's selected pivot scope; a permission under another gym is not borrowed from ambient state. Platform permissions still require the global owner.

## HTTP integration

`IsolatePermissionContext` is installed as an outer global middleware. It clears unmanaged state before handling and cleans/restores managed nesting after handling, including redirects/errors/guest requests. It does not resolve authentication or select a gym itself, so it can run before sessions and on health/API routes.

`gym.permissions` is a **prepared, opt-in alias**, currently attached to no application business routes. In team mode it resolves fresh authenticated user context before route binding and Spatie role/permission middleware. It refreshes the original guard user's raw attributes/relations, preserving the guard/token object while preventing stale gym/status attributes from disagreeing with the selected context. URL/body gym IDs cannot override the assigned gym. In legacy mode it leaves existing authorization behavior unchanged.

Do not attach the alias globally or enable team mode before assignment conversion, all role/pivot writers and the selected business routes are reviewed together. Login/logout and account recovery need their existing behavior; public APIs/background identities are not assumed to be gym employees. Streamed/deferred callbacks must explicitly re-enter context. Tests use dedicated routes to verify the adapter; existing product routes were not switched.

## Queue and console integration

`PermissionContextServiceProvider` brackets real queued execution using `JobProcessing` and **`JobAttempted`**, emitted in `finally` by the installed Laravel Worker and SyncQueue. This covers successful, released and failed attempts, including inline jobs dispatched during another scope. Failed/exception/processed notifications do not independently pop the same boundary twice. Worker-loop/stopping and application-termination hooks reset abandoned state. Job handlers needing a gym must still explicitly resolve their authorized UUID; the provider does not infer it from arbitrary job properties or mutate payloads.

Production Laravel's `CommandStarting`/`CommandFinished` bridge brackets Artisan execution, including exceptions and nested `Artisan::call`. Tests explicitly enable the same Symfony bridge because Laravel disables it in unit tests. Direct `$command->handle()` / `$this->call()` paths do not necessarily emit application command events; wrap those calls in `isolated` and use explicit scopes when needed. Existing raw sync handlers keep their transport semantics; no SEV worker or handler is copied to SPITAK.

This isolates permission-team state and registered model caches; it does not manage authentication/session identities. Jobs must carry/validate their intended actor and record scope instead of treating ambient `Auth::user()` as authorization. The implementation targets this application's current sequential request/worker execution, not concurrently interleaved coroutine scopes in a shared registrar.

## Verification and next stage

`sh tests/run-access-baseline.sh` covers real scoped role/direct grants, module checks, founder/global owner, stale/moved/revoked actors, malformed scopes, wrong connections, nested/exception model caches, wildcard cache, HTTP priority/binding/input tampering, sequential requests, real SyncQueue, a database Worker and Artisan success/failure nesting. Tests run without network access and with SQLite in memory.

`sh tests/run-role-copy-mysql.sh` extends the disposable role-copy rehearsal with real Spatie checks under MySQL 8.4. Its fixture-only converted assignments exercise gym-scoped permissions, global owner, parent restoration and dirty-state cleanup. No application database is migrated; the no-network tmpfs server and temporary socket are removed afterward. This is functional verification, not production concurrency/load or complete cutover verification.

Next: implement/rehearse employee/direct-grant conversion and scoped transport/publication, reconcile both databases, then attach context and permission checks to a reviewed first module. Context isolation alone is not activation.
