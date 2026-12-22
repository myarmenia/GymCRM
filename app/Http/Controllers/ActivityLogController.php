<?php

namespace App\Http\Controllers;

use App\Support\ListPagination;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Access\GymPermissionContext;
use App\Services\Access\SectionAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ActivityLogController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->authorizedUser($request);

        $logs = $this->visibleLogs($user)
            ->with(['user', 'loggable'])
            ->latest()
            ->paginate(ListPagination::size())
            ->withQueryString()
            ->through(fn (ActivityLog $log) => $this->formatLog($log));

        return ListPagination::render('Logs/Index', [
            'logs' => $logs,
        ], 'logs');
    }

    public function show(Request $request, string $locale, ActivityLog $log): Response
    {
        $user = $this->authorizedUser($request);

        abort_unless(
            $this->visibleLogs($user)->whereKey($log->getKey())->exists(),
            404,
        );

        $log->load(['user', 'loggable']);

        return Inertia::render('Logs/Show', [
            'log' => $this->formatLogDetail($log),
        ]);
    }

    protected function authorizedUser(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();

        if (config('permission.teams')) {
            return app(GymPermissionContext::class)->forUser($user, function (User $current): User {
                abort_unless(app(SectionAccessService::class)->allows('audit', $current), 403,
                    'You are not allowed to view activity logs.');

                return $current;
            });
        }

        abort_unless(
            $user?->hasAnyRole(['owner', 'admin', 'super_admin', 'founder']),
            403,
            'You are not allowed to view activity logs.',
        );

        return $user;
    }

    protected function visibleLogs(User $user): Builder
    {
        $owner = config('permission.teams')
            ? app(GymPermissionContext::class)->isPlatformOwner($user) : $user->hasRole('owner');

        return ActivityLog::query()
            ->when(
                ! $owner,
                function (Builder $query) use ($user): void {
                    if (! $user->gym_id) {
                        $query->whereRaw('1 = 0');

                        return;
                    }

                    $ownerIds = User::withTrashed()
                        ->select('users.id')
                        ->withStoredRoleNames(['owner']);

                    $query->where('gym_id', $user->gym_id)
                        ->where(fn (Builder $visible) => $visible
                            ->whereNull('user_id')
                            ->orWhereNotIn('user_id', $ownerIds))
                        ->where(fn (Builder $visible) => $visible
                            ->whereNull('meta->actor_is_owner')
                            ->orWhere('meta->actor_is_owner', false));
                },
            );
    }

    protected function formatLog(ActivityLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'subject' => $this->subjectLabel($log),
            'description' => $log->message,
            'user' => $this->userLabel($log),
            'created_at' => $log->created_at?->format('Y-m-d H:i'),
        ];
    }

    protected function formatLogDetail(ActivityLog $log): array
    {
        [$oldValues, $newValues] = $this->extractValues($log);

        return [
            ...$this->formatLog($log),
            'title' => "Log #{$log->id}",
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ];
    }

    protected function extractValues(ActivityLog $log): array
    {
        $oldValues = [];
        $newValues = [];

        foreach ($log->changes ?? [] as $change) {
            $field = $change['field'] ?? null;

            if (! $field) {
                continue;
            }

            if (array_key_exists('old', $change)) {
                $oldValues[$field] = $change['old'];
            }

            if (array_key_exists('new', $change)) {
                $newValues[$field] = $change['new'];
            }
        }

        if (isset($log->meta['snapshot'])) {
            $newValues = $log->meta['snapshot'];
        }

        if (! empty($log->meta['old_snapshot'])) {
            $oldValues = $log->meta['old_snapshot'];
        }

        return [$oldValues, $newValues];
    }

    protected function subjectLabel(ActivityLog $log): string
    {
        $modelName = class_basename($log->loggable_type);
        $subject = $log->loggable;

        if (! $subject) {
            return "{$modelName} #{$log->loggable_id}";
        }

        if (isset($subject->name)) {
            $name = trim($subject->name.' '.($subject->surname ?? ''));

            return "{$modelName} #{$subject->id} - {$name}";
        }

        $label = $subject->number
            ?? $subject->title
            ?? $subject->slug
            ?? $subject->id;

        return "{$modelName} #{$label}";
    }

    protected function userLabel(ActivityLog $log): ?string
    {
        if (! $log->user) {
            return null;
        }

        return trim($log->user->name.' '.($log->user->surname ?? ''));
    }
}
