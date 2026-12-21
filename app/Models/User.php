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
        return $this->hasAnyRole(['owner', 'admin', 'founder', 'super_admin']);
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
        return $query->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', self::MEMBERSHIP_SELLER_ROLES));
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
