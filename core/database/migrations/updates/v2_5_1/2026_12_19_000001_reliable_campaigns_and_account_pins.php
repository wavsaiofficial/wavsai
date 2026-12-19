<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAVSAi: retry counter for campaign messages, a PIN per WhatsApp number, campaigns every minute
 * instead of once a day, and the IPN secret CoinPayments needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('campaign_contacts') && !Schema::hasColumn('campaign_contacts', 'attempts')) {
            Schema::table('campaign_contacts', function (Blueprint $table) {
                $table->unsignedTinyInteger('attempts')->default(0)->after('is_trigger');
                $table->index(['is_trigger', 'send_at'], 'campaign_contacts_is_trigger_send_at_index');
                $table->index(['campaign_id', 'is_trigger'], 'campaign_contacts_campaign_id_is_trigger_index');
            });
        }

        // Databases made from the old SQL file default is_trigger to 1, which means "already sent".
        if (Schema::hasTable('campaign_contacts')) {
            Schema::table('campaign_contacts', fn(Blueprint $table) => $table->tinyInteger('is_trigger')->default(0)->change());
        }

        if (Schema::hasTable('whatsapp_accounts') && !Schema::hasColumn('whatsapp_accounts', 'two_step_pin')) {
            Schema::table('whatsapp_accounts', function (Blueprint $table) {
                $table->text('two_step_pin')->nullable()->after('phone_number_status')->comment('encrypted');
            });
        }

        if (Schema::hasTable('messages') && !collect(Schema::getIndexes('messages'))->contains('name', 'messages_campaign_id_status_index')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->index(['campaign_id', 'status'], 'messages_campaign_id_status_index');
            });
        }

        // On a fresh install the seeders, which run later, bring the right schedule along.
        if (Schema::hasTable('cron_schedules') && DB::table('cron_jobs')->where('alias', 'campaign_message')->exists()) {
            $everyMinute = DB::table('cron_schedules')->where('interval', 60)->value('id')
                ?? DB::table('cron_schedules')->insertGetId(['name' => 'Every Minute', 'interval' => 60, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

            // Only where nobody has already chosen a shorter interval.
            $slow = DB::table('cron_schedules')->where('interval', '>', 60)->pluck('id');

            DB::table('cron_jobs')->whereIn('alias', ['campaign_message', 'change_campaign_status'])
                ->whereIn('cron_schedule_id', $slow)
                ->update(['cron_schedule_id' => $everyMinute, 'next_run' => now()]);
        }

        // CoinPayments callbacks are refused until this secret is filled in from the admin panel.
        foreach (['gateways' => ['alias', 'gateway_parameters', true], 'gateway_currencies' => ['gateway_alias', 'gateway_parameter', false]] as $table => [$alias, $column, $described]) {
            if (!Schema::hasTable($table)) continue;

            foreach (DB::table($table)->whereIn($alias, ['Coinpayments', 'CoinpaymentsFiat'])->get() as $row) {
                $parameters = json_decode($row->$column, true);

                if (!is_array($parameters) || isset($parameters['ipn_secret'])) continue;

                $parameters['ipn_secret'] = $described ? ['title' => 'IPN Secret', 'global' => true, 'value' => ''] : '';
                DB::table($table)->where('id', $row->id)->update([$column => json_encode($parameters)]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('campaign_contacts', 'attempts')) {
            Schema::table('campaign_contacts', function (Blueprint $table) {
                $table->dropIndex('campaign_contacts_is_trigger_send_at_index');
                $table->dropIndex('campaign_contacts_campaign_id_is_trigger_index');
                $table->dropColumn('attempts');
            });
        }

        if (Schema::hasColumn('whatsapp_accounts', 'two_step_pin')) {
            Schema::table('whatsapp_accounts', fn(Blueprint $table) => $table->dropColumn('two_step_pin'));
        }

        if (collect(Schema::getIndexes('messages'))->contains('name', 'messages_campaign_id_status_index')) {
            Schema::table('messages', fn(Blueprint $table) => $table->dropIndex('messages_campaign_id_status_index'));
        }
    }
};
