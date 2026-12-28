<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Notifications\ResetPassword;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Users\Models\User;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerAccountManagementTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Enable customer management in isolation.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireManagementMfa(false);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->saveOrFail();
    }

    /**
     * Super admins can find, edit, associate, reset and safely delete customer accounts.
     *
     * @return void
     */
    public function test_super_admin_manages_customer_accounts_and_memberships(): void
    {
        Notification::fake();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $otherOrganization = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        $site = $otherOrganization->sites()->create(['application' => 'meros', 'title' => 'Beta site', 'slug' => 'beta-site']);
        $customer = $this->customer('customer@example.test');
        $customer->memberships()->create(['organization_id' => $organization->id, 'role' => 'owner']);

        $this->get(route('management.customers.index'))->assertOk()
            ->assertSee('Customers')->assertSee('customer@example.test')
            ->assertSee(route('management.customers.edit', $customer->id))
            ->assertSee(route('management.customers.index'), false);
        $this->get(route('management.customers.edit', $customer->id))->assertOk()
            ->assertSee('Alpha')->assertSee('Send password reset link')
            ->assertSee(route('management.customers.memberships.store', $customer->id));

        $this->put(route('management.customers.update', $customer->id), [
            'name' => 'Updated customer',
            'email' => 'UPDATED@EXAMPLE.TEST ',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Updated customer', $customer->fresh()->name);
        $this->assertSame('updated@example.test', $customer->fresh()->email);
        $this->assertNull($customer->fresh()->email_verified_at);

        $this->post(route('management.customers.reset-link', $customer->id))->assertSessionHasNoErrors();
        Notification::assertSentTo($customer, ResetPassword::class);

        $this->post(route('management.customers.memberships.store', $customer->id), [
            'organization_id' => $otherOrganization->id, 'role' => 'site_admin', 'site_ids' => [$site->id],
        ])->assertSessionHasNoErrors();
        $membership = $customer->fresh()->memberships()->where('organization_id', $otherOrganization->id)->firstOrFail();
        $this->assertSame([$site->id], $membership->sites()->pluck('sites.id')->all());

        $this->patch(route('management.customers.memberships.update', [$customer->id, $membership->id]), [
            'role' => 'reader',
        ])->assertSessionHasNoErrors();
        $this->assertSame('reader', $membership->fresh()->role);
        $this->assertSame(0, $membership->sites()->count());
        $this->delete(route('management.customers.memberships.destroy', [$customer->id, $membership->id]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('portal_memberships', ['id' => $membership->id]);

        $owner = $this->customer('second-owner@example.test');
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $organization->forceFill([
            'billing_name' => 'Alpha billing', 'billing_email' => 'billing@example.test', 'billing_contact_updated_at' => now(),
        ])->saveOrFail();
        $this->from(route('management.customers.edit', $customer->id))
            ->delete(route('management.customers.destroy', $customer->id), ['confirmation' => 'wrong@example.test'])
            ->assertSessionHasErrors('confirmation');
        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->fresh()->email])
            ->assertRedirect(route('management.customers.index'));
        $this->assertDatabaseMissing('portal_users', ['id' => $customer->id]);
        $this->assertDatabaseMissing('portal_memberships', ['portal_user_id' => $customer->id]);
        $this->assertDatabaseHas('portal_users', ['id' => $owner->id]);
    }

    /**
     * Organization rows retain separate role and site assignment forms.
     *
     * @return void
     */
    public function test_customer_organizations_are_displayed_in_a_table_with_independent_membership_forms(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $customer = $this->customer('table@example.test');
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Alpha site', 'slug' => 'alpha-site']);
        $membership = $customer->memberships()->create(['organization_id' => $organization->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        $other = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        $owner = $customer->memberships()->create(['organization_id' => $other->id, 'role' => 'owner']);

        $response = $this->get(route('management.customers.edit', $customer->id))->assertOk()
            ->assertSee('Alpha')->assertSee('Beta')->assertSee('Alpha site')
            ->assertSee('This is the organization’s last owner');
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertCount(2, $xpath->query('//table[contains(@class, "customer-membership-table")]/tbody/tr'));
        $this->assertCount(1, $xpath->query('//select[@name="role" and @form="membership-'.$membership->id.'"]'));
        $this->assertCount(1, $xpath->query('//input[@name="site_ids[]" and @form="membership-'.$membership->id.'" and @checked]'));
        $this->assertCount(1, $xpath->query('//form[@id="membership-'.$membership->id.'"]'));
        $this->assertCount(1, $xpath->query('//form[@id="membership-'.$owner->id.'"]'));
    }

    /**
     * Reusing an old email cannot reuse its password reset link after an account edit.
     *
     * @return void
     */
    public function test_email_change_revokes_the_previous_customer_reset_token(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $customer = $this->customer('previous@example.test');
        $other = $this->customer('other@example.test');
        $broker = Password::broker('customers');
        $token = $broker->createToken($customer);
        $otherToken = $broker->createToken($other);
        $this->assertTrue($broker->tokenExists($customer, $token));

        $this->put(route('management.customers.update', $customer->id), [
            'name' => 'Unchanged email', 'email' => $customer->email,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($broker->tokenExists($customer, $token));
        $this->put(route('management.customers.update', $customer->id), [
            'name' => 'Invalid edit', 'email' => $other->email,
        ])->assertSessionHasErrors('email');
        $this->assertTrue($broker->tokenExists($customer, $token));

        $this->put(route('management.customers.update', $customer->id), [
            'name' => 'Changed email', 'email' => 'new@example.test',
        ])->assertSessionHasNoErrors();

        $replacement = $this->customer('previous@example.test');
        $this->assertFalse($broker->tokenExists($replacement, $token));
        $this->assertTrue($broker->tokenExists($other, $otherToken));
    }

    /**
     * Deleting an account revokes its reset link before its email can be recycled.
     *
     * @return void
     */
    public function test_customer_deletion_revokes_its_password_reset_token(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $customer = $this->customer('recycled@example.test');
        $other = $this->customer('other@example.test');
        $broker = Password::broker('customers');
        $token = $broker->createToken($customer);
        $otherToken = $broker->createToken($other);
        $this->assertTrue($broker->tokenExists($customer, $token));

        $this->delete(route('management.customers.destroy', $customer->id), [
            'confirmation' => 'wrong@example.test',
        ])->assertSessionHasErrors('confirmation');
        $this->assertTrue($broker->tokenExists($customer, $token));

        $this->delete(route('management.customers.destroy', $customer->id), [
            'confirmation' => $customer->email,
        ])->assertRedirect(route('management.customers.index'));

        $replacement = $this->customer('recycled@example.test');
        $this->assertFalse($broker->tokenExists($replacement, $token));
        $this->assertTrue($broker->tokenExists($other, $otherToken));
    }

    /**
     * Membership changes retain the last owner and account deletion requires a saved billing contact.
     *
     * @return void
     */
    public function test_last_owner_membership_protection_and_customer_deletion_billing_requirement(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $customer = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);

        $this->delete(route('management.customers.memberships.destroy', [$customer->id, $member->id]))
            ->assertSessionHasErrors('role');
        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->email])
            ->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('portal_users', ['id' => $customer->id]);
        $this->assertDatabaseHas('portal_memberships', ['id' => $member->id]);

        $organization->forceFill([
            'billing_name' => 'Alpha billing', 'billing_email' => 'billing@example.test',
        ])->saveOrFail();
        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->email])
            ->assertSessionHasErrors('confirmation');

        $organization->forceFill(['billing_contact_updated_at' => now()])->saveOrFail();
        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->email])
            ->assertSessionHasNoErrors()->assertRedirect(route('management.customers.index'));
        $this->assertDatabaseMissing('portal_users', ['id' => $customer->id]);
        $this->assertDatabaseMissing('portal_memberships', ['id' => $member->id]);
        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
    }

    /**
     * Check every organization before deleting memberships or revoking reset tokens.
     *
     * @return void
     */
    public function test_deletion_requires_complete_billing_contacts_for_all_linked_organizations(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $customer = $this->customer('multiple@example.test');
        $token = Password::broker('customers')->createToken($customer);
        $first = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $second = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        $first->forceFill([
            'billing_name' => 'Alpha billing', 'billing_email' => 'billing@example.test', 'billing_contact_updated_at' => now(),
        ])->saveOrFail();
        $second->forceFill(['billing_name' => 'Beta billing', 'billing_contact_updated_at' => now()])->saveOrFail();
        $customer->memberships()->create(['organization_id' => $first->id, 'role' => 'owner']);
        $customer->memberships()->create(['organization_id' => $second->id, 'role' => 'reader']);

        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->email])
            ->assertSessionHasErrors('confirmation');
        $this->assertSame(2, $customer->memberships()->count());
        $this->assertTrue(Password::broker('customers')->tokenExists($customer, $token));

        $second->forceFill(['billing_email' => 'beta-billing@example.test'])->saveOrFail();
        $this->delete(route('management.customers.destroy', $customer->id), ['confirmation' => $customer->email])
            ->assertSessionHasNoErrors()->assertRedirect(route('management.customers.index'));
        $this->assertDatabaseMissing('portal_users', ['id' => $customer->id]);
        $this->assertDatabaseHas('organizations', ['id' => $second->id]);
    }

    /**
     * Hide the customer directory whenever Customer Services are disabled.
     *
     * @return void
     */
    public function test_customer_directory_and_records_are_gated_by_customer_services(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $customer = $this->customer('customer@example.test');
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->saveOrFail();

        $this->get(route('management.customers.index'))->assertNotFound();
        $this->get(route('management.customers.edit', $customer->id))->assertNotFound();
    }

    /**
     * Organization users open records only within their operator or customer authorization scope.
     *
     * @return void
     */
    public function test_organization_user_links_respect_operator_and_customer_guards(): void
    {
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $customer = $this->customer('member@example.test');
        $member = PortalMembership::create([
            'organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'reader',
        ]);

        $this->get(route('organizations.users', $organization))->assertOk()
            ->assertSee(route('management.customers.edit', $customer->id))
            ->assertSee($customer->name);
        $this->get(route('organizations.users.customer', [$organization, $customer->id]))->assertOk()
            ->assertSee($customer->email)
            ->assertSee(route('management.customers.edit', $customer->id));

        $otherOrganization = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $manager = User::create([
            'name' => 'Scoped manager', 'email' => 'scoped@example.test', 'role' => PortalRole::OrganizationManager,
            'password' => 'example-password',
        ]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $scopedUrl = route('organizations.users.customer', [$organization, $customer->id]);
        $this->get(route('organizations.users', $organization))->assertOk()
            ->assertSee($scopedUrl)->assertDontSee(route('management.customers.edit', $customer->id));
        $this->get($scopedUrl)->assertOk()->assertSee($customer->email)
            ->assertDontSee(route('management.customers.edit', $customer->id));
        $this->get(route('management.customers.edit', $customer->id))->assertForbidden();
        $this->get(route('organizations.users.customer', [$otherOrganization, $customer->id]))->assertNotFound();

        $owner = $this->customer('org-owner@example.test');
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner, 'customer')->withSession([
            'customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key')),
        ]);
        $this->get(route('customer.organizations.users', $organization->id))->assertOk()
            ->assertSee(route('customer.members.show', [$organization->id, $member->id]));
        $this->get(route('customer.members.show', [$organization->id, $member->id]))->assertOk()
            ->assertSee($customer->email)->assertDontSee(route('management.customers.edit', $customer->id));
        $this->get(route('customer.members.show', [$otherOrganization->id, $member->id]))->assertNotFound();
    }

    /**
     * An organization owner can remove another member without crossing to operator account routes.
     *
     * @return void
     */
    public function test_organization_owner_can_remove_another_member(): void
    {
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $customer = $this->customer('member@example.test');
        $membership = PortalMembership::create([
            'organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'reader',
        ]);
        $this->actingAs($owner, 'customer')->withSession([
            'customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key')),
        ]);

        $this->delete(route('customer.members.destroy', [$organization->id, $membership->id]))
            ->assertRedirect(route('customer.organizations.index'));
        $this->assertDatabaseMissing('portal_memberships', ['id' => $membership->id]);
        $this->assertDatabaseHas('portal_users', ['id' => $customer->id]);
    }

    /**
     * Owners cannot remove themselves even when another owner and billing contact exist.
     *
     * @return void
     */
    public function test_organization_owner_cannot_remove_their_own_membership(): void
    {
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $organization->forceFill([
            'billing_name' => 'Alpha billing', 'billing_email' => 'billing@example.test', 'billing_contact_updated_at' => now(),
        ])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        $membership = $owner->memberships()->create(['organization_id' => $organization->id, 'role' => 'owner']);
        $otherOwner = $this->customer('other-owner@example.test');
        $otherOwner->memberships()->create(['organization_id' => $organization->id, 'role' => 'owner']);
        $this->actingAs($owner, 'customer')->withSession([
            'customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key')),
        ]);

        $this->delete(route('customer.members.destroy', [$organization->id, $membership->id]))
            ->assertSessionHasErrors('role');
        $this->assertDatabaseHas('portal_memberships', ['id' => $membership->id]);
    }

    /**
     * Create a verified customer account.
     *
     * @param  string  $email  Unique email.
     * @return PortalUser
     */
    private function customer(string $email): PortalUser
    {
        $customer = PortalUser::create([
            'name' => 'Customer account',
            'email' => $email,
            'password' => 'customer-password',
        ]);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $customer;
    }
}
