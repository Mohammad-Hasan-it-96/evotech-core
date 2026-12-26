<?php

namespace Modules\DeviceSubscriptions\Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Audit\Domain\Models\AuditLog;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceRecoveryCode;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\InteractsWithSync;
use Modules\DeviceSubscriptions\Tests\Feature\Concerns\LinksMainPhones;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The staff side of recovery (ADR 0011, 5c): who may create a code, which shop it is
 * for, and the only number it may be sent to.
 */
class DeviceShopStaffTest extends TestCase
{
    use InteractsWithSync;
    use LinksMainPhones;
    use RefreshDatabase;

    public function test_staff_create_a_code_and_see_where_it_must_go(): void
    {
        $token = $this->openShop('owner', ['phone' => '0999111222']);
        $this->sell($token, 'row-1');
        $this->travelTo(Carbon::now()->startOfSecond());

        $response = $this->createCode('owner')
            ->assertCreated()
            ->assertExactJsonStructure(['data' => [
                'code', 'expires_at', 'send_to', 'profile_phone', 'phones_differ', 'shop_is_empty',
            ]])
            ->assertJsonPath('data.expires_at', Carbon::now()->addDay()->toIso8601String())
            ->assertJsonPath('data.send_to', '0999111222')
            ->assertJsonPath('data.profile_phone', '0999111222')
            ->assertJsonPath('data.phones_differ', false)
            ->assertJsonPath('data.shop_is_empty', false);

        // People read it aloud and type it by hand: no 0/O and no 1/I.
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $this->jsonString($response, 'data.code'));

