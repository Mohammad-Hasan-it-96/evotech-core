<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The shop's own copy of its phone number (ADR 0011, 5c).
 *
 * A recovery code hands over the whole shop, so the number it is sent to is part of
 * the proof. `device_subscriptions.phone` is not safe for that: the public
 * update_my_data changes it for anyone who knows the device_id. This copy is taken
 * when the shop is made, and only staff can change it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_businesses', function (Blueprint $table): void {
            $table->string('owner_phone', 50)->nullable()->after('app_name');
        });
    }

    public function down(): void
    {
        Schema::table('device_businesses', function (Blueprint $table): void {
            $table->dropColumn('owner_phone');
        });
    }
};
