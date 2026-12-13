<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Users\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthenticationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_and_customer_guards_use_separate_identity_tables(): void
    {
        $user = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'operator@example.test', 'password' => 'different-password']);
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('portal_users'));
        $this->assertFalse(Schema::hasTable('organization_user'));
        $this->assertFalse(Schema::hasTable('organization_invitations'));
        $this->assertTrue(Auth::guard('web')->getProvider()->retrieveById($user->id)->is($user));
        $this->assertTrue(Auth::guard('customer')->getProvider()->retrieveById($customer->id)->is($customer));
        $this->assertFalse(Auth::guard('web')->getProvider()->validateCredentials($user, ['password' => 'different-password']));
        $this->assertFalse(Auth::guard('customer')->getProvider()->validateCredentials($customer, ['password' => 'example-password']));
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
