<?php

namespace App\Repositories\Users;

use App\Helpers\MyHelper;
use App\Interfaces\Users\UserInterface;
use App\Models\User;
use App\Repositories\BaseRepository;
use App\Services\Users\ScopedStaffReader;
use Illuminate\Support\Facades\DB;

class UserRepository extends BaseRepository implements UserInterface
{
    public function __construct(User $model)
    {
        parent::__construct($model);
    }

    public function paginateForUser($user, int $perPage = 10, array $filters = [])
    {
        if (config('permission.teams')) {
            abort_unless($this->model->getConnection()->getName() === DB::getDefaultConnection(), 403);

            return app(ScopedStaffReader::class)->paginate($user, $perPage, $this->normalizeFilters($filters));
        }
        $relations = ['roles'];

        if ($user->hasRole('owner')) {
            $relations[] = 'gym:id,name';
        }

        return $this->query()
            ->with($relations)
            ->when(! $user->hasRole('owner'), function ($q) {
                $q->currentGym();
            })
            ->filter($this->normalizeFilters($filters))
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    protected function normalizeFilters(array $filters): array
    {
        unset($filters['page'], $filters['per_page']);

        if (! empty($filters['date_from'])) {
            $filters['created_at_from'] = $filters['date_from'];
        }

        if (! empty($filters['date_to'])) {
            $filters['created_at_to'] = $filters['date_to'];
        }

        unset($filters['date_field'], $filters['date_from'], $filters['date_to']);

        return $filters;
    }

    public function getCleanersWithCleaningsCount($gymId)
    {
        $status = null;

        return $this->query()
            ->with('roles')
            ->withCount([
                'cleanings as cleanings_count' => function ($query) use ($status) {

                    if ($status !== null) {
                        $query->where('status', $status);
                    }
                },
            ])
            ->where('gym_id', $gymId)
            ->withStoredRoleNames(['cleaner'])
            ->get();
    }

    public function getTrainersWithSchedulesByGymId()
    {
        $gymId = MyHelper::find_auth_user_client();

        return $this->query()
            ->where('gym_id', $gymId)
            ->withTrainerRole()
            ->with([
                'scheduleNames:id,name',
            ])
            ->select([
                'id',
                'gym_id',
                'name',
                'surname',
            ])
            ->get();
    }
}
