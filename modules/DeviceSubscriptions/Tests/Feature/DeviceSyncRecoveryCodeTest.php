<?php

namespace Modules\DeviceSubscriptions\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Audit\Domain\Models\AuditLog;
use Modules\DeviceSubscriptions\Application\Services\DeviceSubscriptionService;
use Modules\DeviceSubscriptions\Application\Support\RecoveryCodeGenerator;
use Modules\DeviceSubscriptions\Domain\Contracts\DevicePushNotifier;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceJoinToken;
use Modules\DeviceSubscriptions\Domain\Models\DeviceRecoveryCode;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\InteractsWithSync;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\LinksMainPhones;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Using a recovery code on `POST /sync/business` (ADR 0011, 5c): the same phone after a
 * reinstall, or a new handset that takes over the shop. The staff side has its own
 * test class.
 */
class DeviceSyncRecoveryCodeTest extends TestCase
{
    use InteractsWithSync;
    use LinksMainPhones;
    use RefreshDatabase;

    // --- The same phone after a reinstall -----------------------------------------

    public function test_a_reinstalled_main_phone_gets_its_shop_back(): void
    {
        $token = $this->openShop('owner');
        $this->sell($token, 'row-1');
        $seat = $this->mainSeatOf('owner');
        $code = $this->codeFor('owner');

        $response = $this->link('owner', code: $code, body: ['name' => 'Samsung A12', 'push_token' => 'tok-new'])
            ->assertCreated()
            ->assertJsonPath('data.seat.uuid', $seat->uuid)
            ->assertJsonPath('data.seat.role', 'owner')
            ->assertJsonPath('data.seat.device_id', $this->deviceId('owner'))
            ->assertJsonPath('data.seat.name', 'Samsung A12')
            ->assertJsonPath('data.business_uuid', $seat->business->uuid)
            ->assertJsonPath('data.device_allowance', 1)
            ->assertJsonPath('data.recovered', true)
            ->assertJsonPath('data.bootstrap.cursor', 1)
            ->assertJsonPath('data.bootstrap.snapshot_url', null);

        $this->assertSame(1, DeviceBusiness::query()->count());
        $this->assertSame(1, DeviceSeat::query()->count());
        $this->assertSame('tok-new', $seat->refresh()->push_token);

        // The token of the old install is dead, also as a proof.
        $this->assertUnknown($token);
        $this->link('owner', $token)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');
        $this->assertWorks($this->jsonString($response, 'data.sync_token'));

        // The licence did not move, so nothing was lost.
        $licence = $this->licenceOf('owner');
        $this->assertTrue($licence->isActive());
        $this->assertSame('yearly', $licence->plan_id);
    }

    public function test_the_owners_name_for_the_phone_survives_a_recovery(): void
    {
        $this->openShop('owner');
        $this->enrollment()->renameSeat($this->mainSeatOf('owner'), 'المالك');

        $this->link('owner', code: $this->codeFor('owner'), body: ['name' => 'Samsung A12'])
            ->assertCreated()
            ->assertJsonPath('data.seat.name', 'المالك');
    }

    // --- What the shop types --------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function writtenCodes(): array
    {
        return [
            'small letters' => ['k7mq4xrt'],
            'spaces and dashes' => [' K7MQ - 4XRT '],
            'Arabic digits' => ['K٧MQ٤XRT'],
            'Persian digits' => ['K۷MQ۴XRT'],
            'copied from an Arabic chat' => ["\u{200F}\u{202A}K7MQ-4XRT\u{202C}\u{200F}"],
        ];
    }

    #[DataProvider('writtenCodes')]
    public function test_the_code_is_read_as_people_write_it(string $typed): void
    {
        $this->openShop('owner');
        $this->codeFor('owner');
        // Real codes are random. This one has digits, to try the Arabic ones too.
        DeviceRecoveryCode::query()->sole()->update(['code_hash' => app(RecoveryCodeGenerator::class)->hash('K7MQ4XRT')]);

        $this->link('owner', code: $typed)->assertCreated();
    }

    // --- A new handset ----------------------------------------------------------------

