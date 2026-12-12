<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * USD (export of services) billing: foreign clients (4th character of the client code is "Y") are billed in USD,
 * zero-rated under a Letter of Undertaking. Adds the daily FX rate store, the export fields frozen on each
 * quote / invoice, and the foreign-exchange realisation (FIRC / BRC) fields on receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('base', 3)->default('USD');
            $table->string('quote', 3)->default('INR');
            $table->decimal('rate', 14, 6);
            $table->date('rate_date');                   // the business day the rate belongs to
            $table->timestamp('published_at');           // when we received it (UTC); IST cut-off logic reads this
            $table->string('source', 60);
            $table->boolean('manual')->default(false);
            $table->foreignId('entered_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['base', 'quote', 'published_at']);
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('billing_currency', 3)->default('INR')->after('currency_preference');
        });
        // Back-fill from the code: "B32Y" has Y as its 4th character, so it is a USD (foreign) account.
        DB::table('clients')->select('id', 'client_code')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                if (strtoupper(substr((string) $row->client_code, 3, 1)) === 'Y') {
                    DB::table('clients')->where('id', $row->id)->update(['billing_currency' => 'USD']);
                }
            }
        });

        Schema::table('patent_invoices_in', function (Blueprint $table) {
            $table->string('supply_type', 12)->default('domestic');     // domestic | export_lut
            $table->date('rate_date')->nullable();
            $table->string('rate_source', 60)->nullable();
            $table->boolean('rate_overridden')->default(false);
            $table->string('rate_override_reason')->nullable();
            $table->decimal('forex_charge_pct', 5, 2)->nullable();
            $table->decimal('forex_charge_amount', 14, 2)->default(0);
            $table->string('lut_number', 60)->nullable();
            $table->date('lut_date')->nullable();
            $table->string('place_of_supply', 60)->nullable();
            $table->string('sac_code', 12)->nullable();
        });

        Schema::table('register_payments', function (Blueprint $table) {
            $table->string('firc_number', 80)->nullable();
            $table->date('firc_date')->nullable();
            $table->string('remittance_reference', 120)->nullable();
            $table->decimal('bank_charges', 14, 2)->nullable();
        });

        if (! DB::table('system_settings')->where('key', 'usd_billing')->exists()) {
            DB::table('system_settings')->insert([
                'key' => 'usd_billing',
                'value' => json_encode(['forex_charge_pct' => 2.5, 'lut_number' => null, 'lut_date' => null, 'sac_code' => null,
                    'place_of_supply' => 'Outside India', 'realisation_alert_days' => null, 'bank' => null]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('register_payments', fn (Blueprint $t) => $t->dropColumn(['firc_number', 'firc_date', 'remittance_reference', 'bank_charges']));
        Schema::table('patent_invoices_in', fn (Blueprint $t) => $t->dropColumn(['supply_type', 'rate_date', 'rate_source', 'rate_overridden', 'rate_override_reason', 'forex_charge_pct', 'forex_charge_amount', 'lut_number', 'lut_date', 'place_of_supply', 'sac_code']));
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn('billing_currency'));
        Schema::dropIfExists('exchange_rates');
    }
};
