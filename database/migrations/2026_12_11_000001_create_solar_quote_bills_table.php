<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electricity bills uploaded on the public Solar Quote page and what Claude
 * read from them (docs/solar-quote.md, "Upload your bill"). The file itself
 * is kept on the private disk, never under public/.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solar_quote_bills', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('solar_quote_id')->nullable()->index();
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedInteger('size');
            $table->char('sha256', 64)->index();
            $table->string('status', 20); // read | failed
            $table->json('data')->nullable();
            $table->json('summary')->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solar_quote_bills');
    }
};
