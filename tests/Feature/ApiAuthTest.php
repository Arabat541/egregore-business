<?php

namespace Tests\Feature;

use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tests de l'API REST — authentification Sanctum
 */
class ApiAuthTest extends TestCase
{

    public function test_login_returns_token(): void
    {
        Role::firstOrCreate(['name' => 'caissiere', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email'     => 'cashier@test.com',
            'password'  => bcrypt('password123'),
            'is_active' => true,
        ]);
        $user->assignRole('caissiere');

        $response = $this->postJson(route('api.login'), [
            'email'       => 'cashier@test.com',
            'password'    => 'password123',
            'device_name' => 'test-device',
        ]);

        $response->assertOk()
                 ->assertJsonStructure(['token', 'token_type', 'user'])
                 ->assertJsonPath('token_type', 'Bearer');
    }

    public function test_invalid_credentials_return_422(): void
    {
        $response = $this->postJson(route('api.login'), [
            'email'    => 'nobody@test.com',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(422);
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->create([
            'email'     => 'inactive@test.com',
            'password'  => bcrypt('password'),
            'is_active' => false,
        ]);

        $response = $this->postJson(route('api.login'), [
            'email'    => 'inactive@test.com',
            'password' => 'password',
        ]);

        $response->assertStatus(403);
    }

    public function test_me_endpoint_requires_auth(): void
    {
        $this->getJson(route('api.me'))->assertStatus(401);
    }

    public function test_me_returns_user_data(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('admin');

        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
             ->getJson(route('api.me'))
             ->assertOk()
             ->assertJsonPath('id', $user->id)
             ->assertJsonStructure(['id', 'name', 'email', 'roles']);
    }

    public function test_logout_revokes_token(): void
    {
        $user  = User::factory()->create(['is_active' => true]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
             ->postJson(route('api.logout'))
             ->assertOk();

        // Reset the Sanctum guard so the next request re-resolves from the DB.
        $this->app['auth']->forgetGuards();

        // Token should now be invalid
        $this->withHeader('Authorization', "Bearer $token")
             ->getJson(route('api.me'))
             ->assertStatus(401);
    }

    public function test_api_login_is_locked_after_repeated_wrong_passwords(): void
    {
        // On isole le verrou métier (SecurityService) de la limite de débit de la route.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $user = User::factory()->create(['password' => bcrypt('bon-mot-de-passe'), 'is_active' => true]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('api.login'), ['email' => $user->email, 'password' => 'mauvais']);
        }

        // Même le bon mot de passe est refusé pendant le verrouillage.
        $this->postJson(route('api.login'), ['email' => $user->email, 'password' => 'bon-mot-de-passe'])
             ->assertStatus(429)
             ->assertJsonMissing(['token_type' => 'Bearer']);
    }

    public function test_api_login_route_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('api.login'), ['email' => "x{$i}@test.com", 'password' => 'x']);
        }

        $this->postJson(route('api.login'), ['email' => 'y@test.com', 'password' => 'x'])->assertStatus(429);
    }

    public function test_api_login_requires_2fa_code_when_enabled(): void
    {
        $user = User::factory()->create([
            'password'           => bcrypt('password'),
            'is_active'          => true,
            'two_factor_enabled' => true,
            'two_factor_secret'  => app(\App\Services\TotpService::class)->generateSecret(),
        ]);

        $this->postJson(route('api.login'), ['email' => $user->email, 'password' => 'password'])
             ->assertStatus(401)
             ->assertJsonPath('two_factor_required', true);

        $this->postJson(route('api.login'), ['email' => $user->email, 'password' => 'password', 'code' => '000000'])
             ->assertStatus(422);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_deactivated_user_loses_api_access_with_existing_token(): void
    {
        $user  = User::factory()->create(['is_active' => true]);
        $token = $user->createToken('telephone')->plainTextToken;

        $user->update(['is_active' => false]);

        $this->withHeader('Authorization', "Bearer $token")
             ->getJson(route('api.me'))
             ->assertStatus(401);
    }

    public function test_api_token_expires(): void
    {
        $user  = User::factory()->create(['is_active' => true]);
        $token = $user->createToken('telephone')->plainTextToken;

        $this->travel(31)->days();

        $this->withHeader('Authorization', "Bearer $token")
             ->getJson(route('api.me'))
             ->assertStatus(401);
    }
}
