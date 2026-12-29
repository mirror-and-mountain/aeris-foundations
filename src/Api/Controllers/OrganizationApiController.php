<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\CustomerPortal\Services\StripeCustomerForOrganization;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class OrganizationApiController extends Controller
{
    private const BILLING = [
        'name' => 'billing_name', 'email' => 'billing_email',
        'address.line1' => 'billing_address_line1', 'address.line2' => 'billing_address_line2', 'address.city' => 'billing_city',
        'address.postal_code' => 'billing_postal_code', 'address.state' => 'billing_state', 'address.country' => 'billing_country',
    ];

    /**
     * List organisations, oldest first.
     *
     * @param  Request  $request  Optional page and per_page.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = Models::organization()::query()->orderBy('created_at')->orderBy('id')->paginate((int) ($data['per_page'] ?? 50));

        return ApiResources::list($page, fn (Organization $organization) => ApiResources::organization($organization));
    }

    /**
     * Show one organisation.
     *
     * @param  string  $organization  Organisation identifier.
     * @return JsonResponse
     */
    public function show(string $organization): JsonResponse
    {
        return response()->json(ApiResources::organization(Models::organization()::query()->findOrFail($organization)));
    }

    /**
     * Create an organisation with the same validation as the portal form.
     *
     * @param  Request  $request  Name, slug, optional billing contact and extension fields.
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        [$details, $billing] = $this->validated($request, null);
        try {
            $organization = DB::transaction(function () use ($details, $billing): Organization {
                $organization = new (Models::organization())(['name' => $details['name'], 'slug' => $details['slug']]);
                $organization->forceFill($billing === [] ? [] : $billing + ['billing_contact_updated_at' => now()]);
                app(FormFields::class)->save($organization, array_diff_key($details, array_flip(['name', 'slug'])));

                return $organization;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.organizations.lifecycle.this-organization-slug-is-already-in-use')]);
        }

        return response()->json(ApiResources::organization($organization->fresh()), 201);
    }

    /**
     * Update an organisation; omitted fields are unchanged.
     *
     * @param  Request  $request  Any of name, slug, billing contact and extension fields.
     * @param  string  $organization  Organisation identifier.
     * @return JsonResponse
     */
    public function update(Request $request, string $organization): JsonResponse
    {
        $current = Models::organization()::query()->findOrFail($organization);
        $request->mergeIfMissing(['name' => $current->name, 'slug' => $current->slug]);
        [$details, $billing] = $this->validated($request, $current->id);
        try {
            $billingChanged = DB::transaction(function () use ($organization, $details, $billing): bool {
                $record = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
                $record->forceFill($billing);
                $billingChanged = $record->isDirty(array_values(self::BILLING));
                if ($billingChanged) {
                    $record->billing_contact_updated_at = now();
                }
                $record->fill(['name' => $details['name'], 'slug' => $details['slug']]);
                app(FormFields::class)->save($record, array_diff_key($details, array_flip(['name', 'slug'])));

                return $billingChanged;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.organizations.lifecycle.this-organization-slug-is-already-in-use')]);
        }
        if ($billingChanged) {
            app(StripeCustomerForOrganization::class)->syncContactMessage($organization);
        }

        return response()->json(ApiResources::organization(Models::organization()::query()->findOrFail($organization)));
    }

    /**
     * Validate core, billing and extension fields.
     *
     * @param  Request  $request  The API request.
     * @param  string|null  $ignoreId  The organisation being updated.
     * @return array{0: array<string, mixed>, 1: array<string, string|null>} Details and normalized billing columns.
     */
    private function validated(Request $request, ?string $ignoreId): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('organizations', 'slug')->ignore($ignoreId)],
            'billing' => ['sometimes', 'array:name,email,address'],
            'billing.address' => ['sometimes', 'nullable', 'array:line1,line2,city,postal_code,state,country'],
        ];
        $contact = app(BillingContact::class)->rules(false);
        foreach (self::BILLING as $key => $column) {
            $rules['billing.'.$key] = $contact[$column];
        }
        $request->validate($rules);
        $details = $request->only(['name', 'slug']) + app(FormFields::class)->validate('organization', $ignoreId === null ? 'create' : 'update', $request);
        $billing = [];
        foreach (self::BILLING as $key => $column) {
            if ($request->has('billing.'.$key)) {
                $billing[$column] = $request->input('billing.'.$key);
            }
        }

        return [$details, app(BillingContact::class)->normalize($billing)];
    }
}
