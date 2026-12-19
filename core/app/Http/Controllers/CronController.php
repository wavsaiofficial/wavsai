<?php

namespace App\Http\Controllers;

use App\Constants\Status;
use App\Http\Controllers\User\PurchasePlanController;
use App\Lib\CurlRequest;
use App\Lib\WhatsApp\WhatsAppLib;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\CronJob;
use App\Models\CronJobLog;
use App\Models\FlowNodeMedia;
use App\Models\InstalledAddon;
use App\Models\Message;
use App\Models\PlanPurchase;
use App\Models\WhatsappAccount;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class CronController extends Controller
{
    /** Messages sent to Meta side by side. Also the per second ceiling of a coexistence number. */
    private const CAMPAIGN_BATCH = Status::COEXISTENCE_MPS_LIMIT;

    /** How long one run keeps sending. Below a minute, so the next run takes over. */
    private const CAMPAIGN_RUN_SECONDS = 45;

    /** Temporary failures are tried this often before the contact is marked as failed. */
    private const CAMPAIGN_MAX_ATTEMPTS = 3;

    public function cron()
    {
        $general            = gs();
        $general->last_cron = now();
        $general->save();

        $crons = CronJob::with('schedule');

        if (request()->alias) {
            $crons->where('alias', request()->alias);
        } else {
            $crons->where('next_run', '<', now())->where('is_running', Status::YES);
        }
        $crons = $crons->get();
        foreach ($crons as $cron) {
            // The address is public and runs can overlap. Two runs of the same job at once would
            // send campaign messages twice.
            $lock = Cache::lock('cron-job-' . $cron->id, 900);

            if (!$lock->get()) continue;

            $startedAt            = now();
            $cronLog              = new CronJobLog();
            $cronLog->cron_job_id = $cron->id;
            $cronLog->start_at    = now();

            if ($cron->is_default) {
                $controller = new $cron->action[0];
                try {
                    $method = $cron->action[1];
                    $controller->$method();
                } catch (\Throwable $e) {
                    $cronLog->error = $e->getMessage();
                }
            } else {
                try {
                    CurlRequest::curlContent($cron->url);
                } catch (\Throwable $e) {
                    $cronLog->error = $e->getMessage();
                }
            }
            $cron->last_run = now();
            // Counted from the start of the minute: with "now" a one minute job that takes a few
            // seconds would miss every second call of the cron.
            $cron->next_run = $startedAt->copy()->startOfMinute()->addSeconds((int) ($cron->schedule->interval ?? 86400));
            $cron->save();

            $cronLog->end_at = $cron->last_run;

            $startTime         = Carbon::parse($cronLog->start_at);
            $endTime           = Carbon::parse($cronLog->end_at);
            $diffInSeconds     = $startTime->diffInSeconds($endTime);
            $cronLog->duration = $diffInSeconds;
            $cronLog->save();
            $lock->release();
        }
        if (request()->target == 'all') {
            $notify[] = ['success', 'Cron executed successfully'];
            return back()->withNotify($notify);
        }
        if (request()->alias) {
            $notify[] = ['success', keyToTitle(request()->alias) . ' executed successfully'];
            return back()->withNotify($notify);
        }
    }

    public function subscriptionExpired()
    {
        $expiredSubscriptions = PlanPurchase::with(['user', 'plan'])->where('expired_at', '<=', Carbon::now())->where('is_sent_expired_notify', Status::NO)->get();

        foreach ($expiredSubscriptions as $subscription) {

            $user = $subscription->user;
            $plan = $subscription->plan;

            if (!$user || !$plan) continue;

            $subscription->is_sent_expired_notify = Status::YES;
            $subscription->save();

            // Plans stack. When an older purchase runs out while a newer one is still paid for,
            // there is nothing to renew and the limits must stay.
            if (userSubscriptionExpiredCheck($user)) continue;

            if ($subscription->auto_renewal) {
                $purchasePrice = getPlanPurchasePrice($plan, $subscription->recurring_type);
                if ($purchasePrice <= 0) continue;

                if ($user->balance < $purchasePrice) {
                    notify($user, 'SUBSCRIPTION_EXPIRED', [
                        'subscription_type' => $subscription->billing_cycle,
                        'subscription_url'  => route('user.subscription.index'),
                        'plan_name'         => $plan->name,
                        'amount'            => showAmount($purchasePrice, currencyFormat: false),
                        'expired_at'        => showDateTime($subscription->expired_at),
                        'post_balance'      => showAmount($user->balance, currencyFormat: false),
                    ]);
                } else {
                    PurchasePlanController::updateUserSubscription($user, $plan, $subscription->recurring_type);
                }
                continue;
            }

            $user->account_limit        = 0;
            $user->agent_limit          = 0;
            $user->contact_limit        = 0;
            $user->template_limit       = 0;
            $user->flow_limit           = 0;
            $user->campaign_limit       = 0;
            $user->short_link_limit     = 0;
            $user->floater_limit        = 0;
            $user->welcome_message      = 0;
            $user->ai_assistance        = 0;
            $user->interactive_message  = 0;
            $user->ecommerce_available     = 0;
            $user->save();

            notify($user, 'SUBSCRIPTION_EXPIRED', [
                'subscription_type' => $subscription->billing_cycle,
                'subscription_url'  => route('user.subscription.index'),
                'plan_name'         => $plan->name,
                'amount'            => showAmount($subscription->amount, currencyFormat: false),
                'expired_at'        => showDateTime($subscription->expired_at),
                'post_balance'      => showAmount($user->balance, currencyFormat: false),
            ]);
        }
    }

    public function subscriptionNotify()
    {
        $targetDate    = Carbon::now()->addDays(gs('subscription_notify_before'))->startOfDay()->format('Y-m-d');
        $subscriptions = PlanPurchase::with(['user', 'plan'])
            ->whereDate('expired_at', $targetDate)
            ->where('is_sent_reminder_notify', Status::NO)
            ->get();

        foreach ($subscriptions as $subscription) {
            $user          = $subscription->user;

            if (!$user || !$subscription->plan) continue;

            $purchasePrice = getPlanPurchasePrice($subscription->plan, $subscription->recurring_type);

            notify($user, 'UPCOMING_EXPIRED_SUBSCRIPTION', [
                'subscription_type' => $subscription->billing_cycle,
                'subscription_url'  => route('user.subscription.index', ['tab' => 'current-plan']),
                'plan_name'         => $subscription->plan->name,
                'plan_price'        => showAmount($purchasePrice, currencyFormat: false),
                'next_billing'      => showDateTime($subscription->expired_at, 'd M Y'),
                'post_balance'      => showAmount($user->balance, currencyFormat: false),
            ]);

            $subscription->is_sent_reminder_notify = Status::YES;
            $subscription->save();
        }
    }

    /**
     * Send the campaign messages that are due, batch after batch, until none are left or the run
     * has used up its time.
     */
    public function campaignMessage()
    {
        $stopAt = microtime(true) + self::CAMPAIGN_RUN_SECONDS;

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::CAMPAIGN_RUN_SECONDS + 90);
        }

        do {
            $startedAt = microtime(true);
            [$handled, $hasCoexistence] = $this->sendCampaignBatch();

            // Meta caps coexistence numbers at 20 messages per second, which is one batch.
            $elapsed = microtime(true) - $startedAt;

            if ($hasCoexistence && $elapsed < 1) {
                usleep((int) ((1 - $elapsed) * 1000000));
            }
        } while ($handled > 0 && microtime(true) < $stopAt);
    }

    private function sendCampaignBatch(): array
    {
        $rows = CampaignContact::where('is_trigger', Status::NO)
            ->where('send_at', '<=', Carbon::now())
            ->with(['contact', 'campaign.whatsappAccount', 'campaign.template.cards', 'campaign.template.language', 'campaign.template.category'])
            ->orderBy('send_at')
            ->orderBy('id')
            ->limit(self::CAMPAIGN_BATCH)
            ->get();

        $requests       = [];
        $hasCoexistence = false;

        foreach ($rows as $row) {
            // Claim the row before anything is sent, so no other run can send it as well.
            $claim = ['is_trigger' => Status::YES];

            if ($this->countsAttempts()) {
                $claim['attempts'] = DB::raw('attempts + 1');
            }

            if (!CampaignContact::where('id', $row->id)->where('is_trigger', Status::NO)->update($claim)) continue;

            $row->refresh();

            try {
                $requests[$row->id] = ['row' => $row, 'data' => $this->campaignPayload($row)];
                $hasCoexistence     = $hasCoexistence || $row->campaign->whatsappAccount->is_coexistence;
            } catch (\Throwable $ex) {
                $this->campaignContactFailed($row, $ex->getMessage());
            }
        }

        if ($requests) {
            $responses = Http::pool(fn(Pool $pool) => array_map(function ($id, $item) use ($pool) {
                $account = $item['row']->campaign->whatsappAccount;

                return $pool->as((string) $id)
                    ->withToken($account->access_token)
                    ->connectTimeout(10)
                    ->timeout(30)
                    ->post("https://graph.facebook.com/v22.0/{$account->phone_number_id}/messages", $item['data']);
            }, array_keys($requests), $requests));

            foreach ($requests as $id => $item) {
                try {
                    $this->campaignResponse($item['row'], $responses[(string) $id] ?? null);
                } catch (\Throwable $ex) {
                    // Meta has the message by now. Trying again would send it a second time.
                    $this->campaignContactFailed($item['row'], $ex->getMessage());
                }
            }
        }

        return [$rows->count(), $hasCoexistence];
    }

    /** The request body for one contact. Throws when this contact can never be served. */
    private function campaignPayload($row): array
    {
        $campaign = $row->campaign;
        $contact  = $row->contact;
        $account  = $campaign?->whatsappAccount;
        $template = $campaign?->template;

        if (!$campaign || !$contact) throw new Exception('The campaign or the contact no longer exists.');
        if (!$template || !$template->language) throw new Exception('The template of this campaign no longer exists.');
        if (!$account || !$account->access_token || !$account->phone_number_id) throw new Exception('The WhatsApp account of this campaign is not connected.');
        if ($contact->is_blocked) throw new Exception('The contact is blocked.');

        if (strtoupper($template->category?->name ?? '') === 'MARKETING' && $contact->is_marketing_opted_out == Status::YES) {
            throw new Exception('Promotional message not sent because the contact opted out of marketing messages.');
        }

        return [
            'messaging_product' => 'whatsapp',
            'to'                => '+' . preg_replace('/\D/', '', $contact->mobileNumber),
            'type'              => 'template',
            'template'          => [
                'name'       => trim($template->name),
                'language'   => ['code' => $template->language->code],
                'components' => (new WhatsAppLib())->buildTemplateComponents(
                    $template,
                    parseTemplateParams($campaign->template_header_params ?? [], $contact),
                    parseTemplateParams($campaign->template_body_params ?? [], $contact),
                    parseTemplateParams($campaign->template_button_params ?? [], $contact)
                ),
            ],
        ];
    }

    private function campaignResponse($row, $response): void
    {
        if (!$response instanceof \Illuminate\Http\Client\Response) {
            $reason = $response instanceof \Throwable ? $response->getMessage() : 'WhatsApp could not be reached.';

            // After a timeout the message may have gone out, so only failed connections are retried.
            $timedOut = str_contains($reason, 'cURL error 28') && !str_contains($reason, 'Connection timed out');

            $timedOut ? $this->campaignContactFailed($row, $reason) : $this->campaignContactRetry($row, $reason);
            return;
        }

        $data      = $response->json();
        $messageId = $data['messages'][0]['id'] ?? null;

        if ($response->failed() || !$messageId) {
            $error  = $data['error'] ?? [];
            $reason = $error['error_data']['details'] ?? $error['message'] ?? 'WhatsApp did not accept the message.';

            // Too many requests, an outage at Meta or an expired token pass; everything else
            // (wrong number, rejected template, no payment method) fails the same way every time.
            $temporary = $response->status() == 429
                || $response->serverError()
                || in_array($error['code'] ?? null, [1, 2, 4, 190, 80007, 130429, 131000, 131016, 131056]);

            $temporary ? $this->campaignContactRetry($row, $reason) : $this->campaignContactFailed($row, $reason);
            return;
        }

        $campaign = $row->campaign;
        $now      = Carbon::now();

        // One contact can talk to several numbers of the same customer; use this number's chat.
        $conversation = Conversation::where('user_id', $campaign->user_id)
            ->where('contact_id', $row->contact_id)
            ->where('whatsapp_account_id', $campaign->whatsapp_account_id)
            ->first();

        if (!$conversation) {
            $conversation                      = new Conversation();
            $conversation->user_id             = $campaign->user_id;
            $conversation->whatsapp_account_id = $campaign->whatsapp_account_id;
            $conversation->contact_id          = $row->contact_id;
        }

        $conversation->last_message_at = $now;
        $conversation->save();

        $message                      = new Message();
        $message->whatsapp_account_id = $campaign->whatsapp_account_id;
        $message->user_id             = $campaign->user_id;
        $message->whatsapp_message_id = $messageId;
        $message->conversation_id     = $conversation->id;
        $message->template_id         = $campaign->template_id;
        $message->campaign_id         = $campaign->id;
        $message->type                = Status::MESSAGE_SENT;
        $message->ordering            = $now;
        $message->status              = Status::SENT;
        $message->save();

        $row->error_message = null;
        $row->is_failed     = Status::NO;
        $row->save();
    }

    private function campaignContactFailed($row, string $reason): void
    {
        $row->is_trigger    = Status::YES;
        $row->is_failed     = Status::YES;
        $row->error_message = strLimit($reason, 500);
        $row->save();
    }

    /** Put the contact back in the queue for later, unless it has had its chances. */
    private function campaignContactRetry($row, string $reason): void
    {
        if (!$this->countsAttempts() || $row->attempts >= self::CAMPAIGN_MAX_ATTEMPTS) {
            $this->campaignContactFailed($row, $reason);
            return;
        }

        $row->is_trigger    = Status::NO;
        $row->send_at       = Carbon::now()->addMinutes(5 * $row->attempts);
        $row->error_message = strLimit($reason, 500);
        $row->save();
    }

    /** The attempts column arrives with a database update; sending must work without it too. */
    private function countsAttempts(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasColumn('campaign_contacts', 'attempts');
    }


    public function clearTrashMedia()
    {
        $trashMedia = FlowNodeMedia::whereDoesntHave('node')->where('created_at', '<=', Carbon::now()->subHour())->get();

        foreach ($trashMedia as $media) {
            if ($media->media_path) {
                if (s3_configured()) {
                    s3_disk()->delete('flowBuilderMedia/' . $media->media_path);
                } else {
                    $filePath = getFilePath('flowBuilderMedia') . '/' . $media->media_path;
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                }
            }
            $media->delete();
        }
    }

    public function checkCampaignStatus()
    {
        $campaigns = Campaign::where('status', '!=', Status::CAMPAIGN_COMPLETED)
            ->where('send_at', '<=', Carbon::now())
            ->orderBy('send_at')
            ->take(200)
            ->get();

        foreach ($campaigns as $campaign) {
            $pending = CampaignContact::where('campaign_id', $campaign->id)->where('is_trigger', Status::NO)->exists();

            $campaign->status = $pending ? Status::CAMPAIGN_RUNNING : Status::CAMPAIGN_COMPLETED;
            $campaign->save();
        }
    }

    public function couponExpiration()
    {
        $expiredCoupons = Coupon::whereNot('status', Status::COUPON_EXPIRED)->where('end_date', '<', Carbon::now())->get();
        foreach ($expiredCoupons as $coupon) {
            $coupon->status = Status::COUPON_EXPIRED;
            $coupon->save();
        }
    }

    /**
     * Left over from an old release, which counted on a column that no longer exists: without it the
     * job filed every ordinary chat message of an account under one of its campaigns. Only its own
     * removal is left.
     */
    public function campaignMessageUpdate()
    {
        CronJob::where('alias', 'update_campaign_message')->delete();
    }

    public function checkVersionUpdate()
    {
        $installedAddons = InstalledAddon::query()->installed()->get();

        $url = 'https://license.ovosolution.com/api/addon/check-updates';

        $installedAddons->each(function ($addon) use ($url) {

            $payload = [
                'addon_slug'      => $addon->slug,
                'current_version' => $addon->version,
                'main_product'    => systemDetails()['name']
            ];

            $response    = Http::post($url, $payload);
            $data        = $response->json();

            $nextVersion = $data['data']['need_to_update'] ?? null;

            if ($data['status'] == 'success' && !empty($data['data']['available_update']) && $nextVersion && version_compare($nextVersion, $addon->version, '>')) {
                $addon->update_available = $nextVersion;
                $addon->save();
            }
        });
    }


    /**
     * Downloads media that arrived on a coexistence echo.
     *
     * Echoes only carry an asset id, and fetching the binary inline in the webhook would risk Meta's
     * webhook timeout. Meta expires media asset ids after 14 days, so anything older is retired
     * without spending an API call on it.
     */
    public function coexistenceMediaSync()
    {
        $deadline = microtime(true) + 45;
        $lib      = new WhatsAppLib();

        $messages = Message::where('media_sync_status', Status::MEDIA_SYNC_PENDING)
            ->whereNotNull('media_id')
            ->whereNull('media_path')
            ->orderByDesc('ordering') // newest first: they expire soonest and are what users open
            ->limit(50)
            ->get();

        foreach ($messages as $message) {
            if (microtime(true) > $deadline) {
                break;
            }

            if ($message->ordering && Carbon::parse($message->ordering)->lt(now()->subDays(14))) {
                $message->media_sync_status = Status::MEDIA_SYNC_UNAVAILABLE;
                $message->save();
                continue;
            }

            $whatsappAccount = WhatsappAccount::find($message->whatsapp_account_id);

            if (!$whatsappAccount || !$whatsappAccount->access_token) {
                $message->media_sync_status = Status::MEDIA_SYNC_UNAVAILABLE;
                $message->save();
                continue;
            }

            try {
                $media = $lib->getMediaUrl($message->media_id, $whatsappAccount->access_token);

                $message->media_path        = $lib->storedMediaToLocal($media['url'], $message->media_id, $whatsappAccount->access_token, $message->user_id);
                $message->media_url         = $media['url'];
                $message->media_sync_status = Status::MEDIA_SYNC_DONE;
            } catch (Exception $ex) {
                $message->media_sync_status = Status::MEDIA_SYNC_UNAVAILABLE;
                $message->error_message     = strLimit($ex->getMessage(), 250);
            }

            $message->save();
        }
    }

}