    public function test_a_new_handset_becomes_the_main_phone_and_the_old_one_is_closed(): void
    {
        $oldToken = $this->openShop('old');
        $this->sell($oldToken, 'row-1');
        $shop = $this->shopOf('old');

        // The shop's plan covers one phone. A move needs no free place.
        $this->assertSame(1, $shop->device_allowance);

        $response = $this->link('new', code: $this->codeFor('old'), body: ['name' => 'Redmi 12'])
            ->assertCreated()
            ->assertJsonPath('data.seat.role', 'owner')
            ->assertJsonPath('data.seat.device_id', $this->deviceId('new'))
            ->assertJsonPath('data.seat.name', 'Redmi 12')
            ->assertJsonPath('data.business_uuid', $shop->uuid)
            ->assertJsonPath('data.recovered', true)
            ->assertJsonPath('data.bootstrap.cursor', 1);
        $newToken = $this->jsonString($response, 'data.sync_token');

        // Its own node id, so it receives what the old phone sold.
        $this->assertSame(DeviceSeat::nodeIdFor($this->deviceId('new')), $this->mainSeatOf('new')->node_id);
        $pull = $this->syncGet('/api/v1/sync/changes?cursor=0', $newToken)->assertOk();
        $this->assertSame(['row-1'], array_column($this->jsonArray($pull, 'data'), 'row_uuid'));

        // One active owner seat, and it can do the owner's work.
        $this->assertSame(1, $shop->seats()->active()->where('role', 'owner')->count());
        $this->syncPost('/api/v1/sync/join-tokens', [], $newToken)->assertCreated();

        // The old phone is a removed member now, and is told so.
        $this->assertRemoved($oldToken);
        $this->link('old', $oldToken)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'SUBSCRIPTION_REQUIRED');
        $this->assertSame(DeviceSeat::ROLE_MEMBER, DeviceSeat::query()->where('device_id', $this->deviceId('old'))->sole()->role);
        $this->syncGet('/api/v1/sync/devices', $newToken)
            ->assertOk()
            ->assertJsonPath('meta.seats_used', 1)
            ->assertJsonCount(2, 'data');
    }

    public function test_the_licence_follows_the_shop_to_the_new_phone(): void
    {
        $this->openShop('old', ['full_name' => 'أبو أحمد', 'phone' => '0999111222']);
        $ends = $this->shopOf('old')->expires_at;
        $this->assertNotNull($ends);

        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        // This handset never registered before, so its row is new.
        $new = $this->licenceOf('new');
        $this->assertSame($this->shopOf('new')->id, $new->business_id);
        $this->assertTrue($new->isActive());
        $this->assertSame('yearly', $new->plan_id);
        $this->assertEquals($ends, $new->expires_at);
        $this->assertSame('أبو أحمد', $new->full_name);
        $this->assertSame('0999111222', $new->phone);

        // The old phone keeps its link, but no licence and no reminders.
        $old = $this->licenceOf('old');
        $this->assertSame($this->shopOf('new')->id, $old->business_id);
        $this->assertFalse($old->is_verified);
        $this->assertNull($old->plan_id);
        $this->assertNull($old->expires_at);
        $this->assertNull($old->fcm_token);

        $this->assertVerified('new', 1);
        $this->assertVerified('old', 0);

        // A renewal on the new phone reaches the whole shop.
        app(DeviceSubscriptionService::class)->activate($new, 'half_year');
        $this->assertSame('half_year', $this->shopOf('new')->plan_id);
    }

    public function test_a_shop_on_a_trial_moves_too(): void
    {
        $trialEnds = Carbon::now()->addDays(20)->startOfSecond();
        $this->openShop('old', ['plan_id' => null, 'expires_at' => $trialEnds, 'trial_expires_at' => $trialEnds]);

        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $this->assertTrue($this->licenceOf('new')->isOnTrial());
        $this->assertEquals($trialEnds, $this->licenceOf('new')->expires_at);

        // A row that had a trial must keep an end date, or it would read as lifetime.
        $old = $this->licenceOf('old');
        $this->assertFalse($old->isActive());
        $this->assertEquals($trialEnds, $old->expires_at);
    }

    public function test_the_name_and_number_of_a_registered_handset_stay(): void
    {
        $this->openShop('old', ['full_name' => 'أبو أحمد', 'phone' => '0999111222']);
        DeviceSubscription::factory()->create([
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId('new'),
            'full_name' => 'أحمد',
            'phone' => '0933444555',
            'fcm_token' => 'fcm-new',
        ]);

        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $new = $this->licenceOf('new');
        $this->assertSame('أحمد', $new->full_name);
        $this->assertSame('0933444555', $new->phone);
        $this->assertSame('fcm-new', $new->fcm_token);

        // The number for codes belongs to the shop and does not move with the phone.
        $this->assertSame('0999111222', $this->shopOf('new')->owner_phone);
    }

    public function test_a_plan_paid_on_the_new_phone_is_not_lost(): void
    {
        $this->openShop('old');
        $this->shopOf('old')->update(['expires_at' => Carbon::now()->subMonth()]);

        // The customer paid on the new handset first, and asked for the old data later.
        $new = $this->licensedPhone('new');

        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $shop = $this->shopOf('new');
        $this->assertTrue($shop->isActive());
        $this->assertTrue($new->refresh()->isActive());
        $this->assertNotNull($shop->expires_at);
        $this->assertEquals($shop->expires_at, $new->expires_at);
        $this->assertVerified('new', 1);
    }

    public function test_a_shorter_plan_or_a_trial_on_the_new_phone_does_not_replace_the_shops_plan(): void
    {
        $this->openShop('old');
        $ends = $this->shopOf('old')->expires_at;
        $this->licensedPhone('new', ['plan_id' => 'half_year', 'expires_at' => Carbon::now()->addMonth()]);
        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $this->assertSame('yearly', $this->shopOf('new')->plan_id);
        $this->assertNotNull($ends);
        $this->assertEquals($ends, $this->licenceOf('new')->expires_at);

        // A fresh handset's trial must not give an ended shop a free month.
        $this->shopOf('new')->update(['expires_at' => Carbon::now()->subMonth()]);
        $trial = ['plan_id' => null, 'expires_at' => Carbon::now()->addMonth(), 'trial_expires_at' => Carbon::now()->addMonth()];
        $this->licensedPhone('third', $trial);
        $this->link('third', code: $this->codeFor('new'))->assertCreated();

        $this->assertFalse($this->shopOf('third')->isActive());
        $this->assertVerified('third', 0);
    }

    public function test_a_shop_whose_subscription_ended_gets_its_data_and_stays_locked(): void
    {
        $token = $this->openShop('old');
        $this->sell($token, 'row-1');
        $this->shopOf('old')->update(['expires_at' => Carbon::now()->subDay()]);
        $this->licenceOf('old')->update(['expires_at' => Carbon::now()->subDay()]);

        $response = $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $pull = $this->syncGet('/api/v1/sync/changes?cursor=0', $this->jsonString($response, 'data.sync_token'))->assertOk();
        $this->assertSame(['row-1'], array_column($this->jsonArray($pull, 'data'), 'row_uuid'));
        $this->assertVerified('new', 0);
    }

    public function test_a_member_of_the_shop_becomes_its_main_phone(): void
    {
        $oldToken = $this->openShop('old');
        $this->shopOf('old')->update(['device_allowance' => 3]);
        $member = $this->enrollMember($this->shopOf('old'), 'member');

        $response = $this->link('member', code: $this->codeFor('old'))
            ->assertCreated()
            ->assertJsonPath('data.seat.uuid', $member->seat->uuid)
            ->assertJsonPath('data.seat.role', 'owner');

        $this->assertSame(2, DeviceSeat::query()->count());
        $this->assertSame(1, $this->shopOf('member')->activeSeatCount());
        $this->assertWorks($this->jsonString($response, 'data.sync_token'));
        $this->assertRemoved($oldToken);
    }

    public function test_the_old_phone_can_come_back_as_a_member(): void
    {
        $this->openShop('old');
        $this->shopOf('old')->update(['device_allowance' => 2]);
        $newToken = $this->jsonString($this->link('new', code: $this->codeFor('old'))->assertCreated(), 'data.sync_token');

        $joinToken = $this->jsonString($this->syncPost('/api/v1/sync/join-tokens', [], $newToken)->assertCreated(), 'data.join_token');
        $response = $this->syncPost('/api/v1/sync/enroll', ['join_token' => $joinToken, 'device_id' => $this->deviceId('old')])
            ->assertCreated()
            ->assertJsonPath('data.seat.role', 'member');

        $this->assertWorks($this->jsonString($response, 'data.sync_token'));
        $this->assertVerified('old', 1);
        $this->assertSame($this->shopOf('new')->id, $this->licenceOf('old')->business_id);

        // It is a member again, so it cannot open a shop of its own on the old plan.
        $this->link('old')->assertForbidden()->assertJsonPath('error.code', 'SUBSCRIPTION_REQUIRED');
    }

    public function test_a_join_code_made_before_the_move_stops_working(): void
    {
        $oldToken = $this->openShop('old');
        $this->shopOf('old')->update(['device_allowance' => 3]);
        $joinToken = $this->jsonString($this->syncPost('/api/v1/sync/join-tokens', [], $oldToken)->assertCreated(), 'data.join_token');

        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        $this->syncPost('/api/v1/sync/enroll', ['join_token' => $joinToken, 'device_id' => $this->deviceId('thief')])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_JOIN_TOKEN');
    }

    public function test_a_shop_without_a_main_phone_gets_one_again(): void
    {
        // What a join code could do to a shop before 5c.
        $this->openShop('owner');
        $shop = $this->shopOf('owner');
        $this->mainSeatOf('owner')->update(['role' => DeviceSeat::ROLE_MEMBER]);

        $this->link('owner', code: $this->codeFor('owner'))
            ->assertCreated()
            ->assertJsonPath('data.business_uuid', $shop->uuid)
            ->assertJsonPath('data.seat.role', 'owner');
        $this->assertSame(1, DeviceSeat::query()->count());
    }

    // --- The phone already has another shop ---------------------------------------------

    public function test_an_empty_shop_opened_by_mistake_is_closed(): void
    {
        $this->openShop('old');
        $realShop = $this->shopOf('old');
        $strayToken = $this->openShop('new');
        $strayShop = $this->shopOf('new');
        $strayJoin = $this->enrollment()->mintJoinToken($strayShop)->plaintext;

        $response = $this->link('new', code: $this->codeFor('old'))
            ->assertCreated()
            ->assertJsonPath('data.business_uuid', $realShop->uuid);
        $token = $this->jsonString($response, 'data.sync_token');
        $this->assertWorks($token);

        // The next link stays in the real shop instead of going back to the empty one.
        $this->link('new', $token)->assertCreated()->assertJsonPath('data.business_uuid', $realShop->uuid);
        $this->assertSame($realShop->id, $this->shopOf('new')->id);
        $this->assertSame($realShop->id, $this->licenceOf('new')->business_id);

        // Support can still find the closed shop.
        $audit = AuditLog::query()->where('action', 'device_recovery_code.used')->sole();
        $this->assertSame([$strayShop->uuid], $audit->context['left_shops'] ?? null);

        // Nobody is left in the empty shop, and nobody can enter it any more.
        $this->assertRemoved($strayToken);
        $this->assertSame(0, $strayShop->activeSeatCount());
        $this->syncPost('/api/v1/sync/enroll', ['join_token' => $strayJoin, 'device_id' => $this->deviceId('late')])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_JOIN_TOKEN');
    }

    public function test_a_phone_that_leads_another_shop_with_other_phones_is_refused(): void
    {
        $oldToken = $this->openShop('old');
        $otherToken = $this->openShop('new');
        $this->shopOf('new')->update(['device_allowance' => 3]);
        $colleague = $this->enrollMember($this->shopOf('new'), 'colleague');
        $code = $this->codeFor('old');

        $before = $this->everything();

        $this->link('new', code: $code)
            ->assertConflict()
            ->assertJsonPath('error.code', 'OWNS_ANOTHER_SHOP');

        $this->assertSame($before, $this->everything());
        $this->assertWorks($oldToken);
        $this->assertWorks($otherToken);
        $this->assertWorks($colleague->plaintext);

        // The code stays usable. Without the other phone, it works.
        $this->syncDelete("/api/v1/sync/devices/{$colleague->seat->uuid}", $otherToken)->assertOk();
        $this->link('new', code: $code)->assertCreated();
    }

    // --- Refused codes ------------------------------------------------------------------

    public function test_a_wrong_code_changes_nothing_even_next_to_a_valid_token(): void
    {
        $token = $this->openShop('owner');
        $this->codeFor('owner');
        $seat = $this->mainSeatOf('owner');

        foreach (['AAAAAAAA', '-', 'رمز', str_repeat('A', 200)] as $wrong) {
            $before = $this->everything();
            $this->link('owner', code: $wrong)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
            $this->assertSame($before, $this->everything());
        }

        // A code decides alone: the valid token in the same request is not used.
        $this->link('owner', $token, 'AAAAAAAA')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->assertSame($seat->token_hash, $seat->refresh()->token_hash);
        $this->assertWorks($token);
    }

    public function test_an_empty_code_counts_as_no_code(): void
    {
        $this->licensedPhone('owner');

        foreach (['', '   ', null] as $empty) {
            $this->link('owner', body: ['recovery_code' => $empty])
                ->assertCreated()
                ->assertJsonPath('data.recovered', false);
        }

        $this->assertSame(1, DeviceBusiness::query()->count());
    }

    public function test_a_code_works_once(): void
    {
        $this->openShop('old');
        $code = $this->codeFor('old');
        $token = $this->jsonString($this->link('new', code: $code)->assertCreated(), 'data.sync_token');

        // Two phones with the same code: the second one is refused.
        $this->link('other', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->assertWorks($token);

        // Its own phone is refused too, once we know that the answer arrived.
        $this->link('new', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->assertWorks($token);
    }

    public function test_a_code_is_used_up_even_right_after_another_new_token(): void
    {
        $token = $this->openShop('owner');
        $code = $this->codeFor('owner');
        $this->link('owner', $token)->assertCreated();

        $this->link('owner', code: $code)->assertCreated();

        $this->assertFalse(DeviceRecoveryCode::query()->sole()->isOpen());
        $this->link('other', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
    }

    public function test_the_same_phone_can_repeat_its_code_while_the_answer_may_be_lost(): void
    {
        $this->openShop('old');
        $code = $this->codeFor('old');
        $lost = $this->jsonString($this->link('new', code: $code)->assertCreated(), 'data.sync_token');

        // Without the code, the device id opens nothing in this time.
        $this->link('new')->assertForbidden()->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        $this->travel(7)->minutes();
        $repeat = $this->link('new', code: $code)->assertCreated()->assertJsonPath('data.recovered', true);
        $lostToo = $this->jsonString($repeat, 'data.sync_token');
        $this->link('other', code: $code)->assertStatus(422);

        $this->travel(7)->minutes();
        $arrived = $this->jsonString($this->link('new', code: $code)->assertCreated(), 'data.sync_token');

        $this->travel(2)->minutes();
        $this->link('new', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');

        $this->assertUnknown($lost);
        $this->assertUnknown($lostToo);
        $this->assertWorks($arrived);
        $this->assertSame(1, $this->shopOf('new')->activeSeatCount());
    }

    public function test_a_code_ends_after_a_day(): void
    {
        $this->openShop('owner');
        $code = $this->codeFor('owner');

        $this->travel(24)->hours();
        $this->link('owner', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');

        $code = $this->codeFor('owner');
        $this->travel(23)->hours();
        $this->link('owner', code: $code)->assertCreated();
    }

    public function test_a_new_code_cancels_the_one_before_it(): void
    {
        $this->openShop('old');
        $first = $this->codeFor('old');
        $second = $this->codeFor('old');

        $this->link('new', code: $first)->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->link('new', code: $second)->assertCreated();

        // Also for the phone that used it: support made a new code to take the shop back.
        $third = $this->codeFor('new');
        $this->link('new', code: $second)->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->link('old', code: $third)->assertCreated();
    }

    public function test_a_code_opens_only_its_own_app(): void
    {
        $this->openShop('owner');
        $code = $this->codeFor('owner');

        $this->link('new', code: $code, body: ['app_name' => 'daftar_hesabat'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->link('new', code: $code)->assertCreated();
    }

    public function test_the_shared_fallback_id_can_never_become_a_main_phone(): void
    {
        $this->openShop('owner');
        $code = $this->codeFor('owner');
        $hashedFallback = hash('sha256', 'accounting_book_fallback_accounting_book_app');

        foreach ([DeviceSubscription::FALLBACK_DEVICE_ID, $hashedFallback] as $shared) {
            $this->link('owner', code: $code, body: ['device_id' => $shared])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'FALLBACK_DEVICE_REJECTED');
        }

        $this->link('owner', code: $code)->assertCreated();
    }

    // --- Two phones at the same moment ------------------------------------------------------

    public function test_only_one_of_two_phones_can_use_the_same_code(): void
    {
        $token = $this->openShop('old');
        $code = $this->codeFor('old');
        $before = $this->everything();

        // The other phone was faster: it used the code while we waited for the lock.
        $this->whenTheShopIsLocked(fn () => DeviceRecoveryCode::query()->update([
            'used_at' => Carbon::now(),
            'used_by_device_id' => $this->deviceId('faster'),
        ]));

        $this->link('new', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');

        $this->assertSame($before, $this->everything());
        $this->assertWorks($token);
    }

    public function test_a_join_code_that_stops_while_a_phone_waits_lets_nobody_in(): void
    {
        $token = $this->openShop('owner');
        $this->shopOf('owner')->update(['device_allowance' => 3]);
        $joinToken = $this->jsonString($this->syncPost('/api/v1/sync/join-tokens', [], $token)->assertCreated(), 'data.join_token');
        $before = $this->everything();

        $this->whenTheShopIsLocked(fn () => DeviceJoinToken::query()->update(['expires_at' => Carbon::now()]));

        $this->syncPost('/api/v1/sync/enroll', ['join_token' => $joinToken, 'device_id' => $this->deviceId('thief')])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_JOIN_TOKEN');
        $this->assertSame($before, $this->everything());
    }

    /**
     * Do this in the moment between the first look at a code and our turn on the shop,
     * as another request would. The refusal rolls it back again.
     *
     * @param  Closure(): mixed  $change
     */
    private function whenTheShopIsLocked(Closure $change): void
    {
        DeviceBusiness::retrieved(function () use ($change): void {
            $change();
        });
    }

    // --- Limited tries --------------------------------------------------------------------

    public function test_after_five_wrong_codes_even_the_right_one_must_wait(): void
    {
        $this->openShop('owner');
        $code = $this->codeFor('owner');

        foreach (range(1, 5) as $try) {
            $this->link('owner', code: "WRNG{$try}AAA")->assertStatus(422);
        }

        // Refused tries are not counted again, so the wait does not get longer.
        foreach (range(1, 3) as $try) {
            $this->link('owner', code: $code)
                ->assertTooManyRequests()
                ->assertJsonPath('error.code', 'RATE_LIMITED');
        }

        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->link('owner', code: $code)->assertCreated();
    }

    public function test_a_stranger_with_the_device_id_cannot_lock_the_shop_out(): void
    {
        $this->openShop('owner');
        $code = $this->codeFor('owner');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        foreach (range(1, 5) as $try) {
            $this->link('owner', code: "WRNG{$try}AAA")->assertStatus(422);
        }
        $this->link('owner', code: 'WRNG6AAA')->assertTooManyRequests();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
        $this->link('owner', code: $code)->assertCreated();
    }

    public function test_one_address_cannot_try_many_codes_with_many_device_ids(): void
    {
        $this->openShop('owner');

        foreach (range(1, 30) as $try) {
            $this->link("phone-{$try}", code: "WRNG{$try}AA")->assertStatus(422);
        }

        $this->link('phone-31', code: 'WRNG31AA')
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'RATE_LIMITED');

        // Linking without a code is not a guess and goes on.
        $this->licensedPhone('another');
        $this->link('another')->assertCreated();
    }

    public function test_right_codes_are_not_counted(): void
    {
        $this->openShop('owner');

        foreach (range(1, 7) as $time) {
            $this->link('owner', code: $this->codeFor('owner'))->assertCreated();
        }
    }

    // --- Side effects ------------------------------------------------------------------------

    public function test_the_old_phone_gets_no_expiry_reminder(): void
    {
        $push = new RecordingPushNotifier;
        $this->app->instance(DevicePushNotifier::class, $push);

        $this->openShop('old', ['fcm_token' => 'fcm-old', 'expires_at' => Carbon::now()->addDays(3)->addHour()]);
        DeviceSubscription::factory()->create([
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId('new'),
            'fcm_token' => 'fcm-new',
        ]);
        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        app(DeviceSubscriptionService::class)->sweepExpiryReminders();

        $this->assertSame(['fcm-new'], array_column($push->sent, 'token'));
    }

    public function test_the_use_is_in_the_audit_log_without_the_code(): void
    {
        $this->openShop('old');
        $shop = $this->shopOf('old');
        $code = $this->codeFor('old');
        $this->link('new', code: $code)->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device_recovery_code.used',
            'subject_type' => 'device_business',
            'subject_id' => $shop->uuid,
            'actor_type' => 'system',
            'context->device_id' => $this->deviceId('new'),
            'context->old_device_id' => $this->deviceId('old'),
        ]);

        $record = DeviceRecoveryCode::query()->sole();
        $this->assertSame($this->deviceId('new'), $record->used_by_device_id);
        $this->assertNotNull($record->used_at);
        $this->assertDatabaseMissing('audit_logs', ['context->code' => $code]);
    }

    private function assertVerified(string $label, int $expected): void
    {
        $this->postJson('/api/check_device', ['app_name' => 'Fawateer', 'device_id' => $this->deviceId($label)])
            ->assertOk()
            ->assertJsonPath('is_verified', $expected);
    }
}
