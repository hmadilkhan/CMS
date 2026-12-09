<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quotes from the public Solar Quote tool (docs/solar-quote.md).
 *
 * A row is written when the visitor finishes the contact step (status
 * `started`) and completed when they submit (`submitted`), so the sales team
 * also sees who sized a system and left. `estimate` is the full snapshot the
 * visitor saw, recomputed on the server at save time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solar_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            // Lets the visitor's own browser update its draft; never shown.
            $table->uuid('token')->unique();
            $table->string('status', 20)->default('started')->index();

            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 191)->index();
            $table->string('phone', 30)->nullable();

            $table->string('address', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 20)->nullable();
            $table->string('zip', 20)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();

            $table->string('roof_source', 20)->nullable();
            $table->json('roof_polygons')->nullable();
            $table->unsignedBigInteger('utility_company_id')->nullable();
            $table->decimal('monthly_bill', 10, 2)->nullable();
            $table->unsignedTinyInteger('day_share')->nullable();
            $table->string('coverage', 20)->nullable();
            $table->string('battery_tier', 20)->nullable();
            $table->unsignedBigInteger('inverter_type_id')->nullable();
            $table->unsignedBigInteger('module_type_id')->nullable();

            $table->unsignedInteger('panels')->nullable();
            $table->decimal('system_kw', 8, 2)->nullable();
            $table->unsignedInteger('production_kwh')->nullable();
            $table->decimal('battery_kwh', 6, 1)->nullable();
            $table->decimal('estimate_total', 12, 2)->nullable();
            $table->decimal('estimate_low', 12, 2)->nullable();
            $table->decimal('estimate_high', 12, 2)->nullable();
            $table->json('estimate')->nullable();

            $table->text('message')->nullable();
            $table->text('staff_notes')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solar_quotes');
    }
};
