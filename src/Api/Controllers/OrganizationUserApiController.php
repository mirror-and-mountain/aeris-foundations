<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerAccounts;
use MM\Aeris\CustomerPortal\Services\CustomerInvitations;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class OrganizationUserApiController extends Controller
{
    private const ROLES = ['owner', 'reader', 'site_admin'];

    /**
     * List an organisation's customer users, oldest membership first.
     *
     * @param  Request  $request  Optional page and per_page.
     * @param  string  $organization  Organisation identifier.
     * @return JsonResponse
     */
    public function index(Request $request, string $organization): JsonResponse
    {
        $this->organization($organization);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = PortalMembership::query()->with('user')->where('organization_id', $organization)
            ->orderBy('created_at')->orderBy('id')->paginate((int) ($data['per_page'] ?? 50));

        return ApiResources::list($page, fn (PortalMembership $membership) => ApiResources::organizationUser($membership));
    }

    /**
     * Show one organisation user.
     *
     * @param  string  $organization  Organisation identifier.
     * @param  int  $user  Customer account identifier.
     * @return JsonResponse
     */
    public function show(string $organization, int $user): JsonResponse
    {
        $this->organization($organization);

        return response()->json(ApiResources::organizationUser($this->membership($organization, $user)));
    }

    /**
     * Add an existing customer, invite a new one, or create the account directly.
     *
     * @param  Request  $request  Email, role, sites, and either send_invitation or a name for direct creation.
     * @param  string  $organization  Organisation identifier.
     * @param  CustomerAccess  $access  Site assignment validation.
     * @param  CustomerInvitations  $invitations  Invitation recording and mail.
     * @return JsonResponse 201 with the user, or 202 with a pending invitation.
     */
    public function store(Request $request, string $organization, CustomerAccess $access, CustomerInvitations $invitations): JsonResponse
    {
        $this->organization($organization);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'role' => ['required', Rule::in(self::ROLES)],
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'ulid', 'distinct'],
            'send_invitation' => ['sometimes', 'boolean'],
            'name' => [Rule::requiredIf(fn () => ! $request->boolean('send_invitation', true)), 'string', 'max:80'],
        ]);
        $invite = $request->boolean('send_invitation', true);
        $token = bin2hex(random_bytes(32));
        try {
            $result = DB::transaction(function () use ($organization, $data, $invite, $access, $invitations, $token): PortalMembership|PortalInvitation {
                $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
                $siteIds = $access->validateSites($org, $data['role'], $data['site_ids'] ?? []);
                $customer = PortalUser::query()->whereRaw('LOWER(email) = ?', [$data['email']])->lockForUpdate()->first();
                if ($customer !== null && PortalMembership::query()->where('organization_id', $org->id)->where('portal_user_id', $customer->id)->exists()) {
                    throw ValidationException::withMessages(['email' => Copy::text('messages.customers.already-a-member')]);
                }
                if ($customer === null && $invite) {
                    return $invitations->recordForOperator($org, $data['email'], $data['role'], $siteIds, null, $token);
                }
                $customer ??= PortalUser::create(['name' => $data['name'], 'email' => $data['email'], 'password' => Str::random(64)]);
                $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => $data['role']]);
                $membership->sites()->sync($siteIds);

                return $membership;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.customers.email-already-in-use')]);
        }
        if ($result instanceof PortalMembership) {
            return response()->json(ApiResources::organizationUser($result->fresh('user')), 201);
        }

        return response()->json([
            'object' => 'organization_user_invitation',
            'id' => $result->id,
            'organization_id' => $result->organization_id,
            'email' => $result->email,
            'role' => $result->role,
            'site_ids' => $result->site_ids,
            'email_sent' => $invitations->send($result, $token),
            'expires_at' => $result->expires_at->toIso8601String(),
        ], 202);
    }

    /**
     * Update an organisation user's account details, role or sites; omitted fields are unchanged.
     *
     * Name and email belong to the customer account, so they change in every organisation it belongs to.
     *
     * @param  Request  $request  Any of name, email, role and site_ids.
     * @param  string  $organization  Organisation identifier.
     * @param  int  $user  Customer account identifier.
     * @param  CustomerAccounts  $accounts  Shared account and membership updates.
     * @return JsonResponse
     */
    public function update(Request $request, string $organization, int $user, CustomerAccounts $accounts): JsonResponse
    {
        $this->organization($organization);
        $membership = $this->membership($organization, $user);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'email' => ['sometimes', 'required', 'email:rfc', 'max:254'],
            'role' => ['sometimes', 'required', Rule::in(self::ROLES)],
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'ulid', 'distinct'],
        ]);
        $details = array_intersect_key($data, array_flip(['name', 'email']));
        if ($details !== []) {
            $accounts->updateDetails($user, $details);
        }
        $reconciled = true;
        if (array_key_exists('role', $data) || array_key_exists('site_ids', $data)) {
            $reconciled = $accounts->updateMembership($user, $membership->id, $data['role'] ?? $membership->role, $data['site_ids'] ?? null);
        }
        $response = response()->json(ApiResources::organizationUser($this->membership($organization, $user)));

        return $reconciled ? $response : $response->header('Warning', '199 - "'.Copy::text('messages.customers.ssh-revocation-pending').'"');
    }

    /**
     * Require customer portals and an existing organisation.
     *
     * @param  string  $organization  Organisation identifier.
     * @return void
     */
    private function organization(string $organization): void
    {
        abort_unless(PortalSetting::current()->customer_portals_enabled, 404);
        Models::organization()::query()->findOrFail($organization);
    }

    /**
     * Resolve a customer's membership of the organisation.
     *
     * @param  string  $organization  Organisation identifier.
     * @param  int  $user  Customer account identifier.
     * @return PortalMembership
     */
    private function membership(string $organization, int $user): PortalMembership
    {
        return PortalMembership::query()->with('user')->where('organization_id', $organization)->where('portal_user_id', $user)->firstOrFail();
    }
}
