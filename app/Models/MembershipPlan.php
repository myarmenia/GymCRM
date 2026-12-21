<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use App\Traits\HasUuidAndVersion;
use App\Traits\ModelTranslationTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MembershipPlan extends Model
{
    use BelongsToGym, ModelTranslationTrait;
    use HasUuidAndVersion;
    use SoftDeletes;

    protected $guarded = [];

    protected $appends = ['is_locked', 'lock_reason', 'name'];

    protected $hidden = ['allowed_seller_uuids'];

    protected $casts = [
        'gym_id' => 'integer',
        'membership_category_id' => 'integer',
        'price' => 'decimal:2',
        'price_value' => 'decimal:6',
        'active' => 'boolean',
        'allowed_seller_uuids' => 'array',
        'version' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'deleted_at' => 'datetime',
    ];

    public function isSingleVisit(): bool
    {
        return $this->duration_type === 'visit' && (int) $this->visits_limit === 1;
    }

    public function canBeSoldBy(User $user): bool
    {
        if ($this->allowed_seller_uuids === null) {
            // Plans created before seller assignment retain their existing role rules.
            return ! $user->hasRole('manager') || $user->roles->count() !== 1 || $this->isSingleVisit();
        }

        if (! $user->hasAnyRole(User::MEMBERSHIP_SELLER_ROLES)) {
            return $user->canAssignMembershipSellers();
        }

        return $this->gym_id === (int) $user->gym_id
            && in_array($user->uuid, $this->allowed_seller_uuids, true);
    }

    public function MembershipCategory()
    {
        return $this->belongsTo(MembershipCategory::class, 'membership_category_id');
    }

    public function gym()
    {
        return $this->belongsTo(Gym::class);
    }

    public function PersonMemberships()
    {
        return $this->hasMany(PersonMembership::class);
    }

    public function membershipSales()
    {
        return $this->hasMany(MembershipSale::class);
    }

    public function translations()
    {
        return $this->hasMany(MembershipPlanTranslation::class);
    }

    // проверка "план уже используется"
    public function discounts()
    {
        return $this->belongsToMany(Discount::class, 'discount_membership_plan')
            ->withTimestamps();
    }

    public function isLocked(): bool
    {
        return $this->PersonMemberships()->exists();
    }

    public function getIsLockedAttribute(): bool
    {
        return $this->isLocked();
    }

    public function getLockReasonAttribute(): ?string
    {
        return $this->is_locked
            ? __('backend_messages.this_plan_linked_client_membership_only_trainers_can_be_changed')
            : null;
    }

    public function trainers()
    {
        return $this->belongsToMany(
            User::class,
            'membership_plan_trainers',
            'membership_plan_id',
            'trainer_id'
        )->using(MembershipPlanTrainer::class)->withPivot([
            'price_type',
            'price_value',
            'total_price',
            'uuid',
            'version',
        ]);
    }

    public function schedules()
    {
        return $this->belongsToMany(
            ScheduleName::class,
            'membership_plan_schedules',
            'membership_plan_id',
            'schedule_id'
        );
    }

    public function membershipPlanTrainers()
    {
        return $this->hasMany(MembershipPlanTrainer::class, 'membership_plan_id');
    }

    public function salespersonCommissions()
    {
        return $this->hasMany(SalespersonCommission::class);
    }
}
