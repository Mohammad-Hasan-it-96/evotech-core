<?php

namespace Modules\Users\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Modules\Companies\Domain\Models\Company;
use Modules\Users\Domain\Models\User;
use Modules\Users\Http\Resources\UserResource;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

class UserModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_user_gets_a_uuid_v7_as_its_route_key(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(Uuid::isValid($user->uuid));
        // The version is the first hex digit of the third group: xxxxxxxx-xxxx-7xxx-…
        $this->assertSame('7', $user->uuid[14]);
        $this->assertSame('uuid', $user->getRouteKeyName());
        $this->assertSame($user->uuid, $user->getRouteKey());
    }

    public function test_a_given_uuid_is_kept(): void
    {
        $uuid = Uuid::uuid7()->toString();

        $user = User::factory()->create(['uuid' => $uuid]);

        $this->assertSame($uuid, $user->uuid);
    }

    public function test_the_password_is_hashed_on_save(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass-123']);

        $this->assertNotSame('secret-pass-123', $user->getAttributes()['password']);
        $this->assertTrue(Hash::check('secret-pass-123', $user->password));
    }

    public function test_the_password_and_remember_token_never_serialize(): void
    {
        $user = User::factory()->create();

        $array = $user->toArray();

        $this->assertArrayNotHasKey('password', $array);
        $this->assertArrayNotHasKey('remember_token', $array);
    }

    public function test_company_id_is_not_mass_assignable(): void
    {
        $company = Company::factory()->create();

        $user = new User(['name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'company_id' => $company->id]);

        $this->assertNull($user->company_id);
    }

    public function test_company_id_is_null_for_platform_staff_and_set_for_tenant_users(): void
    {
        $staff = User::factory()->create();
        $this->assertNull($staff->companyId());

        $company = Company::factory()->create();
        $tenantUser = User::factory()->create();
        $tenantUser->forceFill(['company_id' => $company->id])->save();

        $this->assertSame($company->id, $tenantUser->fresh()?->companyId());
    }

    public function test_the_resource_exposes_the_uuid_and_hides_internal_fields(): void
    {
        $user = User::factory()->create();

        $data = (new UserResource($user))->toArray(Request::create('/'));

        $this->assertSame(['id', 'name', 'email', 'email_verified_at', 'created_at'], array_keys($data));
        $this->assertSame($user->uuid, $data['id']);
        $this->assertSame($user->email, $data['email']);
        $this->assertIsString($data['created_at']);
    }

    public function test_the_resource_returns_null_for_an_unverified_email(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $data = (new UserResource($user))->toArray(Request::create('/'));

        $this->assertNull($data['email_verified_at']);
    }
}
