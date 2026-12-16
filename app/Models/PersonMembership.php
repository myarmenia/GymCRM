<?php

namespace App\Models;

use App\Traits\HasUuidAndVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PersonMembership extends Model
{
    use HasUuidAndVersion;
    use SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'valid_at' => 'date:Y-m-d',
            'activated_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function membershipSale()
    {
        return $this->belongsTo(MembershipSale::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function person()
    {
        return $this->belongsTo(Person::class);
    }

    public function gym()
    {
        return $this->belongsTo(Gym::class);
    }

    public function membershipPlan()
    {
        return $this->belongsTo(MembershipPlan::class);
    }

    public function trainer()
    {
        return $this->belongsTo(User::class, 'trainer_id');
    }

    public function nextMembership()
    {
        return $this->belongsTo(self::class, 'next_membership_id');
    }

    public function previousMemberships()
    {
        return $this->hasMany(self::class, 'next_membership_id');
    }

    public function trainerCommissions()
    {
        return $this->hasMany(TrainerCommission::class);
    }

    public function trainerMonthlySalaries()
    {
        return $this->hasMany(TrainerMonthlySalary::class);
    }

    public function salespersonCommissions()
    {
        return $this->hasMany(SalespersonCommission::class);
    }

    public function freezes()
    {
        return $this->hasMany(PersonMembershipFreeze::class);
    }

    public function attendanceSheets()
    {
        return $this->belongsToMany(AttendanceSheet::class, 'attendance_person_memberships')
            ->withTimestamps();
    }

    public function trainerMembershipFreezes()
    {
        return $this->hasMany(TrainerMembershipFreeze::class);
    }

    public function guests()
    {
        return $this->hasMany(Guest::class);
    }
}
