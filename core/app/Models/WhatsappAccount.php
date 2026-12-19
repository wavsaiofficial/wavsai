<?php

namespace App\Models;

use App\Traits\ApiQuery;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class WhatsappAccount extends Model
{
    use ApiQuery;

    protected $guarded = ['id'];

    protected $hidden = ['two_step_pin'];

    protected $casts = [
        'two_step_pin' => 'encrypted',
    ];

    /**
     * Connected by hand through the customer's own Meta app, rather than through this platform's.
     * Embedded signup used to store the business account id in meta_app_id, hence the last check.
     */
    public function usesOwnMetaApp(): bool
    {
        return $this->meta_app_id
            && $this->meta_app_id != gs('meta_app_id')
            && $this->meta_app_id != $this->whatsapp_business_account_id;
    }

    /** The app id Meta expects when a template's header file is uploaded. */
    public function uploadAppId()
    {
        return $this->usesOwnMetaApp() ? $this->meta_app_id : (gs('meta_app_id') ?: $this->meta_app_id);
    }

    /**
     * The two-step verification PIN this number is registered with. Every number used to share
     * 123456; numbers connected before this change keep it, new ones get their own.
     */
    public function registrationPin(): string
    {
        return $this->two_step_pin ?: '123456';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function templates()
    {
        return $this->hasMany(Template::class, 'whatsapp_account_id');
    }

    public function welcomeMessage()
    {
        return $this->hasOne(WelcomeMessage::class);
    }

    /**
     * Coexistence numbers stay usable in the WhatsApp Business app on the owner's phone.
     * The column defaults to 0, so every pre-existing account renders as Cloud API.
     */
    public function accountModeBadge(): Attribute
    {
        return new Attribute(function () {
            if ($this->is_coexistence) {
                return '<span class="badge custom--badge badge--info" data-bs-toggle="tooltip" title="' . trans('This number is also active in the WhatsApp Business app on a phone. Messages sent from the phone appear in your inbox.') . '">' . trans('Coexistence') . '</span>';
            }

            return '<span class="badge custom--badge badge--primary">' . trans('Cloud API') . '</span>';
        });
    }

    public function verificationStatusBadge(): Attribute
    {
        return new Attribute(function () {
            $html = '';
            if ($this->code_verification_status == 'VERIFIED') {
                $html = '<span class="badge custom--badge badge--success">' . trans('Verified') . '</span>';
            } elseif ($this->code_verification_status == 'EXPIRED') {
                $html = '<span class="badge custom--badge badge--warning">' . trans('Expired') . '</span>';
            } else {
                $html = '<span class="badge custom--badge badge--danger" data-bs-toggle="tooltip" data-bs-html="true" title="' . trans('If you are using a test account, this status will never be verified. If you want a verified status, you must use a live/production Meta App.') . '">' . trans('Not Verified') . '</span>';
            }
            return $html;
        });
    }
}
