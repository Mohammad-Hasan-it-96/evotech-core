<?php

namespace Modules\DeviceSubscriptions\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\InteractsWithSync;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\LinksMainPhones;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Proving the main phone (ADR 0011, 5c). A device id is not a secret, so it must never
 * be enough to take a shop's main seat, or to take that seat away. The proof is the
 * current sync token; the recovery code has its own test class.
 */
class DeviceSyncOwnerProofTest extends TestCase
{
    use InteractsWithSync;
    use LinksMainPhones;
    use RefreshDatabase;

    // --- The device id alone is no proof ---------------------------------------

    public function test_a_removed_member_cannot_take_the_main_seat_with_the_device_id(): void
    {
        $token = $this->openShop('owner');
        $this->shopOf('owner')->update(['device_allowance' => 3]);
        $member = $this->enrollMember($this->shopOf('owner'), 'member');
        $this->syncDelete("/api/v1/sync/devices/{$member->seat->uuid}", $token)->assertOk();

        $before = $this->everything();

        // The removed phone knows the main phone's device id. It has no token for it.
        $this->link('owner')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        // Its own old token is no proof either.
        $this->link('owner', $member->plaintext)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        $this->assertSame($before, $this->everything());
        $this->assertWorks($token);
    }

    public function test_a_join_code_cannot_turn_the_main_phone_into_a_member(): void
    {
        $token = $this->openShop('owner');
        $this->shopOf('owner')->update(['device_allowance' => 3]);
        $joinToken = $this->enrollment()->mintJoinToken($this->shopOf('owner'))->plaintext;

        $before = $this->everything();

        $this->syncPost('/api/v1/sync/enroll', ['join_token' => $joinToken, 'device_id' => $this->deviceId('owner')])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        $this->assertSame($before, $this->everything());
        $this->assertWorks($token);

        // The join code was not used up: the right phone can still join with it.
        $this->syncPost('/api/v1/sync/enroll', ['join_token' => $joinToken, 'device_id' => $this->deviceId('member')])
            ->assertCreated()
            ->assertJsonPath('data.seat.role', 'member');
    }

