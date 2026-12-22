<?php

namespace App\Models;

use App\Services\MembershipSales\ContactNotePhone;
use App\Traits\FilterTrait;
use App\Traits\HasUuidAndVersion;
use App\Traits\ReleasesEntryCodesOnDelete;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Person extends Authenticatable
{
    use FilterTrait, HasApiTokens, HasFactory, ReleasesEntryCodesOnDelete, SoftDeletes;
    use HasUuidAndVersion;

    protected $guarded = [];

    protected $table = 'people';

    protected ?int $gymContextId = null;

    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = $value === null || trim($value) === ''
            ? null : ContactNotePhone::canonical($value);
    }

    public function forGym(int $gymId): static
    {
        $this->gymContextId = $gymId;

        return $this;
    }

    public function gymLink(int $gymId): ?GymPerson
    {
        return GymPerson::on($this->getConnectionName())->where('person_id', $this->id)->where('gym_id', $gymId)->first();
    }

    private function contextLink(): ?GymPerson
    {
        $gymId = $this->gymContextId ?? (auth()->user() instanceof User ? auth()->user()->gym_id : null);
        if (! $gymId) {
            return null;
        }
        if ($this->relationLoaded('gyms')) {
            $gym = $this->getRelation('gyms')->firstWhere('id', $gymId);
            if ($gym) {
                return $gym->pivot;
            }
        }

        return $this->gymLink((int) $gymId);
    }

    public function getGymRegisteredAtAttribute(): mixed
    {
        return $this->contextLink()?->created_at ?? $this->created_at;
    }

    protected $appends = ['gym_registered_at'];

    public function getTypeAttribute($value): ?string
    {
        return $this->contextLink()?->type ?? $value;
    }

    public function getIsBlockedAttribute($value): bool
    {
        return $this->contextLink()?->is_blocked ?? (bool) $value;
    }

    public function promoteForGym(int $gymId): void
    {
        $link = $this->gymLink($gymId);
        abort_unless($link, 422);
        $link->update(['type' => 'visitor']);
        $this->unsetRelation('gyms');
    }

    protected function casts(): array
    {
        return [
            'is_blocked' => 'boolean',
        ];
    }

    protected function versionIgnoredAttributes(): array
    {
        return ['image', 'mobile_deleted', 'fcm_token'];
    }

    protected $hidden = [
        'password',
        'fcm_token',
    ];

    protected array $filterConfig = [
        'name' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'surname' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'full_name' => [
            'callback' => 'filterFullName',
        ],
        'phone' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'email' => [
            'method' => 'where',
            'operator' => 'like',
        ],
        'entry_code' => [
            'callback' => 'filterEntryCode',
        ],
        'type' => [
            'method' => 'where',
        ],
        'birth_date_from' => [
            'column' => 'birth_date',
            'method' => 'whereDate',
            'operator' => '>=',
        ],
        'birth_date_to' => [
            'column' => 'birth_date',
            'method' => 'whereDate',
            'operator' => '<=',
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

    protected function filterFullName(Builder $query, mixed $value): void
    {
        $terms = preg_split('/\s+/', trim((string) $value)) ?: [];

        $query->where(function (Builder $q) use ($value, $terms) {
            $q->where('name', 'like', "%{$value}%")
                ->orWhere('surname', 'like', "%{$value}%");

            foreach ($terms as $term) {
                $q->orWhere('name', 'like', "%{$term}%")
                    ->orWhere('surname', 'like', "%{$term}%");
            }
        });
    }

    protected function filterEntryCode(Builder $query, mixed $value): void
    {
        $query->whereHas('entryPermissions', function (Builder $permissionQuery) use ($value) {
            $permissionQuery
                ->where('status', true)
                ->whereHas('entryCode', function (Builder $entryCodeQuery) use ($value) {
                    $entryCodeQuery->where('token', 'like', "%{$value}%")
                        ->when(config('permission.teams') && ! auth()->user()?->hasRole('owner'),
                            fn ($q) => $q->where('gym_id', auth()->user()?->gym_id));
                });
        });
    }

    public function entryPermissions()
    {
        return $this->morphMany(EntryPermission::class, 'relation');
    }

    public function attendance_sheets(): HasMany
    {
        return $this->hasMany(AttendanceSheet::class, 'people_id');
    }

    public function attendanceSheets()
    {
        return $this->morphMany(AttendanceSheet::class, 'relation');
    }

    public function memberships()
    {
        return $this->hasMany(PersonMembership::class);
    }

    public function biometric()
    {
        return $this->hasOne(PersonBiometric::class);
    }

    public function membershipSales()
    {
        return $this->hasMany(MembershipSale::class);
    }

    public function reminders()
    {
        return $this->hasMany(Reminder::class, 'about_id');
    }

    public function activeMemberships()
    {
        return $this->hasMany(PersonMembership::class)
            ->whereIn('status', ['waiting', 'active', 'trainer_frozen']);
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner');
    }

    public function gyms()
    {
        return $this->belongsToMany(Gym::class, 'gym_person')
            ->using(GymPerson::class)->withTimestamps()
            ->withPivot(['id', 'uuid', 'version', 'type', 'is_blocked', 'blocked_by', 'blocked_at', 'deleted_at', 'created_at', 'updated_at'])
            ->wherePivotNull('deleted_at');

    }

    public function activityLogs(): MorphMany
    {
        return $this->morphMany(ActivityLog::class, 'loggable');
    }

    // public function activated_code_connected_person(): HasOne{
    //     return $this->hasOne(EntryPermission::class)->where('status',1);
    // }
    // public function superviced(){
    //     return $this->hasOne(Superviced::class,'people_id');
    // }
    // public function schedule_department_people(){

    //     return $this->hasMany(ScheduleDepartmentPerson::class);
    // }
    // public function absence(){

    //     return $this->hasMany(Absence::class);
    // }

}
