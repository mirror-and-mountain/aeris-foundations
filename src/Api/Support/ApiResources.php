<?php

namespace MM\Aeris\Api\Support;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Models\Organization;

class ApiResources
{
    /**
     * Serialize one page of resources.
     *
     * @param  LengthAwarePaginator  $page  The page.
     * @param  Closure(mixed): array<string, mixed>  $resource  The item serializer.
     * @return JsonResponse
     */
    public static function list(LengthAwarePaginator $page, Closure $resource): JsonResponse
    {
        return response()->json([
            'object' => 'list',
            'data' => array_map($resource, $page->items()),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    /**
     * Serialize an organisation using explicit public fields.
     *
     * @param  Organization  $organization  The organisation.
     * @return array<string, mixed>
     */
    public static function organization(Organization $organization): array
    {
        return [
            'object' => 'organization',
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'site_limit' => $organization->site_limit,
            'domain_limit' => $organization->domain_limit,
            'billing' => [
                'name' => $organization->billing_name,
                'email' => $organization->billing_email,
                'address' => [
                    'line1' => $organization->billing_address_line1,
                    'line2' => $organization->billing_address_line2,
                    'city' => $organization->billing_city,
                    'postal_code' => $organization->billing_postal_code,
                    'state' => $organization->billing_state,
                    'country' => $organization->billing_country,
                ],
            ],
            'created_at' => $organization->created_at?->toIso8601String(),
            'updated_at' => $organization->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Serialize an organisation user: the customer account and its membership of one organisation.
     *
     * @param  PortalMembership  $membership  The membership, with its user.
     * @param  PortalUser|null  $user  The account, when already loaded or no longer stored.
     * @return array<string, mixed>
     */
    public static function organizationUser(PortalMembership $membership, ?PortalUser $user = null): array
    {
        $user ??= $membership->user;

        return [
            'object' => 'organization_user',
            'id' => $membership->portal_user_id,
            'organization_id' => $membership->organization_id,
            'name' => $user?->name,
            'email' => $user?->email,
            'email_verified' => $user?->email_verified_at !== null,
            'role' => $membership->role,
            'site_ids' => $membership->sites()->orderBy('sites.id')->pluck('sites.id')->all(),
            'created_at' => $membership->created_at?->toIso8601String(),
            'updated_at' => $membership->updated_at?->toIso8601String(),
        ];
    }
}