    public function test_a_token_of_another_phone_is_no_proof(): void
    {
        $token = $this->openShop('owner');
        $this->shopOf('owner')->update(['device_allowance' => 3]);
        $member = $this->enrollMember($this->shopOf('owner'), 'member');
        $stranger = $this->openShop('stranger');

        foreach ([$member->plaintext, $stranger, 'evosync_deadbeef_nothing'] as $wrong) {
            $this->link('owner', $wrong)
                ->assertForbidden()
                ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');
        }

        // The right token counts only for its own app.
        $this->link('owner', $token, body: ['app_name' => 'daftar_hesabat'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'SUBSCRIPTION_REQUIRED');

        $this->assertWorks($token);
    }

    // --- The current token is ---------------------------------------------------

    public function test_the_current_token_gives_a_new_one_in_the_same_shop(): void
    {
        $token = $this->openShop('owner');
        $this->sell($token, 'row-1');
        $seat = $this->mainSeatOf('owner');

        $response = $this->link('owner', $token)
            ->assertCreated()
            ->assertJsonPath('data.seat.uuid', $seat->uuid)
            ->assertJsonPath('data.seat.role', 'owner')
            ->assertJsonPath('data.business_uuid', $seat->business->uuid)
            ->assertJsonPath('data.recovered', false)
            ->assertJsonPath('data.bootstrap.cursor', 1);

        $this->assertSame(1, DeviceBusiness::query()->count());
        $this->assertSame(1, DeviceSeat::query()->count());
        $this->assertWorks($this->jsonString($response, 'data.sync_token'));
        $this->assertUnknown($token);
    }

    public function test_the_token_is_also_read_from_the_second_header(): void
    {
        $token = $this->openShop('owner');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/sync/business', [
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId('owner'),
        ], ['X-Sync-Token' => $token])->assertCreated();
    }

    public function test_a_shop_that_lost_its_licence_can_still_link_with_its_token(): void
    {
        $token = $this->openShop('owner');
        $this->licenceOf('owner')->update(['is_verified' => false]);

        $this->link('owner', $token)->assertCreated();
    }

    // --- Lost answers -----------------------------------------------------------

    public function test_a_first_link_can_be_repeated_while_its_answer_may_be_lost(): void
    {
        $this->licensedPhone('owner');
        $first = $this->jsonString($this->link('owner')->assertCreated(), 'data.sync_token');

        // Two lost answers in a row, and no second shop.
        $this->travel(7)->minutes();
        $second = $this->jsonString($this->link('owner')->assertCreated(), 'data.sync_token');
        $this->travel(7)->minutes();
        $third = $this->jsonString($this->link('owner')->assertCreated(), 'data.sync_token');

        $this->assertSame(1, DeviceBusiness::query()->count());
        $this->assertSame(1, DeviceSeat::query()->count());

        // A repeat does not start the 15 minutes again: they count from the first link.
        $this->travel(2)->minutes();
        $this->link('owner')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        $this->assertUnknown($first);
        $this->assertUnknown($second);
        $this->assertWorks($third);
    }

    public function test_a_first_link_cannot_be_repeated_once_its_token_was_used(): void
    {
        $token = $this->openShop('owner'); // links, and uses the token

        $this->link('owner')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');
        $this->assertWorks($token);
    }

    public function test_the_token_from_before_the_change_still_proves_after_two_lost_answers(): void
    {
        $token = $this->openShop('owner');

        $lost = $this->jsonString($this->link('owner', $token)->assertCreated(), 'data.sync_token');
        $this->travel(7)->minutes();
        $lostToo = $this->jsonString($this->link('owner', $token)->assertCreated(), 'data.sync_token');

        // The old token is a proof on this one route only. Everywhere else it is dead.
        $this->assertUnknown($token);

        $this->travel(7)->minutes();
        $arrived = $this->jsonString($this->link('owner', $token)->assertCreated(), 'data.sync_token');

        // 15 minutes after the first of these requests, it is over.
        $this->travel(2)->minutes();
        $this->link('owner', $token)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');

        $this->assertUnknown($lost);
        $this->assertUnknown($lostToo);
        $this->assertWorks($arrived);
    }

    public function test_the_old_token_stops_being_a_proof_once_the_new_one_was_used(): void
    {
        $token = $this->openShop('owner');
        $new = $this->jsonString($this->link('owner', $token)->assertCreated(), 'data.sync_token');
        $this->assertWorks($new);

        $this->link('owner', $token)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');
        $this->assertWorks($new);
    }

    public function test_only_a_first_link_can_be_repeated_without_a_token(): void
    {
        $token = $this->openShop('owner');
        $new = $this->jsonString($this->link('owner', $token)->assertCreated(), 'data.sync_token');

        // The new token was never used, exactly as after a first link. But this shop is
        // not new, so the device id alone must not open it.
        $this->link('owner')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'OWNER_PROOF_REQUIRED');
        $this->assertWorks($new);
    }

    // --- A removed phone is told so ----------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function tokenRoutes(): array
    {
        $id = '0198c0de-0000-7000-8000-000000000000';

        return [
            'pull' => ['GET', '/api/v1/sync/changes'],
            'push' => ['POST', '/api/v1/sync/changes'],
            'devices' => ['GET', '/api/v1/sync/devices'],
            'own device' => ['PATCH', '/api/v1/sync/devices/me'],
            'rename' => ['PATCH', "/api/v1/sync/devices/{$id}"],
            'revoke' => ['DELETE', "/api/v1/sync/devices/{$id}"],
            'mint' => ['POST', '/api/v1/sync/join-tokens'],
            'bootstrap' => ['POST', '/api/v1/sync/join-tokens/any/bootstrap'],
        ];
    }

    #[DataProvider('tokenRoutes')]
    public function test_every_token_route_tells_a_removed_phone_from_an_unknown_one(string $method, string $uri): void
    {
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');
        $this->enrollment()->revokeSeat($member->seat);

        $this->json($method, $uri, [], $this->bearer($member->plaintext))
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'DEVICE_REVOKED');

        $this->app['auth']->forgetGuards();
        $this->json($method, $uri, [], ['X-Sync-Token' => $member->plaintext])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'DEVICE_REVOKED');

        $this->app['auth']->forgetGuards();
        $this->json($method, $uri, [], $this->bearer('evosync_deadbeef_nothing'))
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->app['auth']->forgetGuards();
        $this->json($method, $uri)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_a_removed_phone_can_come_back_with_a_join_code(): void
    {
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');
        $this->enrollment()->revokeSeat($member->seat);
        $joinToken = $this->enrollment()->mintJoinToken($owner->seat->business)->plaintext;

        // It still sends its old token. The public route must not refuse it for that.
        $response = $this->syncPost('/api/v1/sync/enroll', [
            'join_token' => $joinToken,
            'device_id' => $this->deviceId('member'),
        ], $member->plaintext)->assertCreated();

        $this->assertWorks($this->jsonString($response, 'data.sync_token'));
        $this->assertUnknown($member->plaintext);
    }

    // --- The device id is shown only to its own phone -----------------------------

    public function test_the_device_list_shows_only_the_callers_own_device_id(): void
    {
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');

        foreach (['owner' => $owner, 'member' => $member] as $label => $caller) {
            $rows = $this->jsonArray($this->syncGet('/api/v1/sync/devices', $caller->plaintext)->assertOk(), 'data');
            $ids = array_column($rows, 'device_id', 'uuid');

            $this->assertCount(2, $ids);
            $this->assertSame($this->deviceId($label), $ids[$caller->seat->uuid]);
            $this->assertSame([$this->deviceId($label)], array_values(array_filter($ids)));
        }
    }
}
