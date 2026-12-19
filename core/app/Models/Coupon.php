<?php

namespace App\Models;

use App\Constants\Status;
use App\Traits\GlobalStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use GlobalStatus;

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
    ];

    public function duration(): Attribute
    {
        return new Attribute(
            get: fn() => showDateTime($this->start_date, 'd M Y') . ' - ' . showDateTime($this->end_date, 'd M Y'),
        );
    }

    public function durationDays(): Attribute
    {
        return new Attribute(
            get: fn() => $this->start_date && $this->end_date
                ? Carbon::parse($this->start_date)->diffInDays(Carbon::parse($this->end_date))
                : null,
        );
    }

    public function totalUses()
    {
        return $this->hasMany(PlanPurchase::class, 'coupon_id', 'id');
    }

    /**
     * Why this user cannot use the coupon for a purchase of $price, or null when they can.
     * Shared by the "apply" button and the purchase itself, which used to skip these checks.
     */
    public function refusalReason($user, $price): ?string
    {
        if ($this->status != Status::COUPON_ACTIVE) return 'The coupon code is invalid or does not exist';

        if (!$this->start_date || !$this->end_date || $this->start_date->isFuture() || $this->end_date->isPast()) {
            return 'Coupon is not valid for this time period.';
        }

        if ($this->use_limit != Status::UNLIMITED && $this->totalUses()->count() >= $this->use_limit) {
            return 'Coupon has been used maximum ' . $this->use_limit . ' times';
        }

        if ($this->per_user_limit != Status::UNLIMITED && $this->totalUses()->where('user_id', $user->id)->count() >= $this->per_user_limit) {
            return 'You have already used this coupon';
        }

        if ($this->min_purchase_amount > $price) {
            return 'Minimum purchase amount of ' . showAmount($this->min_purchase_amount) . ' not reached';
        }

        return null;
    }

    public function scopeActive($query)
    {
        return $query->where('status', Status::COUPON_ACTIVE);
    }

    public function scopeInactive($query)
    {
        return $query->where('status', Status::COUPON_INACTIVE);
    }

    public function scopeExpired($query)
    {
        return $query->where('status', Status::COUPON_EXPIRED);
    }
}
