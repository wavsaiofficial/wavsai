<?php

namespace Tests\Feature\Flow;

use App\Constants\Status;
use App\Http\Controllers\CronController;
use App\Models\AiAssistant;
use App\Models\AiUserSetting;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\ContactTag;
use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\CronJob;
use App\Models\Deposit;
use App\Models\EcommerceConfiguration;
use App\Models\ExternalApiIpWhiteList;
use App\Models\GatewayCurrency;
use App\Models\GeneralSetting;
use App\Models\Message;
use App\Models\PlanPurchase;
use App\Models\PricingPlan;
use App\Models\Template;
use App\Models\User;
use App\Models\UserApiCredentials;
use App\Models\WhatsappAccount;
use App\Models\WithdrawMethod;
use App\Models\Withdrawal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Messaging, campaign, payment and access problems found in the December 2026 review.
 */
class ReliabilityTest extends FlowTestCase
{
    // ------------------------------------------------------------ helpers

    private function setting(array $values): void
    {
        GeneralSetting::first()->forceFill($values)->save();
        Cache::forget('GeneralSetting');
    }

    private function inbound(string $id, string $body, ?string $from = null, array $extra = []): array
    {
        return array_merge(['from' => $from ?? $this->senderPhone, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $body]], $extra);
    }

    private function payload(array $value, ?string $phoneId = null): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [[
            'id'      => $this->wabaId,
            'changes' => [['field' => 'messages', 'value' => array_merge([
                'messaging_product' => 'whatsapp',
                'metadata'          => ['display_phone_number' => '15550001111', 'phone_number_id' => $phoneId ?? $this->phoneNumberId],
            ], $value)]],
        ]]];
    }

    private function contacts(int $count, int $start = 9000000000): array
    {
        return array_map(function ($i) use ($start) {
            $contact = new Contact();
            $contact->forceFill(['user_id' => $this->user->id, 'firstname' => "C$i", 'lastname' => 'X', 'mobile_code' => '91', 'mobile' => (string) ($start + $i)])->save();
            return $contact;
        }, range(1, $count));
    }

    private function campaign(array $contacts, ?Template $template = null): Campaign
    {
        $template = $template ?? $this->makeTemplate('camp_' . uniqid(), 'Hello {{1}}');
        $campaign = new Campaign();
        $campaign->forceFill([
            'title' => uniqid('c'), 'user_id' => $this->user->id, 'whatsapp_account_id' => $this->account->id, 'template_id' => $template->id,
            'template_header_params' => [], 'template_body_params' => [['type' => 'text', 'text' => 'Dost']],
            'status' => Status::CAMPAIGN_RUNNING, 'send_at' => now()->subMinute(), 'total_message' => count($contacts),
        ])->save();
        $campaign->contacts()->sync(array_map(fn($c) => $c->id, $contacts));
        CampaignContact::where('campaign_id', $campaign->id)->update(['send_at' => now()->subMinute()]);
        return $campaign;
    }

    private function metaSends(): array
    {
        return collect(Http::recorded())->map(fn($pair) => $pair[0])
            ->filter(fn($request) => str_contains($request->url(), 'graph.facebook.com') && str_contains($request->url(), '/messages'))
            ->values()->all();
    }

    private function plan(float $price, array $extra = []): PricingPlan
    {
        $plan = new PricingPlan();
        $plan->forceFill(array_merge(['name' => 'Plan', 'monthly_price' => $price, 'yearly_price' => $price * 10, 'campaign_limit' => 5, 'contact_limit' => 100, 'account_limit' => 1, 'status' => 1], $extra))->save();
        return $plan;
    }

    private function customer(array $extra = []): User
    {
        $this->user->forceFill(array_merge(['tv' => 1, 'kv' => 1, 'profile_complete' => 1, 'plan_id' => $this->plan(10)->id, 'plan_expired_at' => now()->addMonth(), 'contact_limit' => 50, 'ai_assistance' => 1, 'ecommerce_available' => 1, 'api_available' => 1], $extra))->save();
        return $this->user->fresh();
    }

    private function stranger(): User
    {
        $other = $this->user->replicate();
        $other->username = uniqid('stranger');
        $other->email = uniqid('s') . '@example.test';
        $other->save();
        return $other;
    }

    // ------------------------------------------------------------ webhook

    public function test_every_message_and_status_in_one_delivery_is_processed(): void
    {
        $conversation = $this->seedExistingContact();
        $sent = new Message();
        $sent->forceFill(['user_id' => $this->user->id, 'whatsapp_account_id' => $this->account->id, 'conversation_id' => $conversation->id, 'whatsapp_message_id' => 'wamid.OUT', 'type' => Status::MESSAGE_SENT, 'status' => Status::SENT, 'message' => 'x'])->save();

        $this->postJson('/webhook', $this->payload([
            'contacts' => [['wa_id' => $this->senderPhone, 'profile' => ['name' => 'A']], ['wa_id' => '919811111111', 'profile' => ['name' => 'Ravi']]],
            'messages' => [$this->inbound('wamid.1', 'one'), $this->inbound('wamid.2', 'two'), $this->inbound('wamid.3', 'three', '919811111111')],
            'statuses' => [['id' => 'wamid.OUT', 'status' => 'delivered']],
        ]))->assertOk();

        $this->assertSame(['one', 'three', 'two'], Message::where('user_id', $this->user->id)->whereIn('whatsapp_message_id', ['wamid.1', 'wamid.2', 'wamid.3'])->pluck('message')->sort()->values()->all());
        $this->assertSame('Ravi', Contact::where('user_id', $this->user->id)->where('mobile', '9811111111')->value('firstname'));
        $this->assertEquals(Status::DELIVERED, $sent->fresh()->status);
    }

    public function test_forged_deliveries_are_refused_and_signed_ones_accepted(): void
    {
        $this->setting(['meta_app_secret' => 'top-secret', 'meta_app_id' => 'PLATFORM']);
        $body = $this->payload(['messages' => [$this->inbound('wamid.SIG', 'hi')]]);

        $this->postJson('/webhook', $body)->assertStatus(401);
        $this->postJson('/webhook', $body, ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)])->assertStatus(401);
        $this->assertFalse(Message::where('whatsapp_message_id', 'wamid.SIG')->exists());

        $this->postJson('/webhook', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'top-secret')])->assertOk();
        $this->assertTrue(Message::where('whatsapp_message_id', 'wamid.SIG')->exists());
    }

    public function test_a_customers_own_meta_app_keeps_working_with_signatures_on(): void
    {
        $this->setting(['meta_app_secret' => 'top-secret', 'meta_app_id' => 'PLATFORM']);
        $this->account->forceFill(['meta_app_id' => 'CUSTOMERS-OWN-APP'])->save();
        $this->postJson('/webhook', $this->payload(['messages' => [$this->inbound('wamid.OWN', 'hi')]]))->assertOk();
        $this->assertTrue(Message::where('whatsapp_message_id', 'wamid.OWN')->exists());
    }

    public function test_a_late_delivered_report_does_not_undo_read(): void
    {
        $conversation = $this->seedExistingContact();
        $sent = new Message();
        $sent->forceFill(['user_id' => $this->user->id, 'whatsapp_account_id' => $this->account->id, 'conversation_id' => $conversation->id, 'whatsapp_message_id' => 'wamid.ORD', 'type' => Status::MESSAGE_SENT, 'status' => Status::SENT, 'message' => 'x'])->save();
        $this->postJson('/webhook', $this->payload(['statuses' => [['id' => 'wamid.ORD', 'status' => 'read']]]));
        $this->postJson('/webhook', $this->payload(['statuses' => [['id' => 'wamid.ORD', 'status' => 'delivered']]]));
        $this->assertEquals(Status::READ, $sent->fresh()->status);
    }

    public function test_stop_is_understood_however_it_is_written(): void
    {
        $this->seedExistingContact();
        $contact = Contact::where('user_id', $this->user->id)->first();

        foreach (['stop', ' Stop. ', 'STOP', 'Stop promotions', 'unsubscribe'] as $text) {
            $contact->forceFill(['is_marketing_opted_out' => 0])->save();
            $this->receiveText($text);
            $this->assertSame(1, $contact->fresh()->is_marketing_opted_out, "\"$text\" was ignored");
        }

        $this->receiveText('start');
        $this->assertSame(0, $contact->fresh()->is_marketing_opted_out);
        $contact->forceFill(['is_marketing_opted_out' => 0])->save();
        $this->receiveText('please do not stop the delivery');
        $this->assertSame(0, $contact->fresh()->is_marketing_opted_out);
    }

    // ------------------------------------------------------------ AI assistant

    private function enableAi(): void
    {
        AiAssistant::query()->update(['status' => 0]);
        AiAssistant::where('provider', 'openai')->first()->forceFill(['status' => 1, 'config' => ['api_key' => 'k', 'model' => 'm', 'temperature' => '0.7']])->save();
        (new AiUserSetting())->forceFill(['user_id' => $this->user->id, 'system_prompt' => 'We are a clinic.', 'status' => Status::ENABLE])->save();
        $this->customer();
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeMetaApi(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Clinic opens at 9.']]]])]);
    }

    public function test_ai_answers_from_the_number_that_was_written_to_and_knows_the_conversation(): void
    {
        $conversation = $this->seedExistingContact();
        $conversation->forceFill(['ai_reply' => Status::YES])->save();
        $this->enableAi();

        // A second number is the default one.
        $this->account->forceFill(['is_default' => Status::NO])->save();
        (new WhatsappAccount())->forceFill(['user_id' => $this->user->id, 'whatsapp_business_account_id' => 'OTHER', 'phone_number_id' => 'OTHER-PHONE', 'access_token' => 'T2', 'is_default' => Status::YES])->save();

        $this->receiveText('when do you open?');

        $sends = $this->metaSends();
        $this->assertCount(1, $sends);
        $this->assertStringContainsString($this->phoneNumberId, $sends[0]->url());

        $ai = collect(Http::recorded())->map(fn($p) => $p[0])->first(fn($r) => str_contains($r->url(), 'openai'));
        $this->assertSame(['system', 'user', 'user'], array_column($ai['messages'], 'role'));
        $this->assertSame('hello', $ai['messages'][1]['content']);
        $this->assertSame('when do you open?', $ai['messages'][2]['content']);
    }

    public function test_a_photo_without_text_does_not_break_the_webhook_when_ai_is_on(): void
    {
        $this->seedExistingContact()->forceFill(['ai_reply' => Status::YES])->save();
        $this->enableAi();
        // Locations used to be dropped without a trace.
        $this->postJson('/webhook', $this->payload(['messages' => [$this->inbound('wamid.IMG', '', null, ['type' => 'location', 'text' => null, 'location' => ['latitude' => 1, 'longitude' => 2]])]]))->assertOk();
        $message = ['from' => $this->senderPhone, 'id' => 'wamid.STICKER', 'type' => 'sticker', 'sticker' => ['id' => 'MEDIA1', 'mime_type' => 'image/webp']];
        $this->postJson('/webhook', $this->payload(['messages' => [$message]]))->assertOk();
        $this->assertTrue(Message::where('whatsapp_message_id', 'wamid.STICKER')->exists());
        $this->assertEquals(1, Message::where('whatsapp_message_id', 'wamid.IMG')->first()->location['latitude']);
        $this->assertCount(0, $this->metaSends());
    }

    // ------------------------------------------------------------ campaigns

    public function test_a_whole_campaign_goes_out_in_one_run_and_nobody_gets_it_twice(): void
    {
        $campaign = $this->campaign($this->contacts(95));
        (new CronController())->campaignMessage();
        (new CronController())->campaignMessage();

        $numbers = array_map(fn($request) => $request['to'], $this->metaSends());
        $this->assertCount(95, $numbers);
        $this->assertCount(95, array_unique($numbers));
        $this->assertSame('+919000000001', $numbers[0]);
        $this->assertSame(95, Message::where('campaign_id', $campaign->id)->count());

        (new CronController())->checkCampaignStatus();
        $this->assertEquals(Status::CAMPAIGN_COMPLETED, $campaign->fresh()->status);
        $this->assertEquals(95, $campaign->fresh()->total_send);
    }

    public function test_a_campaign_made_in_the_panel_is_really_sent(): void
    {
        $this->customer(['campaign_limit' => 3]);
        $contacts = $this->contacts(3);
        $list = new \App\Models\ContactList();
        $list->forceFill(['user_id' => $this->user->id, 'name' => 'L'])->save();
        $list->contact()->attach(array_map(fn($c) => $c->id, $contacts));
        DB::statement('ALTER TABLE campaign_contacts ALTER is_trigger SET DEFAULT 1'); // as in old databases
        try {
            $this->actingAs($this->user->fresh())->postJson(route('user.campaign.save'), ['title' => 'T', 'contact_lists' => [$list->id], 'template_id' => $this->makeTemplate('p1', 'Hi')->id, 'whatsapp_account_id' => $this->account->id])->assertJsonPath('status', 'success');
            (new CronController())->campaignMessage();
            $this->assertCount(3, $this->metaSends());
        } finally {
            DB::statement('ALTER TABLE campaign_contacts ALTER is_trigger SET DEFAULT 0');
            // ALTER TABLE ends the surrounding transaction, so clean up by hand.
            foreach (['campaign_contacts' => ['contact_id', array_map(fn($c) => $c->id, $contacts)]] as $table => [$column, $ids]) DB::table($table)->whereIn($column, $ids)->delete();
            foreach (['campaigns', 'contacts', 'contact_lists', 'messages', 'conversations', 'templates', 'whatsapp_accounts'] as $table) DB::table($table)->where('user_id', $this->user->id)->delete();
            User::where('id', $this->user->id)->delete();
        }
    }

    public function test_temporary_errors_are_retried_and_permanent_ones_are_not(): void
    {
        [$busy, $wrong] = $this->contacts(2);
        Http::swap(new \Illuminate\Http\Client\Factory());
        $tries = 0;
        Http::fake(function ($request) use (&$tries, $busy) {
            if ($request['to'] == '+91' . $busy->mobile) {
                return ++$tries < 3 ? Http::response(['error' => ['code' => 130429, 'message' => 'Rate limit hit']], 429) : Http::response(['messages' => [['id' => 'wamid.OK']]]);
            }
            return Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400);
        });
        $campaign = $this->campaign([$busy, $wrong]);

        (new CronController())->campaignMessage();
        $row = fn($c) => CampaignContact::where('campaign_id', $campaign->id)->where('contact_id', $c->id)->first();
        $this->assertEquals([0, 0], [$row($busy)->is_trigger, $row($busy)->is_failed]);
        $this->assertTrue(now()->lt($row($busy)->send_at));
        $this->assertEquals(1, $row($wrong)->is_failed);
        $this->assertSame('Message undeliverable', $row($wrong)->error_message);

        foreach ([1, 2] as $i) {
            $this->travel(20)->minutes();
            (new CronController())->campaignMessage();
        }

        $this->assertSame(3, $tries);
        $this->assertEquals([1, 0], [$row($busy)->is_trigger, $row($busy)->is_failed]);
        $this->assertTrue(Message::where('whatsapp_message_id', 'wamid.OK')->exists());
        $this->assertSame(1, $campaign->deliveryCounts()['failed']);
    }

    public function test_a_broken_campaign_does_not_block_the_ones_behind_it(): void
    {
        $template = $this->makeTemplate('gone');
        $broken   = $this->campaign($this->contacts(60), $template);
        $template->delete();
        $healthy  = $this->campaign($this->contacts(3, 8000000000));
        CampaignContact::where('campaign_id', $broken->id)->update(['send_at' => now()->subHour()]);

        (new CronController())->campaignMessage();
        $this->assertSame(3, Message::where('campaign_id', $healthy->id)->count());
        $this->assertSame(60, CampaignContact::where('campaign_id', $broken->id)->where('is_failed', 1)->count());
    }

    public function test_campaigns_skip_blocked_and_opted_out_contacts_and_use_the_right_chat(): void
    {
        [$ok, $blocked, $out] = $this->contacts(3);
        $blocked->forceFill(['is_blocked' => 1])->save();
        $out->forceFill(['is_marketing_opted_out' => 1])->save();
        (new Conversation())->forceFill(['user_id' => $this->user->id, 'contact_id' => $ok->id, 'whatsapp_account_id' => 999999])->save();

        $template = $this->makeTemplate('promo');
        $template->forceFill(['category_id' => \App\Models\TemplateCategory::where('name', 'MARKETING')->value('id')])->save();
        $campaign = $this->campaign([$ok, $blocked, $out], $template);
        (new CronController())->campaignMessage();

        $this->assertCount(1, $this->metaSends());
        $this->assertEquals($this->account->id, Message::where('campaign_id', $campaign->id)->first()->conversation->whatsapp_account_id);
    }

    public function test_the_cron_job_runs_every_minute_and_never_twice_at_once(): void
    {
        $job = CronJob::where('alias', 'campaign_message')->first();
        $this->assertEquals(60, $job->schedule->interval);
        CronJob::where('id', '!=', $job->id)->update(['is_running' => 0]);

        $this->travelTo(now()->startOfMinute()->addSeconds(3));
        $job->forceFill(['next_run' => now()->subMinute()])->save();
        $campaign = $this->campaign($this->contacts(2));

        $lock = Cache::lock('cron-job-' . $job->id, 60);
        $lock->get();
        $this->get('/cron');
        $this->assertCount(0, $this->metaSends());
        $lock->release();

        $this->get('/cron');
        $this->assertCount(2, $this->metaSends());

        $this->campaign($this->contacts(1, 7000000000));
        $this->travel(60)->seconds();
        $this->get('/cron');
        $this->assertCount(3, $this->metaSends(), 'the next minute was skipped');
    }

    // ------------------------------------------------------------ subscriptions and money

    public function test_an_older_expired_purchase_does_not_wipe_a_plan_that_is_still_paid(): void
    {
        $plan = $this->plan(100);
        $this->customer(['plan_id' => $plan->id, 'campaign_limit' => 10, 'balance' => 500, 'plan_expired_at' => now()->addDays(20)]);
        foreach ([now()->subHour(), now()->addDays(20)] as $date) {
            (new PlanPurchase())->forceFill(['user_id' => $this->user->id, 'plan_id' => $plan->id, 'recurring_type' => 1, 'amount' => 100, 'expired_at' => $date, 'auto_renewal' => 0])->save();
        }
        (new CronController())->subscriptionExpired();
        $this->assertEquals(10, $this->user->fresh()->campaign_limit);
        $this->assertEquals(500, $this->user->fresh()->balance);
    }

    private function coupon(array $extra = []): Coupon
    {
        $coupon = new Coupon();
        $coupon->forceFill(array_merge(['code' => 'SAVE', 'name' => 'x', 'type' => Status::COUPON_TYPE_PERCENTAGE, 'amount' => 50, 'min_purchase_amount' => 0, 'start_date' => now()->subDay(), 'end_date' => now()->addDay(), 'use_limit' => -1, 'per_user_limit' => -1, 'status' => 1], $extra))->save();
        return $coupon;
    }

    private function buy(PricingPlan $plan, ?string $coupon = null)
    {
        return $this->actingAs($this->user->fresh())->post(route('user.purchase.plan.store'), ['pricing_plan_id' => $plan->id, 'plan_recurring' => 1, 'purchase_payment_option' => Status::WALLET_PAYMENT, 'coupon_code' => $coupon]);
    }

    public function test_expired_and_used_up_coupons_are_refused_at_purchase(): void
    {
        $this->customer(['balance' => 1000]);
        $plan   = $this->plan(100);
        $coupon = $this->coupon(['end_date' => now()->subHour()]);
        $this->buy($plan, 'SAVE');
        $this->assertEquals(1000, $this->user->fresh()->balance);

        $coupon->forceFill(['end_date' => now()->addDay(), 'per_user_limit' => 1])->save();
        $this->buy($plan, 'SAVE');
        $this->assertEquals(950, $this->user->fresh()->balance);
        $this->buy($plan, 'SAVE');
        $this->assertEquals(950, $this->user->fresh()->balance);
    }

    public function test_a_full_discount_coupon_does_not_charge_the_full_price(): void
    {
        $this->customer(['balance' => 0]);
        $this->coupon(['amount' => 100]);
        $this->buy($this->plan(100), 'SAVE');
        $this->assertEquals(0, $this->user->fresh()->balance);
        $this->assertEquals(0, PlanPurchase::where('user_id', $this->user->id)->value('amount'));
    }

    public function test_a_plan_deposit_is_worth_what_is_paid_not_what_the_browser_says(): void
    {
        $this->customer();
        $currency = GatewayCurrency::where('method_code', '<', 1000)->first();
        $currency->forceFill(['min_amount' => 1, 'max_amount' => 100000, 'rate' => 1])->save();
        DB::table('gateways')->where('code', $currency->method_code)->update(['status' => 1]);
        $plan = $this->plan(100);
        $plan->recurring_type = 1;
        $this->actingAs($this->user->fresh())->withSession(['pricing_plan' => $plan])
            ->post(route('user.deposit.insert'), ['amount' => 50000, 'gateway' => $currency->method_code, 'currency' => $currency->currency]);
        $this->assertEquals(100, Deposit::where('user_id', $this->user->id)->latest('id')->first()->amount);
    }

    public function test_coinpayments_notifications_need_a_valid_signature(): void
    {
        $this->customer(['balance' => 0]);
        $currency = GatewayCurrency::where('gateway_alias', 'CoinpaymentsFiat')->first();
        $deposit  = new Deposit();
        $deposit->forceFill(['user_id' => $this->user->id, 'method_code' => $currency->method_code, 'method_currency' => $currency->currency, 'amount' => 500, 'final_amount' => 500, 'rate' => 1, 'trx' => 'TRXFAKE', 'status' => 0])->save();
        $merchant = json_decode($currency->gateway_parameter)->merchant_id;
        $body     = ['custom' => 'TRXFAKE', 'status' => 100, 'amount1' => 500, 'currency1' => $currency->currency, 'merchant' => $merchant];

        $this->post('/ipn/coinpayments-fiat', $body)->assertStatus(400);
        $this->assertEquals(0, $this->user->fresh()->balance);
    }

    public function test_a_withdrawal_cannot_take_more_than_the_balance(): void
    {
        $this->customer(['balance' => 100]);
        $method = new WithdrawMethod();
        $method->forceFill(['name' => 'Bank', 'min_limit' => 1, 'max_limit' => 1000, 'rate' => 1, 'currency' => 'INR', 'status' => 1])->save();
        foreach (['W1', 'W2'] as $trx) {
            (new Withdrawal())->forceFill(['user_id' => $this->user->id, 'method_id' => $method->id, 'amount' => 80, 'currency' => 'INR', 'rate' => 1, 'charge' => 0, 'final_amount' => 80, 'after_charge' => 80, 'trx' => $trx, 'status' => 0])->save();
            $this->actingAs($this->user->fresh())->withSession(['wtrx' => $trx])->post(route('user.withdraw.submit'), []);
        }
        $this->assertEquals(20, $this->user->fresh()->balance);
        $this->assertEquals([2, 0], Withdrawal::where('user_id', $this->user->id)->orderBy('trx')->pluck('status')->all());
    }

    // ------------------------------------------------------------ one customer must not reach another

    public function test_another_customers_contacts_chats_and_tags_are_out_of_reach(): void
    {
        $this->customer();
        $other = $this->stranger();
        (new Contact())->forceFill(['user_id' => $other->id, 'firstname' => 'Secret', 'lastname' => 'Person', 'mobile_code' => '91', 'mobile' => '123'])->save();
        $foreign = Contact::where('user_id', $other->id)->first();
        (new Conversation())->forceFill(['user_id' => $other->id, 'contact_id' => $foreign->id])->save();
        (new ContactTag())->forceFill(['user_id' => $other->id, 'name' => 'T'])->save();
        $foreignTag = ContactTag::where('user_id', $other->id)->first();

        $this->actingAs($this->user->fresh())->get(route('user.inbox.list', ['contact_id' => $foreign->id]));
        $this->assertFalse(Conversation::where('user_id', $this->user->id)->where('contact_id', $foreign->id)->exists());

        $this->post(route('user.inbox.note.store'), ['conversation_id' => Conversation::where('user_id', $other->id)->value('id'), 'note' => 'n']);
        $this->assertSame(0, ContactNote::count());

        $this->post(route('user.contact.store'), ['firstname' => 'A', 'lastname' => 'B', 'mobile_code' => '91', 'mobile' => '9998887776', 'tags' => [$foreignTag->id]]);
        $mine = Contact::where('user_id', $this->user->id)->where('mobile', '9998887776')->first();
        $this->assertNotNull($mine);
        $this->assertSame(0, $mine->tags()->count());
    }

    public function test_shop_products_are_not_shared_between_customers(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn($request) => Http::response([['id' => 1, 'name' => str_contains($request->url(), 'shop-a') ? 'Product of A' : 'Product of B', 'price' => '1', 'regular_price' => '1', 'sale_price' => '', 'images' => [], 'permalink' => 'https://x.test', 'status' => 'publish', 'stock_status' => 'instock', 'categories' => []]], 200, ['X-WP-Total' => '1', 'X-WP-TotalPages' => '1']));
        $this->customer();
        $other = $this->stranger();
        foreach ([[$this->user, 'https://shop-a.test'], [$other, 'https://shop-b.test']] as [$user, $domain]) {
            (new EcommerceConfiguration())->forceFill(['user_id' => $user->id, 'provider' => Status::WOO_COMMERCE, 'config' => ['domain_name' => $domain, 'consumer_key' => 'k', 'consumer_secret' => 's']])->save();
        }
        $this->actingAs($this->user->fresh())->get(route('user.ecommerce.woocommerce.products'))->assertOk();
        $products = $this->actingAs($other->fresh())->get(route('user.ecommerce.woocommerce.products'))->assertOk()->viewData('products');
        $this->assertSame('Product of B', data_get($products->first(), 'name'));
    }

    // ------------------------------------------------------------ scripts and files

    public function test_a_script_in_a_whatsapp_message_is_shown_as_text(): void
    {
        $conversation = $this->seedExistingContact();
        $evil = '<img src=x onerror=alert(1)>';
        $message = new Message();
        $message->forceFill(['user_id' => $this->user->id, 'whatsapp_account_id' => $this->account->id, 'conversation_id' => $conversation->id, 'type' => Status::MESSAGE_RECEIVED, 'message_type' => Status::TEXT_TYPE_MESSAGE, 'message' => '<b>x</b>', 'media_caption' => $evil])->save();
        $message = $message->fresh();
        $this->get('/user/login'); // registers the template views
        $this->assertStringNotContainsString('<img src=x', view('Template::user.inbox.single_message', compact('message'))->render());
        $this->assertStringNotContainsString('<b>x', view('Template::user.inbox.conversation_last_message', compact('message'))->render());
        $message->message = $evil;
        $this->assertStringNotContainsString('<img', mediaTypeMessageText($message));
    }

    public function test_a_script_cannot_be_uploaded_as_flow_media(): void
    {
        $this->customer();
        $image = UploadedFile::fake()->image('a.jpg', 20, 20);
        $evil  = new UploadedFile($image->getPathname(), 'shell.php', 'image/jpeg', null, true);
        $this->actingAs($this->user->fresh())->post('/user/flow-builder/upload-media', ['type' => 'image', 'node_id' => 'evilnode', 'file' => $evil]);
        $files = glob(base_path('../') . getFilePath('flowBuilderMedia') . '/*evilnode*') ?: glob(getFilePath('flowBuilderMedia') . '/*evilnode*');
        $php   = array_filter($files, fn($file) => str_ends_with($file, '.php'));
        array_map('unlink', $files);
        $this->assertSame([], $php);
    }

    public function test_the_cache_address_is_for_admins_only(): void
    {
        $this->get('/clear')->assertRedirect();
    }

    // ------------------------------------------------------------ accounts, templates, external API

    public function test_deleting_a_number_keeps_an_unlimited_plan_unlimited(): void
    {
        $this->customer(['account_limit' => -1]);
        $this->actingAs($this->user->fresh())->post(route('user.whatsapp.account.delete', $this->account->id));
        $this->assertEquals(-1, $this->user->fresh()->account_limit);
    }

    public function test_unknown_template_states_from_meta_are_survived(): void
    {
        $this->assertSame(Status::TEMPLATE_DISABLED, metaTemplateStatus('PAUSED'));
        $this->assertSame(Status::TEMPLATE_APPROVED, metaTemplateStatus('APPROVED'));
    }

    public function test_the_pin_is_stored_encrypted_and_old_numbers_keep_theirs(): void
    {
        $this->assertSame('123456', $this->account->registrationPin());
        $this->account->two_step_pin = '908172';
        $this->account->save();
        $this->assertSame('908172', $this->account->fresh()->registrationPin());
        $this->assertStringNotContainsString('908172', DB::table('whatsapp_accounts')->where('id', $this->account->id)->value('two_step_pin'));
        $this->assertArrayNotHasKey('two_step_pin', $this->account->fresh()->toArray());
    }

    public function test_the_external_api_can_write_to_a_new_number(): void
    {
        $this->customer(['contact_limit' => 5]);
        (new UserApiCredentials())->forceFill(['user_id' => $this->user->id, 'client_id' => 'cid', 'client_secret' => 'sec'])->save();
        (new ExternalApiIpWhiteList())->forceFill(['user_id' => $this->user->id, 'ip' => '127.0.0.1'])->save();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $headers = ['client-id' => 'cid', 'client-secret' => 'sec'];

        $this->postJson('/external-api/inbox/send-message', ['mobile_code' => '91', 'mobile' => '7778889990', 'message' => 'hi'], $headers)->assertJsonPath('status', 'success');
        $contact = Contact::where('user_id', $this->user->id)->where('mobile', '7778889990')->first();
        $this->assertNotNull($contact);
        $this->assertEquals($this->account->id, Conversation::where('contact_id', $contact->id)->value('whatsapp_account_id'));
        $this->assertEquals(4, $this->user->fresh()->contact_limit);

        $this->postJson('/external-api/contact/store', ['firstname' => 'N', 'lastname' => 'E', 'mobile_code' => '91', 'mobile' => '5554443332'], $headers)->assertJsonPath('status', 'success');
        $this->assertEquals(3, $this->user->fresh()->contact_limit);
        $this->getJson('/external-api/contact/list?search=N', $headers)->assertJsonPath('status', 'success');
    }
}