        // Creating a code changes nothing for the phones of the shop.
        $this->assertWorks($token);
    }

    public function test_the_code_is_stored_nowhere(): void
    {
        $this->openShop('owner', ['phone' => '0999111222']);
        $staff = $this->asStaff();

        $response = $this->postJson("/api/v1/device-subscriptions/{$this->licenceOf('owner')->uuid}/recovery-code");
        $code = $this->jsonString($response->assertCreated(), 'data.code');

        $record = DeviceRecoveryCode::query()->sole();
        $this->assertSame($staff->uuid, $record->created_by);
        $this->assertNull($record->used_at);

        // Not as text, and not as a plain hash: that could be found by trying all codes.
        $stored = json_encode([DB::table('device_recovery_codes')->get(), DB::table('audit_logs')->get()], JSON_THROW_ON_ERROR);
        foreach ([$code, hash('sha256', $code), hash('sha256', "device-recovery-code|{$code}")] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        $audit = AuditLog::query()->where('action', 'device_recovery_code.created')->sole();
        $this->assertSame('device_business', $audit->subject_type);
        $this->assertSame($this->shopOf('owner')->uuid, $audit->subject_id);
        $this->assertSame($staff->uuid, $audit->actor_id);
        $this->assertSame('0999111222', $audit->context['send_to'] ?? null);
    }

    public function test_only_staff_can_use_the_shop_actions(): void
    {
        $token = $this->openShop('owner');
        $row = "/api/v1/device-subscriptions/{$this->licenceOf('owner')->uuid}";

        // The token of the main phone itself is not a staff login.
        foreach ([null, $token] as $bearer) {
            $this->syncPost("{$row}/recovery-code", [], $bearer)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }

        $this->syncPatch("{$row}/shop-phone", ['phone' => '0944000000'], $token)->assertUnauthorized();
        $this->assertSame(0, DeviceRecoveryCode::query()->count());
    }

    // --- The number a code goes to -------------------------------------------------

    public function test_the_app_profile_cannot_change_where_a_code_goes(): void
    {
        $this->openShop('owner', ['phone' => '0999111222']);

        // This route is public: the device id is all it asks for.
        $this->postJson('/api/update_my_data', [
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId('owner'),
            'phone' => '0900666666',
        ])->assertOk();

        $this->createCode('owner')
            ->assertCreated()
            ->assertJsonPath('data.send_to', '0999111222')
            ->assertJsonPath('data.profile_phone', '0900666666')
            ->assertJsonPath('data.phones_differ', true);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function sameNumbers(): array
    {
        return [
            'spaces' => ['0999 111 222'],
            'dashes' => ['0999-111-222'],
            'Arabic digits' => ['٠٩٩٩١١١٢٢٢'],
            'no number in the profile' => [null],
        ];
    }

    #[DataProvider('sameNumbers')]
    public function test_the_same_number_written_differently_is_no_warning(?string $profilePhone): void
    {
        $this->openShop('owner', ['phone' => '0999111222']);
        $this->licenceOf('owner')->update(['phone' => $profilePhone]);

        $this->createCode('owner')
            ->assertCreated()
            ->assertJsonPath('data.profile_phone', $profilePhone)
            ->assertJsonPath('data.phones_differ', false);
    }

    public function test_two_numbers_in_arabic_digits_are_compared_too(): void
    {
        $this->openShop('owner', ['phone' => '٠٩٩٩١١١٢٢٢']);
        $this->licenceOf('owner')->update(['phone' => '٠٩٠٠٦٦٦٦٦٦']);

        $this->createCode('owner')->assertCreated()->assertJsonPath('data.phones_differ', true);
    }

    public function test_a_shop_without_a_number_needs_one_first(): void
    {
        $this->openShop('owner', ['phone' => null]);
        // A number that comes later is only in the profile.
        $this->licenceOf('owner')->update(['phone' => '0900666666']);

        $this->createCode('owner')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SHOP_PHONE_MISSING');
        $this->assertSame(0, DeviceRecoveryCode::query()->count());

        $this->changePhone('owner', '0999111222')->assertOk()->assertExactJson(['data' => ['shop_phone' => '0999111222']]);

        $this->createCode('owner')->assertCreated()->assertJsonPath('data.send_to', '0999111222');
    }

    public function test_a_new_number_stops_the_open_code(): void
    {
        $token = $this->openShop('owner', ['phone' => '0999111222']);
        $code = $this->codeFor('owner');

        // The same number again is not a change.
        $this->changePhone('owner', '0999111222')->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'device_business.phone_changed']);
        $this->assertTrue(DeviceRecoveryCode::query()->sole()->isOpen());

        $this->changePhone('owner', '0944000000')->assertOk();

        $this->link('owner', code: $code)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECOVERY_CODE');
        $this->assertWorks($token);
        $this->createCode('owner')->assertCreated()->assertJsonPath('data.send_to', '0944000000');

        $audit = AuditLog::query()->where('action', 'device_business.phone_changed')->sole();
        $this->assertSame($this->shopOf('owner')->uuid, $audit->subject_id);
        $this->assertSame('0999111222', $audit->context['from'] ?? null);
        $this->assertSame('0944000000', $audit->context['to'] ?? null);

        // The profile belongs to the customer.
        $this->assertSame('0999111222', $this->licenceOf('owner')->phone);
    }

    public function test_the_number_is_checked(): void
    {
        $this->openShop('owner', ['phone' => '0999111222']);

        foreach (['', '12345', str_repeat('9', 51)] as $bad) {
            $this->changePhone('owner', $bad)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonPath('error.details.0.field', 'phone');
        }

        $this->assertSame('0999111222', $this->shopOf('owner')->owner_phone);
        $this->changePhone('owner', str_repeat('9', 50))->assertOk();
    }

    // --- Which shop is meant ---------------------------------------------------------

    public function test_a_device_without_a_shop_has_no_code(): void
    {
        $this->licensedPhone('single');

        $this->createCode('single')->assertStatus(422)->assertJsonPath('error.code', 'SHOP_NOT_LINKED');
        $this->changePhone('single', '0999111222')->assertStatus(422)->assertJsonPath('error.code', 'SHOP_NOT_LINKED');

        $this->postJson('/api/v1/device-subscriptions/00000000-0000-0000-0000-000000000000/recovery-code')
            ->assertNotFound();
    }

    public function test_the_list_shows_which_devices_have_a_shop(): void
    {
        $this->openShop('owner');
        $this->licensedPhone('single');
        $this->asStaff();

        $hasShop = $this->getJson('/api/v1/device-subscriptions')->assertOk()->collect('data')->pluck('has_shop', 'device_id');

        $this->assertTrue($hasShop[$this->deviceId('owner')]);
        $this->assertFalse($hasShop[$this->deviceId('single')]);
    }

    public function test_every_phone_of_a_shop_leads_to_the_same_shop(): void
    {
        $this->openShop('old', ['phone' => '0999111222']);
        $shop = $this->shopOf('old');
        $shop->update(['device_allowance' => 3]);
        $this->enrollMember($shop, 'member');
        $this->link('new', code: $this->codeFor('old'))->assertCreated();

        // Support often finds the old phone first: it has the customer's name.
        foreach (['old', 'new', 'member'] as $phone) {
            $this->createCode($phone)->assertCreated()->assertJsonPath('data.send_to', '0999111222');
            $this->assertSame($shop->id, DeviceRecoveryCode::query()->latest('id')->firstOrFail()->device_business_id);
        }
    }

    public function test_a_main_phone_that_joined_another_shop_keeps_its_own(): void
    {
        $this->openShop('owner', ['phone' => '0999111222']);
        $this->openShop('other', ['phone' => '0944000000']);
        $otherShop = $this->shopOf('other');
        $otherShop->update(['device_allowance' => 3]);

        // Joining re-links the licensing row, so the row alone would mean the wrong shop.
        $this->enrollMember($otherShop, 'owner');
        $this->assertSame($otherShop->id, $this->licenceOf('owner')->business_id);

        $this->createCode('owner')->assertCreated()->assertJsonPath('data.send_to', '0999111222');
        $this->link('owner', code: $this->codeFor('owner'))
            ->assertCreated()
            ->assertJsonPath('data.business_uuid', $this->shopOf('owner')->uuid);
        $this->assertNotSame($otherShop->id, $this->shopOf('owner')->id);

        // The recovery also puts its licence back under its own shop.
        $this->assertSame($this->shopOf('owner')->id, $this->licenceOf('owner')->business_id);
    }

    public function test_an_empty_shop_is_a_warning(): void
    {
        // A new phone that opened a shop by mistake: the right shop is the old phone's.
        $this->openShop('new');

        $this->createCode('new')->assertCreated()->assertJsonPath('data.shop_is_empty', true);
    }

    // --- Shops from before 5c -----------------------------------------------------------

    public function test_the_migration_gives_old_shops_their_number(): void
    {
        $withPhone = $this->establishOwner(ownerLabel: 'with-phone')->seat->business;
        $this->licensedPhone('with-phone', ['phone' => '0999111222']);

        $withoutPhone = $this->establishOwner(ownerLabel: 'without-phone')->seat->business;
        $this->licensedPhone('without-phone', ['phone' => null]);

        $withoutLicence = $this->establishOwner(ownerLabel: 'without-licence')->seat->business;

        // The same phone in another app is another customer.
        $otherApp = $this->establishOwner('daftar_hesabat', 'other-app')->seat->business;
        $this->licensedPhone('other-app', ['phone' => '0911111111']);

        // Only the main phone's number counts, and a number that staff entered stays.
        $member = $this->establishOwner(ownerLabel: 'their-owner')->seat->business;
        $this->enrollMember($member, 'member');
        $this->licenceOf('member')->update(['phone' => '0922222222']);
        $entered = $this->establishOwner(ownerLabel: 'entered')->seat->business;
        $entered->forceFill(['owner_phone' => '0933333333'])->save();
        $this->licensedPhone('entered', ['phone' => '0900666666']);

        $migration = require base_path(
            'modules/DeviceSubscriptions/Database/Migrations/2026_12_26_100300_fill_owner_phone_on_device_businesses.php'
        );
        $this->assertInstanceOf(Migration::class, $migration);
        // Reflection because the base Migration class does not declare up(). Twice,
        // because running it again must change nothing.
        $up = new \ReflectionMethod($migration, 'up');
        $up->invoke($migration);
        $up->invoke($migration);

        $phone = fn (DeviceBusiness $business): ?string => $business->refresh()->owner_phone;
        $this->assertSame('0999111222', $phone($withPhone));
        $this->assertNull($phone($withoutPhone));
        $this->assertNull($phone($withoutLicence));
        $this->assertNull($phone($otherApp));
        $this->assertNull($phone($member));
        $this->assertSame('0933333333', $phone($entered));
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function changePhone(string $label, string $phone): TestResponse
    {
        $this->asStaff();

        return $this->patchJson("/api/v1/device-subscriptions/{$this->licenceOf($label)->uuid}/shop-phone", ['phone' => $phone]);
    }
}
