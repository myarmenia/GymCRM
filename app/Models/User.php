<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Traits\BelongsToGym;
use App\Traits\FilterTrait;
use App\Traits\HasUuidAndVersion;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToGym, FilterTrait, HasFactory, HasRoles, HasUuidAndVersion, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    // protected $fillable = [
    //     'name',
    //     'email',
    //     'password',
    // ];

    public const MEMBERSHIP_SELLER_ROLES = ['sales_manager', 'manager'];

    protected $guarded = [];

    protected array $filterConfig = [
        'name' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'surname' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'phone' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'email' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'role' => [
            'callback' => 'filterRole',
        ],
        'created_at_from' => [
            'column' => 'created_at',
            'method' => 'whereDate',
            'operator' => '>=',
        ],
        'created_at_to' => [
            'column' => 'created_at',
            'method' => 'whereDate',
            'operator' => '<=',
        ],
    ];

    protected function filterRole(Builder $query, mixed $value): void
    {
        $query->whereHas('roles', function (Builder $q) use ($value) {
            $q->where('name', $value);
        });
    }

    public function scopeWithTrainerRole(Builder $query): Builder
    {
        return $query->withStoredRoleNames(['trainer']);
    }

    /** Entity lookup only: callers retain their actor authorization and gym filters. */
    public function scopeWithStoredRoleNames(Builder $query, array $names, bool $exclude = false): Builder
    {
        if (! config('permission.teams')) {
            $method = $exclude ? 'whereDoesntHave' : 'whereHas';

            return $query->{$method}('roles', fn (Builder $roles) => $roles
                ->whereIn('name', $names)->where('guard_name', 'web'));
        }
        $tables = config('permission.table_names');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $teamKey = config('permission.column_names.team_foreign_key', 'team_id');
        $id = $query->getModel()->qualifyColumn($query->getModel()->getKeyName());
        $gym = $query->getModel()->qualifyColumn('gym_id');

        return $query->whereExists(function (\Illuminate\Database\Query\Builder $roles) use ($tables, $roleKey, $modelKey, $teamKey, $names, $id, $gym): void {
            $roles->selectRaw('1')->from($tables['model_has_roles'].' as stored_assignment')
                ->join($tables['roles'].' as stored_role', 'stored_role.id', '=', 'stored_assignment.'.$roleKey)
                ->leftJoin('gyms as stored_gym', 'stored_gym.id', '=', $gym)
                ->whereColumn('stored_assignment.'.$modelKey, $id)->where('stored_assignment.model_type', $this->getMorphClass())
                ->where('stored_role.guard_name', 'web')->whereIn('stored_role.name', $names)
                ->where(function (\Illuminate\Database\Query\Builder $scope) use ($teamKey, $gym): void {
                    $scope->where(fn ($owner) => $owner->where('stored_role.name', 'owner')
                        ->whereNull('stored_role.'.$teamKey)->whereNull('stored_assignment.'.$teamKey))
                        ->orWhere(fn ($local) => $local->where('stored_role.name', '!=', 'owner')
                            ->whereNotNull('stored_gym.id')->whereNull('stored_gym.deleted_at')
                            ->whereColumn('stored_role.'.$teamKey, $gym)->whereColumn('stored_assignment.'.$teamKey, $gym));
                });
        }, 'and', $exclude);
    }

    public function scopeWithoutStoredRoleNames(Builder $query, array $names): Builder
    {
        return $query->withStoredRoleNames($names, true);
    }

    /** Checks the target employee's stored role, independently of the viewer's team. */
    public function hasStoredRoleName(string $name): bool
    {
        return config('permission.teams')
            ? $this->exists && $this->newQuery()->whereKey($this->getKey())->withStoredRoleNames([$name])->exists()
            : $this->hasRole($name, 'web');
    }


    public function documents()
    {
        return $this->morphMany(Document::class, 'owner');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'version',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }

    public function canAssignMembershipSellers(): bool
    {
        return config('permission.teams')
            ? app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($this)['plans']
            : $this->hasAnyRole(['owner', 'admin', 'founder', 'super_admin']);
    }

    public function hasMembershipSellerRole(): bool
    {
        return $this->hasStoredRoleName('sales_manager') || $this->hasStoredRoleName('manager');
    }

    public function scopeMembershipSellers(Builder $query, ?int $gymId): Builder
    {
        return $query->withMembershipSellerRole()
            ->where('gym_id', $gymId)
            ->whereNotNull('gym_id')
            ->whereNotNull('uuid');
    }

    public function scopeWithMembershipSellerRole(Builder $query): Builder
    {
        return $query->withStoredRoleNames(self::MEMBERSHIP_SELLER_ROLES);
    }

    public function hasOnlyRole(string $role): bool
    {
        return $this->hasRole($role) && $this->roles()->count() === 1;
    }

    public function gym()
    {
        return $this->belongsTo(Gym::class, 'gym_id');
    }

    public function entryPermissions()
    {
        return $this->morphMany(EntryPermission::class, 'relation');
    }

    // Օժանդակ մեթոդ՝ ստուգելու, արդյոք user-ն ունի կոնկրետ entry code
    public function hasEntryCode(EntryCode $entryCode): bool
    {
        return $this->entryPermissions()
            ->where('entry_code_id', $entryCode->id)
            ->where('status', 1)
            ->exists();
    }

    public function faceId()
    {
        return $this->entryPermissions()
            ->whereHas('entryCode', function ($q) {
                $q->where('type', 'face_id');
            });
    }

    public function rfIds()
    {
        return $this->entryPermissions()
            ->whereHas('entryCode', function ($q) {
                $q->where('type', 'rfid');
            });
    }

    public function attendanceSheets()
    {
        return $this->morphMany(AttendanceSheet::class, 'relation');
    }

    public function membershipSales()
    {
        return $this->hasMany(MembershipSale::class);
    }

    public function soldPersonMemberships()
    {
        return $this->hasMany(PersonMembership::class);
    }

    public function trainedPersonMemberships()
    {
        return $this->hasMany(PersonMembership::class, 'trainer_id');
    }

    public function trainerFreezes()
    {
        return $this->hasMany(TrainerFreeze::class, 'trainer_id');
    }

    public function trainerCommissions()
    {
        return $this->hasMany(TrainerCommission::class, 'trainer_id');
    }

    public function trainerMonthlySalaries()
    {
        return $this->hasMany(TrainerMonthlySalary::class, 'trainer_id');
    }

    public function salespersonCommissions()
    {
        return $this->hasMany(SalespersonCommission::class, 'salesperson_id');
    }

    public function salaryPayouts()
    {
        return $this->hasMany(SalaryPayout::class, 'payee_id');
    }

    public function processedSalaryPayouts()
    {
        return $this->hasMany(SalaryPayout::class, 'paid_by');
    }

    public function sentNotifications()
    {
        return $this->hasMany(Notification::class, 'sender_id');
    }

    public function receivedNotifications()
    {
        return $this->hasMany(Notification::class, 'recipient_id');
    }

    public function createdOwnerSales()
    {
        return $this->hasMany(OwnerSale::class, 'created_by');
    }

    public function createdReminders()
    {
        return $this->hasMany(Reminder::class, 'created_by');
    }

    public function reminders()
    {
        return $this->belongsToMany(Reminder::class, 'reminder_recipients')
            ->using(ReminderRecipient::class)
            ->withPivot(['status', 'sent_at', 'error_message', 'uuid', 'version'])
            ->withTimestamps();
    }

    public function getEntryCodesAttribute()
    {
        return $this->entryPermissions()
            ->where('status', 1)
            ->with('entryCode')
            ->get()
            ->pluck('entryCode')
            ->filter();
    }

    // public function trainerSchedule()
    // {
    //
    //    return $this->hasOne(TrainerSchedule::class, 'user_id');
    //
    // }

    public function trainerSchedules()
    {
        return $this->hasMany(TrainerSchedule::class, 'user_id');
    }

    public function scheduleNames()
    {
        return $this->belongsToMany(
            ScheduleName::class,
            'trainer_schedules',
            'user_id',
            'schedule_name_id'
        )->wherePivotNull('deleted_at');
    }
}
