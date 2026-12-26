<?php

namespace Modules\DeviceSubscriptions\Tests\Feature\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;
use Modules\Users\Domain\Models\User;

/**
 * Setup for the main-phone tests (ADR 0011, 5c): licensed phones that link over HTTP,
 * as the app does, and recovery codes that staff create over HTTP, as the dashboard
 * does. Use it together with {@see InteractsWithSync}.
 */
trait LinksMainPhones
{
    /**
     * A phone with a paid licence.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function licensedPhone(string $label, array $attributes = []): DeviceSubscription
    {
        return DeviceSubscription::factory()->active()->create(array_merge([
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId($label),
        ], $attributes));
    }

    /**
     * POST /sync/business as this phone.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<JsonResponse>
     */
    private function link(string $label, ?string $token = null, ?string $code = null, array $body = []): TestResponse
    {
        return $this->syncPost('/api/v1/sync/business', array_merge([
            'app_name' => 'Fawateer',
            'device_id' => $this->deviceId($label),
        ], $code !== null ? ['recovery_code' => $code] : [], $body), $token);
    }

    /**
     * A licensed phone that is the main phone of a new shop, and has used its token.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function openShop(string $label, array $attributes = []): string
    {
        $this->licensedPhone($label, $attributes);
        $token = $this->jsonString($this->link($label)->assertCreated(), 'data.sync_token');
        $this->assertWorks($token);

        return $token;
    }

    /**
     * Create a recovery code in the dashboard, from this phone's row.
     *
     * @return TestResponse<JsonResponse>
     */
    private function createCode(string $label): TestResponse
    {
        $this->asStaff();

        return $this->postJson("/api/v1/device-subscriptions/{$this->licenceOf($label)->uuid}/recovery-code");
    }

    private function codeFor(string $label): string
    {
        return $this->jsonString($this->createCode($label)->assertCreated(), 'data.code');
    }

    private function asStaff(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function licenceOf(string $label): DeviceSubscription
    {
        return DeviceSubscription::query()->where('device_id', $this->deviceId($label))->sole();
    }

    private function shopOf(string $label): DeviceBusiness
    {
        return $this->mainSeatOf($label)->business;
    }

    /** The live main seat of this phone; fails when it has none, or more than one. */
    private function mainSeatOf(string $label): DeviceSeat
    {
        return DeviceSeat::query()->mainPhone($this->deviceId($label), 'Fawateer')->sole();
    }

    private function assertWorks(string $token): void
    {
        $this->syncGet('/api/v1/sync/changes', $token)->assertOk();
    }

    private function assertRemoved(string $token): void
    {
        $this->syncGet('/api/v1/sync/changes', $token)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'DEVICE_REVOKED');
    }

    private function assertUnknown(string $token): void
    {
        $this->syncGet('/api/v1/sync/changes', $token)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    /** Record one sale of this phone in its shop's log. */
    private function sell(string $token, string $row): void
    {
        $this->syncPost('/api/v1/sync/changes', [
            'changes' => [['row_uuid' => $row, 'table_name' => 'invoices', 'authored_hlc' => "hlc-{$row}", 'payload' => []]],
        ], $token)->assertCreated();
    }

    /**
     * Every row the linking routes can touch, to prove that a refusal changed nothing.
     *
     * @return array<string, array<int, mixed>>
     */
    private function everything(): array
    {
        $tables = ['device_businesses', 'device_seats', 'device_subscriptions', 'device_join_tokens', 'device_recovery_codes'];

        return array_combine($tables, array_map(
            fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            $tables,
        ));
    }
}
