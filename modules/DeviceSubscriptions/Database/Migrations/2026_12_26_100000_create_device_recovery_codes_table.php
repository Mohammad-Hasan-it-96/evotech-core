<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One-time recovery codes for a shop's main phone (ADR 0011, 5c).
 *
 * Staff create a code in the dashboard, and the phone that sends it becomes the main
 * phone of this shop. Only the newest row of a shop can be used, so creating a code
 * cancels the one before it.
 *
 * `code_hash` is an HMAC made with the app key, not a plain hash: 8 characters are
 * few enough to guess offline from a copy of this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_recovery_codes', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('device_business_id')
                ->constrained('device_businesses')
                ->cascadeOnDelete();

            $table->string('code_hash', 64)->unique();
            $table->timestamp('expires_at');

            // Written by the first phone that uses the code. The same phone may send
            // the code again for a few minutes, in case our answer got lost.
            $table->timestamp('used_at')->nullable();
            $table->string('used_by_device_id', 200)->nullable();

            // The staff account's uuid. No foreign key: users belong to another module.
            $table->string('created_by', 36)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_recovery_codes');
    }
};
