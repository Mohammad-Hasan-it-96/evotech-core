<?php

namespace Modules\DeviceSubscriptions\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\DeviceSubscriptions\Domain\Contracts\DevicePushNotifier;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\InteractsWithSync;
use Tests\TestCase;

/**
 * `fcm_token` is accepted as an alias of `push_token` on the three sync endpoints
 * that store a seat's doorbell token. The shipped Fawateer build sends the
 * licensing field name (`fcm_token`) here, which was silently ignored: both seats
 * of a real business stored no token and the doorbell skipped them (2026-12-10).
 */
class DeviceSyncPushTokenAliasTest extends TestCase
{
    use InteractsWithSync;
    use RefreshDatabase;

    private RecordingPushNotifier $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new RecordingPushNotifier;
        $this->app->instance(DevicePushNotifier::class, $this->push);
    }

    private function seatToken(string $uuid): ?string
    {
        $token = DeviceSeat::query()->where('uuid', $uuid)->value('push_token');

        return is_string($token) ? $token : null;
    }

    public function test_owner_onboarding_stores_fcm_token_as_the_push_token(): void
    {
        $deviceId = $this->deviceId('owner-device');
        DeviceSubscription::factory()->active()->create(['app_name' => 'Fawateer', 'device_id' => $deviceId]);

        $response = $this->postJson('/api/v1/sync/business', [
            'app_name' => 'Fawateer',
            'device_id' => $deviceId,
            'fcm_token' => 'tok-owner',
        ])->assertCreated();

        $this->assertSame('tok-owner', $this->seatToken($this->jsonString($response, 'data.seat.uuid')));
    }

    public function test_enroll_stores_fcm_token_as_the_push_token(): void
    {
        $owner = $this->establishOwner();
        $minted = $this->enrollment()->mintJoinToken($owner->seat->business);

        $response = $this->postJson('/api/v1/sync/enroll', [
            'join_token' => $minted->plaintext,
            'device_id' => $this->deviceId('joiner'),
            'fcm_token' => 'tok-member',
        ])->assertCreated();

        $this->assertSame('tok-member', $this->seatToken($this->jsonString($response, 'data.seat.uuid')));
    }

    public function test_push_with_fcm_token_repairs_a_seat_and_the_doorbell_then_reaches_it(): void
    {
        // Both seats start with no token — the state found on production.
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');
        $change = ['row_uuid' => 'row-1', 'table_name' => 'invoices', 'authored_hlc' => 'hlc-001', 'payload' => []];

        // The owner pushes once with fcm_token: its own seat is repaired.
        $this->syncPost('/api/v1/sync/changes', ['changes' => [$change], 'fcm_token' => 'tok-owner'], $owner->plaintext)
            ->assertCreated();
        $this->assertSame('tok-owner', $this->seatToken($owner->seat->uuid));

        // The member's next sale now rings the owner.
        $this->push->data = [];
        $this->syncPost('/api/v1/sync/changes', [
            'changes' => [['row_uuid' => 'row-2', 'table_name' => 'invoices', 'authored_hlc' => 'hlc-002', 'payload' => []]],
        ], $member->plaintext)->assertCreated();

        $this->assertCount(1, $this->push->data);
        $this->assertSame('tok-owner', $this->push->data[0]['token']);
        $this->assertSame('sync', $this->push->data[0]['type']);
    }

    public function test_push_token_wins_when_both_fields_are_sent(): void
    {
        $owner = $this->establishOwner();
        $change = ['row_uuid' => 'row-1', 'table_name' => 'invoices', 'authored_hlc' => 'hlc-001', 'payload' => []];

        $this->syncPost('/api/v1/sync/changes', [
            'changes' => [$change],
            'push_token' => 'tok-documented',
            'fcm_token' => 'tok-alias',
        ], $owner->plaintext)->assertCreated();

        $this->assertSame('tok-documented', $this->seatToken($owner->seat->uuid));
    }
}
