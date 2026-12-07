<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\Users\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthenticationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_operator_users_table_and_guard_exist(): void
    {
        $user = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('portal_users'));
        $this->assertFalse(Schema::hasTable('organization_user'));
        $this->assertFalse(Schema::hasTable('organization_invitations'));
        $this->assertTrue(Auth::guard('web')->getProvider()->retrieveById($user->id)->is($user));
    }

    public function test_fortify_stores_and_confirms_encrypted_mfa_for_operator_accounts(): void
    {
        $accounts = [
            User::factory()->create(),
            User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'example-password']),
        ];

        foreach ($accounts as $account) {
            app(EnableTwoFactorAuthentication::class)($account);
            $this->assertFalse($account->hasEnabledTwoFactorAuthentication());
            $secret = Fortify::currentEncrypter()->decrypt($account->two_factor_secret);
            $this->assertNotSame($secret, $account->two_factor_secret);
            $this->assertArrayNotHasKey('two_factor_secret', $account->toArray());
            $this->assertArrayNotHasKey('two_factor_recovery_codes', $account->toArray());
            $this->assertCount(8, $account->recoveryCodes());

            $code = app(Google2FA::class)->getCurrentOtp($secret);
            app(ConfirmTwoFactorAuthentication::class)($account, $code);
            $this->assertTrue($account->fresh()->hasEnabledTwoFactorAuthentication());
        }
    }

    public function test_default_fortify_endpoints_remain_disabled(): void
    {
        $this->post('/register', [])->assertNotFound();
        $this->post('/forgot-password', [])->assertNotFound();
        $this->get('/user/login')->assertNotFound();
        $this->post('/user/invitation')->assertNotFound();
        $this->post('/api/onboarding/organizations')->assertNotFound();
        $this->get('/user/social/google')->assertNotFound();
    }
}
