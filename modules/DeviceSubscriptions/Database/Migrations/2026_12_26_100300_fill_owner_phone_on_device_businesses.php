<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/*
 * Give the shops that already exist their own copy of the phone number (ADR 0011, 5c).
 *
 * The number comes from the licensing row of the shop's main phone. Idempotent: a shop
 * that has a number keeps it. A shop without one stays null, and staff must enter a
 * number before they can create a recovery code for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('device_businesses')
            ->whereNull('owner_phone')
            ->select('id')
            ->chunkById(100, function ($businesses): void {
                foreach ($businesses as $business) {
                    $phone = DB::table('device_seats')
                        ->join('device_subscriptions', function (JoinClause $join): void {
                            $join->on('device_subscriptions.device_id', '=', 'device_seats.device_id')
                                ->on('device_subscriptions.app_name', '=', 'device_seats.app_name');
                        })
                        ->where('device_seats.device_business_id', $business->id)
                        ->where('device_seats.role', 'owner')
                        ->whereNull('device_seats.revoked_at')
                        ->value('device_subscriptions.phone');

                    if (is_string($phone) && $phone !== '') {
                        DB::table('device_businesses')
                            ->where('id', $business->id)
                            ->update(['owner_phone' => $phone]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: rolling back the column removes the numbers with it.
    }
};
