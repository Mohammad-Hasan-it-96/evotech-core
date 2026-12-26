<?php

namespace Modules\DeviceSubscriptions\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\DeviceSubscriptions\Domain\Contracts\DevicePushNotifier;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\InteractsWithSync;
use Tests\TestCase;

/**
 * `PATCH /sync/devices/me` (ADR 0011, 9a): a phone stores its own push token
 * without sending a change. Pins that it works for every role, that it can only
 * ever touch the calling seat, and that a refused call leaves the old token alone.
 */
class DeviceSyncOwnDeviceTest extends TestCase
{
    use InteractsWithSync;
    use RefreshDatabase;

    private const URI = '/api/v1/sync/devices/me';

    private RecordingPushNotifier $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new RecordingPushNotifier;
        $this->app->instance(DevicePushNotifier::class, $this->push);
    }

    private function storedToken(DeviceSeat $seat): ?string
    {
        return DeviceSeat::query()->whereKey($seat->id)->firstOrFail()->push_token;
    }

    public function test_a_phone_that_never_sends_a_change_can_still_be_rung(): void
    {
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');

        // The member only watches: it has no token, so nobody can wake it yet.
        $this->syncPatch(self::URI, ['push_token' => 'tok-member'], $member->plaintext)
            ->assertOk()
            ->assertExactJson(['data' => [
                'uuid' => $member->seat->uuid,
                'push_token_saved' => true,
            ]]);

        // Saving a token is not a change, so it wakes nobody.
        $this->assertCount(0, $this->push->data);

        // The next sale on the main phone rings the member.
        $this->syncPost('/api/v1/sync/changes', ['changes' => [[
            'row_uuid' => 'row-1',
            'table_name' => 'invoices',
            'authored_hlc' => 'hlc-001',
        ]]], $owner->plaintext)->assertCreated();

        $this->assertSame(['tok-member'], array_column($this->push->data, 'token'));
    }

    public function test_the_main_phone_can_replace_its_token(): void
    {
        $owner = $this->establishOwner();
        $owner->seat->forceFill(['push_token' => 'tok-old'])->save();

        $this->syncPatch(self::URI, ['push_token' => 'tok-new'], $owner->plaintext)->assertOk();

        $this->assertSame('tok-new', $this->storedToken($owner->seat));
    }

    public function test_only_the_calling_seat_changes(): void
    {
        $owner = $this->establishOwner();
        $owner->seat->forceFill(['push_token' => 'tok-owner'])->save();
        $member = $this->enrollMember($owner->seat->business, 'member');

        // The seat comes from the sync token. Naming another seat has no effect.
        $this->syncPatch(self::URI, [
            'push_token' => 'tok-member',
            'uuid' => $owner->seat->uuid,
            'device_id' => $owner->seat->device_id,
        ], $member->plaintext)
            ->assertOk()
            ->assertJsonPath('data.uuid', $member->seat->uuid);

        $this->assertSame('tok-member', $this->storedToken($member->seat));
        $this->assertSame('tok-owner', $this->storedToken($owner->seat));
    }

    public function test_a_refused_call_keeps_the_old_token(): void
    {
        $owner = $this->establishOwner();
        $owner->seat->forceFill(['push_token' => 'tok-old'])->save();

        $refused = [
            'missing' => [],
            'empty' => ['push_token' => ''],
            'too long' => ['push_token' => str_repeat('t', 256)],
            // The alias is only for the routes the shipped build already calls.
            'the licensing name' => ['fcm_token' => 'tok-new'],
        ];

        foreach ($refused as $case => $body) {
            $this->assertSame(422, $this->syncPatch(self::URI, $body, $owner->plaintext)->status(), $case);
            $this->assertSame('tok-old', $this->storedToken($owner->seat), $case);
        }
    }

    public function test_it_needs_a_live_seat(): void
    {
        $owner = $this->establishOwner();
        $member = $this->enrollMember($owner->seat->business, 'member');

        $this->patchJson(self::URI, ['push_token' => 'tok'])->assertUnauthorized();

        $this->enrollment()->revokeSeat($member->seat);
        $this->syncPatch(self::URI, ['push_token' => 'tok'], $member->plaintext)->assertUnauthorized();

        $this->assertNull($this->storedToken($member->seat));
    }
}
