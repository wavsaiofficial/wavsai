<?php

namespace App\Models;

use App\Constants\Status;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    protected $casts = [
        'template_header_params' => 'array',
        'template_body_params'   => 'array',
        'send_at'                => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function whatsappAccount()
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'campaign_contacts')->withTimestamps();
    }

    public function template()
    {
        return $this->belongsTo(Template::class);
    }

    /**
     * Counted from the messages themselves. A contact that WhatsApp refused straight away never got
     * a message, so those failures are added from the campaign's own list.
     */
    public function deliveryCounts(): array
    {
        $byStatus = Message::where('campaign_id', $this->id)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $refused  = CampaignContact::where('campaign_id', $this->id)->where('is_failed', Status::YES)->count();

        return [
            'sent'      => (int) $byStatus->sum(),
            'delivered' => (int) (($byStatus[Status::DELIVERED] ?? 0) + ($byStatus[Status::READ] ?? 0)),
            'read'      => (int) ($byStatus[Status::READ] ?? 0),
            'failed'    => (int) (($byStatus[Status::FAILED] ?? 0) + $refused),
        ];
    }

    // The columns the exports ask for do not exist in the table; they are counted instead.
    public function totalSend(): Attribute
    {
        return new Attribute(fn() => $this->deliveryCounts()['sent']);
    }

    public function totalSuccess(): Attribute
    {
        return new Attribute(fn() => $this->deliveryCounts()['delivered']);
    }

    public function totalFailed(): Attribute
    {
        return new Attribute(fn() => $this->deliveryCounts()['failed']);
    }

    public function statusBadge(): Attribute
    {
        return new Attribute(function () {
            $html = '';
            if ($this->status == Status::CAMPAIGN_RUNNING) {
                $html = '<span class="custom--badge badge badge--primary">Running</span>';
            } elseif ($this->status == Status::CAMPAIGN_SCHEDULED) {
                $html = '<span class="custom--badge badge badge--warning">Scheduled</span>';
            } elseif ($this->status == Status::CAMPAIGN_COMPLETED) {

                $html = '<span class="custom--badge badge--success">Completed</span>';
            } else {
                $html = '<span class="custom--badge badge badge--danger">Failed</span>';
            }

            return $html;
        });
    }

    /**
     * specified column for export with column manipulation 
     *
     * @var array
     */
    public function exportColumns(): array
    {
        return  [
            'title',
            'template_id' => [
                'name' => "Template",
                "callback" => function ($item) {
                    return $item->template->name;
                }
            ],
            'send_at' => [
                'name' => "Send At",
                "callback" => function ($item) {
                    return showDateTime($item->send_at, lang: 'en');
                }
            ],
            'total_message',
            'total_send',
            'total_success',
            'total_failed',
            'status' => [
                'name' => "Status",
                "callback" => function ($item) {
                    return strip_tags($item->statusBadge);
                }
            ],
            'created_at' => [
                'name'     => "Initiated",
                "callback" => function ($item) {
                    return showDateTime($item->created_at, lang: 'en');
                }
            ]
        ];
    }
}
