<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What the lost-answer rules need to know about a seat's token (ADR 0011, 5c).
 *
 * The server can change a token while the answer never reaches the phone. For a few
 * minutes the phone may then send the same request again:
 *
 *   - `previous_token_hash` — the token from before the change, which still proves the
 *     main phone on POST /sync/business (and nowhere else);
 *   - `token_changed_at` — when the first of these requests came in. Null means that
 *     the seat still has its first token;
 *   - `token_first_used_at` — null while the current token has never been used. The
 *     existing `last_used_at` cannot say this: it is also set when a token is made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_seats', function (Blueprint $table): void {
            $table->string('previous_token_hash', 64)->nullable()->after('token_hash');
            $table->timestamp('token_changed_at')->nullable()->after('previous_token_hash');
            $table->timestamp('token_first_used_at')->nullable()->after('token_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('device_seats', function (Blueprint $table): void {
            $table->dropColumn(['previous_token_hash', 'token_changed_at', 'token_first_used_at']);
        });
    }
};
