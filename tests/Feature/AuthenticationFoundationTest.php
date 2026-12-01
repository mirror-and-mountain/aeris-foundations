<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthenticationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_and_user_accounts_share_a_database_with_distinct_tables_and_guards(): void
    {
        $user = User::factory()->create(['email' => 'user@example.test']);
        $manager = PortalUser::create([
            'name' => 'Manager',
            'email' => 'manager@example.test',
            'password' => 'example-password',
        ]);

        $this->assertSame(1, DB::connection()->table('portal_users')->count());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertTrue(Schema::hasTable('portal_users'));
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertSame($manager->getConnection()->getName(), $user->getConnection()->getName());
        $this->assertTrue(Auth::guard('management')->getProvider()->retrieveById($manager->id)->is($manager));
        $this->assertTrue(Auth::guard('web')->getProvider()->retrieveById($user->id)->is($user));
    }

    public function test_fortify_stores_and_confirms_encrypted_mfa_for_both_account_types(): void
    {
        $accounts = [
            User::factory()->create(),
            PortalUser::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'example-password']),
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
        $this->get('/login')->assertForbidden();
        $this->post('/register', [])->assertForbidden();
        $this->post('/two-factor-challenge', [])->assertNotFound();
    }
}
