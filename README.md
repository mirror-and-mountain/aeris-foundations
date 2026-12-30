# Aeris Foundations

The reusable Laravel portal package, `MM\Aeris`, requires PHP 8.3+ and Laravel 13.
Use the [Aeris starter](https://github.com/mirror-and-mountain/aeris) for a
ready application.

## Documentation

See [Aeris documentation](https://github.com/mirror-and-mountain/aeris-docs). The prospective repository
`https://github.com/mirror-and-mountain/aeris-docs` is not yet published.

## Portal customisation

The portal has automatic, light and dark themes, a sticky header and responsive
sidebar. Branding settings still provide the portal name, uploaded logo and
favicon.

- **Styles:** [resources/css/README.md](resources/css/README.md) maps buttons,
  cards, fields, tables and other components to their Tailwind stylesheets.
  `resources/css/app.css` imports the theme, layout, component and page layers.
  Set `AERIS_STYLESHEET` in a host to use its own complete stylesheet.
- **Frontend:** `resources/js/app.js` imports feature modules and builds to
  `public/js/aeris.js`; CSS builds to `public/css/aeris.css`.
- **Copy:** `config/aeris-page-copy.php`, `aeris-forms-copy.php` and
  `aeris-messages-copy.php` merge into the existing `aeris-copy.*` runtime keys.
  Publish all three with `--tag=aeris-copy`, or use
  the corresponding per-file tag. Host files can contain only changed keys.
- **Guides:** complete Markdown documents live in `resources/guides/`. Publish
  overrides with `--tag=aeris-guides`; see [Markdown help guides](#markdown-help-guides).
- **Views:** shared shells and components live in `resources/views/layouts/`
  and `components/`; feature pages, environments, Meros UI and Cloudflare UI
  have their own directories. Publish overrides with `--tag=aeris-views`.

### Language and region

Select UK or US English under **Settings → General → Portal language and region**.
**Application default** keeps Laravel's `APP_LOCALE`. This is a portal-wide
choice, including for email alerts. It changes supported wording and display
formats, not the portal time zone, billing currency, or API data.

Copy config files contain plain source phrases. `Copy::text()` and `@copy`
translate the resolved phrase at render time using Laravel's JSON catalogues
in `lang/`. To override a translation or translate custom copy, add the source
phrase and its translation to the host application's `lang/en_GB.json` or
`lang/en_US.json`. Keep placeholders such as `:name` unchanged. If a phrase
has no regional translation, the configured source phrase is displayed.
- **PHP:** `src/` is domain-first (`Portal`, `Users`, `Organizations`, `Sites`,
  `Alerts`, `Backups`, `Workers`, `Api`, `Applications/Meros`, `Integrations/Cloudflare`),
  with controllers, models, services and jobs inside each domain.

Existing development hosts must update old
namespace/view overrides and drain queues before deploying the namespace move.
Restart long-lived consumers, rebuild caches and republish assets afterward.
The structure supports future extension; provisioning still targets Meros/WordPress.

**Settings** tabs are ordered General Settings, Features, Mail, Integrations,
Backups, Logs, API, then Customer Services and Demo Site when those features are
enabled. **General Settings > Security** controls whether operators must use
two-factor authentication. It is off by default for development instances;
always enable it in production. This replaces the former
`AERIS_MANAGEMENT_REQUIRE_MFA` environment variable. **Infrastructure** has
**Workers**, **Backups**, **Hosting sizes**, **Locations**,
**Machine sizes**, **Profiles** and **Pools** tabs; Machine sizes need hosting
management, and Locations, Profiles and Pools appear when Web Hosting is
offered to customers. Each tab shows
a one-line definition, and the **How infrastructure fits together** guide
explains how they relate and the setup order.

### Locations and pools

Locations, profiles and pools are available when at least one application is offered to
customers in **Settings > Customer Services > Web Hosting**. A location is an Aeris label, such as London;
its data centre, network and provider credentials stay in the GitHub environment of
the connector assigned to it. Each provisioning profile uses one connector, so it
belongs to that connector's location.

A pool holds workers for one machine size in one location, and each pair has at most
one pool. The machine size's usage makes the pool shared or dedicated. A hosting plan
chooses a machine size and the locations customers can pick; at purchase Aeris places
the site in the matching pool. Orders record the pool and location; later plan edits do
not change existing orders. Workers outside every pool can host operator sites without
a plan.

Operators set a minimum unused-ready-worker target and maximum registered-worker
inventory. Shared pools can also target aggregate spare CPU, memory and disk.
Reports use recent capacity, pinned-runtime and operational Cloudflare observations;
they are estimates, not guaranteed capacity. Shared reports can lag new resource
holds and resource capacity may be fragmented across workers. Checkout verifies
live capacity and the pinned runtime and reserves all plan environments before
payment. Dedicated workers host a single logical site.

Membership changes require idle workers, including no retained sites, checkout
claims, recoveries, sync runs, backups or maintenance. Disabling a pool pauses new
orders in its location without reassigning sites or removing their isolation.
Existing owned work can finish.

#### Provisioning runs

Create a GitHub App with the repository permissions **Actions: read and write**
and **Metadata: read-only**, and install it only on your connector repositories
(public templates or private, customised copies). Under **Settings > Integrations
> GitHub**, save the App ID, default installation ID and private key (`.pem`).
The key is stored encrypted and never shown again. Use **Check App** to confirm the
App and installation with GitHub.

Add each connector repository, workflow file, ref and GitHub Environment on the
same page, with an installation ID when the repository belongs to another account.
**Check access** confirms the App can read the repository, that the workflow is
active and that the GitHub Environment exists without required reviewers, without
dispatching it. Environments are not copied from template repositories, so create
one in each connector copy. Each connector has a location, and each provisioning
profile selects a connector. Runs record the repository and installation they
were sent to.

The App credentials can instead come from the environment; they apply only while
no GitHub App is saved in the integration:

```dotenv
AERIS_GITHUB_APP_ID=123
AERIS_GITHUB_INSTALLATION_ID=456
AERIS_GITHUB_KEY_PATH=/run/secrets/infrastructure-app.pem
```

Mount the RSA private key read-only outside the web root. Use a protected branch
or tag for connectors; the workflow must also exist on the default branch. Configure the connector
Variables and read-only Katapult Secret in its protected GitHub Environment.
The configured workflow is trusted code: review it before granting access.
Run migrations, then open a pool and choose **Provisioning runs**. Enter a reserved
private address with prefix and choose preview or preflight. The portal generates
a request UUID, records the attempt, dispatches once and links to GitHub. Refresh
status manually. If unconfirmed, check GitHub by request ID before submitting again.
Workflow success does not mean a VM was created or a worker is ready.

**Infrastructure > Provisioning profiles** defines non-secret system disk,
worker API port and site CPU, memory and disk allowances against a provider
machine size. The pool preparation form offers profiles for its own machine
size, records the selected settings and package, and sends that snapshot to the
connector. The provider size needs a package permalink. Publish and pin a
reviewed connector version that accepts `profile_json` and `package_id` before
using portal profiles; older repository profiles remain available for preview.
For future automatic provisioning, each profile may specify a worker version tag,
runtime version tag and immutable runtime digest reference; supply all three or
leave all three blank. Runs snapshot the selection separately from `profile_json`.
Preview and preflight continue to use the connector's GitHub Environment release
settings. Validation checks the release formats only, not whether they exist, are
compatible or whether the runtime digest corresponds to the specified version.
Each run also records the profile's CPU and memory budget and the machine size's
optional per-type caps as an installation policy. There is no total environment
count: CPU and memory determine how many environments fit.
An authenticated live connector can retrieve and validate its own recorded
policy and profile identity; preview does not install or enforce it. The disk
allowance still requires separate worker disk-quota configuration. These profiles
do not create or enroll workers. Do not put credentials in them.

The provisioning event receiver is available after its migration, but no current
dispatch creates a live provisioning run. Future live runs require an exact
40-character connector commit and a GitHub OIDC identity bound to the recorded
run, environment and request UUID. Both GitHub's legacy and immutable-ID default
environment subjects are supported; immutable subjects must match the signed
owner/repository IDs as well as the recorded repository and environment.
The `installation_policy` capability and
request-scoped endpoint expose only a validated recorded snapshot, not current
catalog settings. A live policy request also requires a valid recorded release
snapshot; runs without one are rejected. Profile snapshots may also contain a
`releases` object, which must match the run's separate immutable release snapshot.
Events and policy discovery, bootstrap token issuance, and bundle retrieval
use separate per-IP rate limits so discovery does not exhaust the token quota.
The bootstrap-token endpoint returns a
run-scoped credential encrypted at rest and valid for 30 minutes; the worker
bundle endpoint accepts it once, only from the run's recorded private IP. The
optional connector bootstrap path can retrieve that token using OIDC and place
it in private cloud-init user-data; the current workflow still does not request
it or create a VM. Provisioning bundles also carry the selected immutable runtime
version and digest; supported workers validate and apply that release as their
default for new environments before opening the API. Bundle
compilation runs on the durable `worker-bundles` queue. The generated worker
connection remains unverified; downloading or installing a bundle does not mark
it ready. Events are journaled and can be reconciled by ID; enrollment and
independent readiness checks are not implemented. The capability response still
reports enrollment as unavailable. Live dispatch remains disabled until the
complete install/enrollment/readiness path is tested.
Live dispatch remains gated.

Sites always belong to an organisation, and organisations are always available.
Organisations and sites use ULID primary keys, including in browser/API URLs and
foreign keys. Other resource identifiers (such as environments and workers) remain
unchanged.
Creating a site, in the portal or through `POST /api/v1/sites` (portal-wide
tokens must send `organization_id`), requires the Cloudflare Domains & Tunnels
integration to be connected. When an assigned worker has no enabled routing,
Aeris prepares its managed tunnel for the first site and independently checks
the connector before enabling routing. An unavailable or uncertain tunnel
blocks site creation and retains its reservation for inspection. Customer
checkout also prepares routing for an otherwise-ready pool worker before
requesting a capacity hold; unconfirmed routing cannot be used for checkout.

Site resource plans may contain a nonempty subset of development, staging and
production allocations. Missing types cannot be created or cloned, and site
migrations preserve the set of types. Normal operator creation still requests
all three; callers accepting a partial plan must explicitly opt in and ensure
the initial environment is included. Worker capacity is charged for installed
environments, not for uncreated plan entries.

## Customer Services

The **Customer Services** feature (id `aeris.customer-services`) is disabled by
default under Settings → Features. When enabled, it provides the customer
portal and the services customers can buy. Its settings page has a **General**
tab for settings shared by every service (self-registration, payment methods
and invoice terms) and one tab per service type with its own settings. The
**Web Hosting** tab chooses which hosted applications (such as **Meros (WP) Hosting**)
are offered to customers and holds the site retention period. Applications are
registered in `config/aeris.php` under `applications`; each site records its
application ID, which never changes and is sent to the worker on every create.
Customers use `/c/login`, separate identities and password resets; existing
`/customer` links remain available and email verification is required.
Organization owners can invite customers, assign
readers or site administrators to organization-owned sites, and order plans.
From an organization's Users tab, operators can add an existing customer by
email or send a one-time account invitation to a new customer, even when
self-registration is disabled. Site administrators can view organization
information and can only access sites assigned to them, if any.
Invitations expire after seven days and stop working if their issuer loses
authorization. Operators can cancel or resend pending invitations from the
Users tab; resending creates a new one-time link and invalidates the old one.
At least one owner must remain, and owners cannot change their own role.
Owners can require two-factor authentication for their organization's members.
Members use an authenticator or recovery code; organizations requiring it are
unavailable until enrollment is complete. Super administrators and assigned
organization managers can also manage the customer MFA policy, billing contact,
notifications, and WordPress SSH and VS Code policies from organization settings.
Changing the customer MFA policy requires the operator's password. Owners and assigned site
administrators can configure notification recipients for the sites they can access.
When no Web Hosting application is offered to customers, existing accessible
sites remain visible, but customers cannot start a new site from Services.
Customer Services can only be enabled once the Stripe integration is configured
under **Settings > Integrations**. Operators then find **Plans** and **Orders**
in the **Services** navigation section, between Workspace and Administration.
Order prices, sizes and environment allocations are snapshotted.

Plans belong to a service type. **Plans** has one tab per registered type;
Web Hosting is the native type, with the **Web Hosting Plans** tab
and **Create Web Hosting Plan**. Each type defines its plan fields,
validation, Stripe product description and name prefix. Web Hosting
plans are saved as `Web Hosting: <name>`, and Stripe shows the same name, so the
service is clear on products and invoices. Operators enter the name without the
prefix, which is applied once.

Each plan is a Stripe product, with one recurring Stripe price for its monthly
and yearly amounts. Plans can only be created or changed while Stripe is
configured and enabled: saving updates Stripe first, and nothing is saved in
Aeris if Stripe refuses. Changing an amount or currency creates a new Stripe
price and archives the old one after the save succeeds; existing subscriptions
keep billing at their original price. Archiving a plan deactivates its product.
Operators can delete unused plans with no subscriptions, orders or checkout offers;
plans with any such history must be archived instead. Deletion archives the linked
Stripe product first and retains the plan if Stripe refuses or its configured mode differs.
Checkout and invoice subscriptions use the plan's current price when the order's
snapshotted terms match it, otherwise an inline price on the plan's product.
Subscriptions are described as "Organization — Site" and carry
`aeris_subscription_id`, `aeris_service_type` and `aeris_plan_id` metadata. Plans created before this link, or linked under the
other Stripe mode (test or live), are marked **Not linked** on **Plans**; they
still sell with a per-order product until an operator chooses **Link to
Stripe**. **Sync with Stripe** recreates a product or price that was deleted
or changed in Stripe.

Customer Services **General** settings choose the payment methods customers may use:
**Allow pay by subscription** (Stripe Checkout and a recurring card
subscription) and **Allow pay by invoice** (a recurring Stripe subscription with
emailed invoices). At least one must be enabled; when both are disabled
customers cannot place orders. Both methods use the same order flow: Aeris
holds worker capacity, the owner chooses the site administrator, and the site is
provisioned. Invoice orders skip Stripe Checkout and continue straight to
administrator setup; billing starts after the site is ready. The earlier manual
site request and operator approval flow has been removed; upgrading cancels
pending unprovisioned requests and translates the earlier plan mode into the
payment-method settings.

Configure Stripe under Settings → Integrations and register the displayed
webhook URL for `checkout.session.completed`,
`checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`,
`checkout.session.expired`, `customer.subscription.created`,
`customer.subscription.updated`, `customer.subscription.deleted`, `invoice.created`,
`invoice.finalized`, `invoice.finalization_failed`, `invoice.paid`,
`invoice.payment_failed`, `invoice.voided`, `invoice.marked_uncollectible`,
`invoice.overdue` and `customer.updated`. Prices are minor currency units. Card
subscription checkout uses a fresh authoritative worker capacity hold without collecting
administrator credentials. A verified paid webhook moves the order to
`awaiting_setup`; an organization owner then chooses the administrator username,
email and password from **Orders > Set up administrator** before provisioning
can begin. Redirects alone never confirm payment. The password is encrypted
temporarily and erased after submission to the worker or on failure. Waiting for
setup does not trigger provisioning or a refund through the scheduler. Capacity
holds last at most one hour: if setup is delayed beyond the hold, submitting setup
requests explicit operator recovery or a refund without provisioning against
expired capacity. Owners should not start a second purchase. Already in-flight
orders with stored credentials retain their existing fulfillment path while
their hold remains valid. Each purchase reserves every included environment on
one worker and initially provisions production only; customers create included
development and staging environments later using capacity held for them.
A purchase does not combine spare capacity across workers.
Fulfillment requires a verified paid webhook; worker failures retain the site
and record a recovery/refund requirement. For recurring
card subscriptions, configure Stripe's retry policy to mark an exhausted
subscription `unpaid`.

For invoice orders, Aeris creates a recurring Stripe subscription with emailed
invoices after the ordered site is provisioned. Unconfirmed invoice orders that
are not set up within 30 minutes are released without issuing an
invoice. The default invoice due period
is 14 days. Owners can schedule cancellation at the end of the billing period.
Overdue emailed invoices and subscriptions Stripe marks `unpaid` stop the site's
environments. Resolving payment automatically restarts only environments that
Aeris had stopped. At the end of an effective cancellation, or after a payment
issue remains unresolved for the retention period, Aeris removes worker
environments and their owned routing resources, site backups and the site
record. The invoice due period is configured on the Customer Services
**General** tab and the retention duration on its **Web Hosting** tab;
retention defaults to 30 days. Run the
Laravel scheduler continuously so reconciliation, stop/restart and cleanup
policies run promptly. Stripe subscription, payment-method and invoice access
belongs to organization owners. Billing records prevent organization deletion.
Webhooks and scheduled billing reconciliation keep working when customer-facing
features are disabled.

Billing state lives on service subscriptions, not on orders. Each subscription
records its service type, organization, plan (always required; plans are
retained whenever referenced by a subscription), subject (for Web Hosting, the site order),
payment method (`subscription` for card, `invoice`, or `complimentary` for a
plan without Stripe billing), Stripe IDs and status, billing status, period end
and cancellation dates. Webhooks match a subscription by its recorded Stripe ID
first, then by the `aeris_subscription_id` metadata. Orders keep only provisioning
and site-lifecycle state (billing retries, leases, stop/restart and the deletion
deadline). **Customer Services > Subscriptions** lists every subscription across
organizations, with search (organization, site, plan or Stripe ID), filters
(billing status, payment method, service and plan), links to each plan and to the
subscription in the Stripe dashboard. **Sync** refreshes one Stripe-billed
subscription's status, period end and cancellation dates with the same rules as
webhooks; failures are written to **Logs > Stripe**.

Super administrators can provision a service for a customer organization with
**Provision Web Hosting** (on **Orders**, **Subscriptions** and the
organization page). The form chooses an organization, an enabled Web
Hosting plan, period, site title and short name, and billing:

- **Pay by invoice** (when invoices are enabled) holds capacity and provisions
  immediately with the operator's WordPress administrator details; Stripe
  invoices the organization owner, who must have a verified email address.
- **Email a Stripe payment link** (when card payments are enabled) also
  provisions immediately with the operator's WordPress administrator details.
  Once the site is ready, Stripe emails the verified organization owner a
  hosted invoice link for card payment. Aeris applies its configured
  non-payment policy to overdue invoices. Self-service Stripe Checkout still
  requires verified payment before provisioning.

For a complimentary site, use **Create site** on the organization's **Services**
page instead of provisioning a billed hosting plan.

Operator-provisioned orders appear in the organization's orders and
subscriptions like customer orders. Service types opt in with `$provisionRoute`.

Each organization has its own Stripe customer, created at its first purchase
from the organization's billing contact (name, email and optional address) with
the organization name as the business name. Customers must enter a billing
contact when creating an organization; operators must too while Customer
Portals are enabled. Older organizations without a contact fall back to the
purchasing owner's name and email. Owners edit the contact under **Settings**;
changes are pushed to Stripe immediately (a failed push is shown as pending and
retried at the next billing action), and `customer.updated` webhooks copy changes
made in Stripe back to Aeris unless a newer Aeris edit exists. Stripe emails
invoices and receipts to that contact according to your Stripe billing email
settings. Organizations still linked to a Stripe customer shared with another
organization (created before per-organization customers) are never synced, and
Stripe's combined billing portal stays disabled for them.

Owners can resume an open checkout or cancel an unpaid order; operators can
also cancel it. After checkout expiry, owners can review current plan terms and
start a new checkout after Aeris confirms the previous session expired unpaid.
Each attempt remains recorded for late-payment recovery. If Stripe cannot
confirm the previous outcome, the owner must contact support before retrying.
Owners can start an order from **Services**, choosing a payment method when
more than one is enabled. Under **Billing**, owners
can search orders by site or plan. All orders are shown by default and can be
filtered by status. Superseded retry attempts remain hidden unless they require
recovery.

Operators choose Yes or No for custom-domain inclusion separately for each
offered environment. Domains are included in the hosting plan price, not sold
as separate add-ons; price the plan accordingly. The selection is snapshotted
with the order, so later catalogue edits do not change existing
entitlements. Each included environment supports one custom domain.

Organization owners add and verify exact domain names under Domains using a
DNS TXT challenge. Owners, and site administrators on their assigned sites, can
then use **Manage custom domain** on a site's environment. It prepares
an unused verified domain for that environment and displays the Cloudflare
routing and certificate records. DNS and TLS must be confirmed before changing
the WordPress address. For plan-linked sites, the environment must belong to the
same site and active hosting subscription that includes the domain; inclusion
cannot be borrowed from another plan, site or environment. Complimentary sites
created without a hosting-plan link can also connect one verified organization
domain per environment, without a subscription. Return to the managed address before
removing a prepared connection. Unconfirmed cutovers retain their reservation
and offer a status check without repeating content changes. Uncertain provider
cleanup requires operator inspection rather than silently freeing a hostname.

Stripe requires a Checkout Session expiration at least 30 minutes after its
creation. Aeris requests expiration with a one-minute network buffer and asks
Stripe to expire open sessions after 30 minutes through the scheduler. If the
scheduler is down, Stripe's own expiration is the fallback; worker holds last
at most one hour, and payments arriving after release require recovery/refund.
Run the Laravel scheduler continuously and monitor pending recovery notices.

Customer SSH is off by default for each organization and can be enabled by an
operator or an organization owner. Owners and assigned site administrators manage only their own
public keys on each environment. Operator and authorized customer keys are aggregated
server-side. Changes and revocations are retried when workers cannot confirm
them; a pending warning means access may still be active. Native SSH still
requires the existing worker and Cloudflare setup.

## Feature extension API

Composer packages register immutable definitions with `MM\Aeris\Features\Features`
from their Laravel service provider. Native settings navigation and Cloudflare
use this same registry; no edits to the Aeris provider or navigation views are
required to contribute another extension.

```php
use Illuminate\Support\ServiceProvider;
use MM\Aeris\Features\Feature;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\Page;
use MM\Aeris\Features\Scope;
use MM\Aeris\Features\Setting;

class SupportServiceProvider extends ServiceProvider
{
    /**
     * Register the package's views, pages and configuration.
     *
     * @param  Features  $features  Aeris extension registry.
     * @return void
     */
    public function boot(Features $features): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'support');
        $features->register(new Feature('acme.support', 'Support', pages: [
            new Page('overview', 'Support', 'support::overview', section: 'workspace'),
            new Page('organization', 'Support', 'support::organization',
                scope: Scope::Organization, section: 'organization'),
        ], settings: [
            new Setting('email', 'Support email', ['required', 'email']),
            new Setting('reference', 'Support reference', ['nullable', 'string', 'max:80'],
                scope: Scope::Organization),
        ]));
    }
}
```

Register the provider through the package's usual `extra.laravel.providers`.
Definitions have stable identifiers; duplicate feature, form and integration
identifiers are errors. Feature dependencies and boolean `enabled` callbacks
control page, card, form and integration contributions. Dependency cycles and
invalid callback results are explicit errors, not silent defaults.

### Mail senders and backup storage

A feature can advertise capabilities that operators select in core settings:

- `mailers: [new MailSender($id, $title, $available, $transport, $verify)]`
  offers a Symfony mail transport as an operator or customer sender on
  **Settings > Mail**. `$available` must be a cheap check without network
  calls; the optional `$verify` runs a live check when the sender is selected.
- `backupStorage: [new BackupStorage($id, $title, $locations, $owns, $label, $disk, $prepare)]`
  offers backup locations for sites and as the default for new sites on
  **Settings > Backups** (default **Local storage**). Handles must be unique
  to the provider; existing backups keep using their recorded handle while the
  feature is disabled.

Sender and storage identifiers must be unique across features; `default`
(mail) and `aeris` (storage) are reserved for the core options.

### Service types

`serviceTypes: [new ServiceType($id, $title, $plansTitle, $planTitle, $prefix, $planForm, $validate, $describe, $summary, $formData, $settings, $provisionRoute)]`
adds a purchasable service with its own plan catalogue tab under **Services >
Plans**. `$planForm` is a namespaced partial for the type's specification
fields, which renders inside the shared plan form after name, currency and
prices. `$validate` receives the request and returns the type's plan
attributes. `$describe` builds the Stripe product description, and `$summary`
returns display lines for the plan table. `$prefix` (no colon) is prepended to
every plan name as `<prefix>: <name>` in Aeris and Stripe. Plans store their
`service_type`. Types from disabled features are hidden from the catalogue, but
can still be resolved for existing plans.

`$settings` declares operator-scoped `Setting` fields that apply only to the
service. They appear as a tab named after the service on the owning feature's
settings page (`/settings/extensions/{feature}/services/{type}`) and are stored
separately from the feature's own settings. Read them with
`app(FeatureSettings::class)->serviceValues($type)`.

`$provisionRoute` names an operator route that provisions the service for a
customer organization. When set, a **Provision {title}** button appears on the
Orders and Subscriptions pages and on organization pages (with
`?organization={id}`), for super administrators while Customer Services are
enabled.

### Pages, cards and forms

`Page` declares a namespaced **content view**, not another application layout.
The generated page keeps the Aeris shell. `data` and `visible` callbacks receive
the current request and optional organization; data is resolved only after
authorization. Use `route` only to link an existing, independently guarded route.
Set `icon` to a shared SVG sprite name for navigation; it defaults to `settings`.

Operator pages require a super administrator. Organization pages require a
super administrator or an organization manager explicitly assigned to that
organization. These are the existing operator roles, not the separate customer
roles. An extension cannot widen that boundary with a visibility callback.

Register `Card` contributions for `dashboard`, `organization`, or
`feature.<feature-id>.<page-id>` slots. They use the same scope and visibility
checks as pages. Compose content with:

- `<x-aeris::card>` with optional `header` and `footer` slots.
- `<x-aeris::table>` with a `head` slot and body rows.
- `<x-aeris::icon-action icon="delete" label="Remove assignment" type="submit" />`
  inside an existing action bar; labels supply accessible names and tooltips.
- `<x-aeris::form name="acme.feedback" action="..." method="post">` for a registered
  `Form`. Fields use the existing named Aeris field arrays: `label`, `type`,
  `rules`, `options`, `default`, `help`, and optional custom `view`.

`FormFields::validate()` validates a custom form in a package's own authorized
controller. Packages own their submission routes and domain persistence; form
rendering never grants permission or automatically provisions a site. Forms add
CSRF and method spoofing for write methods, but not for GET forms.

Use the existing semantic classes and CSS component/page structure.
Namespaced views can push their own published asset files to the `styles` and
`scripts` layout stacks. Keep JavaScript in modules, initialize navigation-aware
behaviour using the existing frontend patterns, and avoid inline styles.

### Ordered native form filters

Filters receive a value followed by explicit context. Lower priorities execute
first; equal priorities retain registration order. `removeFilter()` removes
the same callback at its priority. Assigning an owning feature skips the callback
when that feature is disabled.

```php
$features->addFilter('forms.site.fields',
    fn (array $fields, string $operation): array => $fields + [
        'billing_reference' => [
            'label' => 'Billing reference',
            'rules' => ['nullable', 'string', 'max:80'],
        ],
    ], feature: 'acme.support');
```

Native forms are `user`, `organization` and `site`. `forms.<id>` filters a `Form`
definition, including its title; `forms.<id>.fields` filters fields for rendering
**and validation**, receiving the operation and request. Existing `aeris.forms`
configuration remains supported. Native contextual titles run at priority zero.

Native core fields, credentials, ownership, worker selection and resource
constraints cannot be replaced through extension fields. Packages adding
persisted attributes must supply the corresponding migrations. Validated site
attributes save inside the site reservation transaction and are never forwarded
to workers. User and organization model extensions remain supported.

### Scoped settings and integrations

Declared settings appear in operator settings or the selected organization's
navigation. Storage is isolated by feature and scope, encrypted and excluded
from model serialization. Organization settings do **not** inherit operator
settings or permissions. Configuration pages remain accessible to authorized
users when the feature is disabled, allowing it to be configured again.

`FeatureSettings::values()` resolves declared defaults and saved values;
`save()` validates an authorized request. A setting marked `secret: true` uses
a masked text input, never redisplays its value and preserves an existing value
when left blank. Required secrets must be supplied initially. Feature settings
payloads are excluded from flashed validation input; re-enter non-secret fields
after an error.

An `Integration` definition supplies its provider identifier, directory view
and boolean connection predicate for the existing encrypted integration model.
Packages retain their own provider-specific connection, health-check, webhook
and safe-disconnection services and guarded routes. Disabling a feature does not
delete retained integrations or domain data.

### Markdown help guides

Native drawer content lives in `resources/guides/`, with one `.md` file per
guide matching its existing view identifier. For example, edit
`resources/guides/integrations/cloudflare/account.md` to change the Cloudflare
account guide. Use normal Markdown paragraphs, lists, headings, emphasis, links,
inline code, fenced code blocks and blockquotes (for notes).

Publish editable application copies with:

```sh
php artisan vendor:publish --tag=aeris-guides
```

A corresponding file in `resources/guides/vendor/aeris/` takes precedence over
the package default. Only overridden files need to exist. Unreadable overrides
and missing guides raise an explicit error. Content is read at render time;
editing Markdown does not require rebuilding assets or configuration caches.
Do not use `--force` when republishing unless you intend to replace your edits.

Small Blade adapters in `resources/views/guides/` provide the dynamic context.
They render Markdown through `MM\Aeris\Support\GuideMarkdown` using Laravel's
`Str::markdown()` and keep the existing authorized-page trigger, inert template
and accessible drawer. There is no public guide endpoint or browser-side parser.
Existing published Blade guide overrides still take precedence.

Dynamic values use `{{ site_title }}`-style placeholders supplied explicitly
by the adapter. Values are treated as plain text, not Markdown or Blade.
Optional sections use Markdown comments:

```md
<!-- if:automatic_domains -->
We'll set up a site address for you.
<!-- endif -->
```

The adapter must supply a boolean for each named condition; sections cannot be
nested. Missing placeholders, missing conditions and malformed sections raise
errors. Raw HTML and unsafe link destinations are disabled. Markdown files
never execute PHP or Blade directives.

The old native `config/aeris-guides-copy.php` is no longer used. Move published
guide-body overrides into the matching Markdown file; native guide-title keys
formerly under `aeris-copy.guides` now live under
`aeris-copy.pages.guide-titles` with the same remaining key path. Rebuild the
configuration cache after changing title overrides.

### Optional package copy and help guides

Literal labels and custom views remain valid. Packages that want publishable
copy can follow the native structure without sharing or overwriting native keys:

```php
use MM\Aeris\Support\Copy;

Copy::registerNamespace('acme-support', [
    'pages' => __DIR__.'/../config/acme-support-page-copy.php',
    'guides' => __DIR__.'/../config/acme-support-guides-copy.php',
]);
$this->publishes([
    __DIR__.'/../config/acme-support-page-copy.php' => config_path('acme-support-page-copy.php'),
    __DIR__.'/../config/acme-support-guides-copy.php' => config_path('acme-support-guides-copy.php'),
], ['acme-support-copy', 'aeris-copy']);
```

Call this from the package provider's `register()` method. Files return
hierarchical arrays. Published host overrides use the file's basename as their
config key and merge recursively over defaults. Supported groups are `pages`,
`forms`, `guides` and `messages`. Package namespaces use letters, numbers, dashes
and underscores, without dots.

Read values with `Copy::text('extensions.acme-support.pages.overview.title')`
or `@copy('extensions.acme-support.guides.overview.body')`; placeholders work
exactly as they do for native copy. Namespace data survives native copy merging
regardless of provider order. Rebuild Laravel's configuration cache after
installing a package or changing published configuration.

Register `Guide` definitions in a feature's `guides` array:

```php
new \MM\Aeris\Features\Guide(
    'acme.support.overview',
    Copy::text('extensions.acme-support.guides.overview.title'),
    'support::guides.overview',
)
```

Use `<x-aeris::guide name="acme.support.overview" />` in an authorized page, card
or form. It renders the existing help trigger and opens the existing drawer,
with its keyboard, focus and navigation behaviour unchanged. Guide views can
use optional copy configuration or hard-coded content. Disabled features'
guides do not render. Existing native guide includes remain compatible; there
is no new public guide endpoint.

## Resizing environments

Stop an environment before changing its resource limits. Choose an available
size or expand **Adjust per-service limits** to change individual CPU and memory
ceilings, including SSH memory for VS Code Server. Custom limits remain subject
to worker capacity checks on save and start; sufficient capacity does not
guarantee that a workload will fit its individual limits.

Resize totals and profile availability include worker-reported additional
service limits, such as managed DNS. Update workers before using these controls:
workers without `resource_overhead` metadata cannot be resized through the new
portal. All stopped environments retain their CPU, memory and disk reservations
until purged.
Newer workers also report `new_environment_overhead` for placement previews.
Migration previews do not reserve destination capacity. Workers supporting
renewable restore holds reserve the full allocation and overhead of every
moving environment before source backups start, including stopped environments.
The hold is renewed during the move and released after all restores settle.
If it expires or its outcome is uncertain, inspect the operation before
releasing it; the portal does not replace an expired hold. Older workers use
unreserved previews that account for running environments and one sequential
stopped restore at peak. Workers without overhead metadata may underestimate
capacity.

## SSH and development access

Every environment has its own **native SSH** page, reached from the terminal icon
on its environment card. **Browser editing** remains Development-only and is
independent of SSH. Both require the Cloudflare Domains & Tunnels integration
and a configured managed site hostname. Browser editing uses the existing worker
tunnel and a separate HTTPS origin with one-use portal handoffs; developers do
not install a Cloudflare client or authenticate through Cloudflare Access.

For native SSH, operators configure the worker with
`aeris configure --ssh-bind-address <reachable-bind> --ssh-public-host <host-or-IP>`
and permit its published SSH ports through their firewall. No firewall changes
are automatic. Public keys can be pasted or uploaded; private keys stay on the
developer's computer. Use any SSH client or its usual VS Code Remote - SSH setup;
the portal no longer launches desktop VS Code.

Available, configured supporting workers provision a DNS-only `ssh.<site-hostname>` record
when publishing each Development site, or on the first SSH enable for any environment after worker
configuration. Occupied generated SSH names receive a stable suffix; unrelated
records are never adopted or overwritten. The DNS-only name exposes the worker
address and connects directly, not through the Cloudflare tunnel. Strict host-key
verification is available through downloadable connection and known-host files.

Native SSH mounts the application's workspace and a private SSH home. For Meros,
the workspace is the WordPress document root (`/var/www/html/public`), not the
Composer project root. For Laravel, it is the project root (`/var/www/html`).
This is not a full chroot. SSH and browser editing each expire after
30 idle minutes with a five-minute warning. Terminal or VS Code activity extends
SSH access; keepalives and SFTP traffic alone do not. Close browser editing and
disable SSH separately before backups, synchronization or other data operations.
Disabling SSH retains public keys and does not close the browser editor. Legacy
desktop editor sessions must be closed before enabling native SSH. SSH outside
Development requires a worker that reports `environment_ssh_supported`. The suggested SSH memory is
512 MiB for Development and 256 MiB elsewhere. A Development SSH container at
256 MiB has run out of memory with VS Code; 512 MiB is only a starting point and
should be tested with the intended workload. Saved sizes are not changed.

User-chosen short names and custom domains are not automatically renamed.
Duplicate short names and exact verified or actively reserved domains return
field errors. Unverified domain challenges in different organizations remain
permitted to prevent a pending claim from blocking its real owner; only one
organization can verify the exact hostname. Late Cloudflare hostname collisions
retain accepted site records and explicitly warn not to create the site again.

## WordPress runtime releases

On a worker's **WordPress runtime** page, a super administrator can review a
published release and explicitly select its immutable image digest as the
default for new environments. Existing environments are not changed. The
worker must support runtime selection, and the release images must already be
published. New releases show the built PHP, WP-CLI, Composer, Node.js and npm
versions for each architecture; older releases show that this information is
unavailable. Node.js and npm are included in development tools.
Environment cards show the installed runtime version recorded by the latest
successful status check or manual refresh, with "Not recorded" for environments
that have not yet reported a pinned release. Run portal migrations when updating.
The environment runtime review uses the same component table as worker defaults.

An existing ready environment with a pinned runtime can be upgraded from its
environment's **WordPress runtime** page. Review the release and confirm the
environment slug before starting. Aeris fences all environments in the site
group, takes and verifies a safety backup, and imports the database into a
fresh instance. MariaDB series downgrades are rejected. The original database
and safety backup are retained; allow enough disk space for the backup, its
extraction, and the new database.

Close development theme editing before approval. Runtime changes require the
same durable database/Redis queue and private backup storage as site backups.
Starting a change returns to the site page, where background monitoring updates
the shared Site activity display and provides inspection/recovery controls.
Healthy runtime reservations show progress, not an unconfirmed-operation warning;
runtime errors, unknown outcomes and unrecognized reservations still need attention.
**Logs > Simple** explicitly records site runtime requests, starts, confirmed
outcomes, failures, recovery and cancellation, including source and target versions
and site/environment/worker references. Intermediate phases remain in Verbose.
Runtime monitoring failures are recorded without exception details or worker output.
The worker's existing safety snapshot is archived into the selected private
backup storage, verified by byte count and SHA-256, and listed as a Runtime
change safety snapshot. No second worker backup is started. Its worker copy
remains protected until the runtime operation settles and private archival
completes; unfinished or failed operations also protect the portal copy.

If a submission or recovery response
is unconfirmed, check its status or retry the same operation rather than
starting another. Failures remain fenced. An explicitly approved recovery
imports the safety backup into another fresh database under the previous
runtime and restores its files; changes after that backup are not included.
Interrupted work, incomplete backups, damaged snapshots or orphaned processes
may require manual worker inspection and cannot always be recovered
automatically. Do not remove retained data until the outcome has been verified.

## Demo sites

The Demo Site feature requires connected Cloudflare domains and tunnels. Its
settings can provision one development source on a Cloudflare-enabled worker,
and configure the lifetime and additional database tables for future clones.
Use a dedicated source without production secrets or connections to shared
services: plugins and themes can retain external integrations in a clone.
If source provisioning has an uncertain outcome, the source reservation is
retained for inspection rather than creating another source.

The source remains a permanent `dev` environment; only disposable clones receive
`AERIS_ENVIRONMENT_TYPE=demo`. **Settings > Demo Site** can provision a test clone
using an existing portal-wide token with `demos:write` (no token secret is entered).
It calls the same reservation service and queued provisioning/cleanup as the REST
API. Save the settings first, then refresh the recent-clones table to follow
provisioning, expiry and confirmed cleanup. Administrator credentials can be
revealed once in the UI or claimed once through the API, never both.

Demo runtimes expose `AERIS_DEMO_LIFETIME_SECONDS`, `AERIS_DEMO_STARTED_AT` and
`AERIS_DEMO_EXPIRES_AT` as environment variables and PHP constants. The timestamps
are Unix seconds (UTC). The lifetime starts after the restored site is first
verified ready, before publishing it; the final containers are recreated with
that same persisted clock. The timestamp variables are empty and the corresponding
PHP constants are `null` while provisioning. Restarts do not extend the deadline.
Non-demo sources do not define these PHP constants. Themes can use:

```php
if (defined('AERIS_ENVIRONMENT_TYPE') && AERIS_ENVIRONMENT_TYPE === 'demo'
    && defined('AERIS_DEMO_EXPIRES_AT') && AERIS_DEMO_EXPIRES_AT !== null) {
    $remainingSeconds = max(0, AERIS_DEMO_EXPIRES_AT - time());
}
```

Countdown metadata requires the updated worker and runtime templates/bootstrap.
Publish a new runtime release and use it for the source before taking the clone's
backup: clones intentionally retain the source's pinned runtime, not the worker's
new default. Reload long-running portal queue workers after code updates.

Demo cloning is experimental. A portal-wide API token with `demos:write` can:

- `POST /api/v1/demos` with an `Idempotency-Key` header to reserve a clone.
  Retry the same key with the same token after a lost response.
- `GET /api/v1/demos/{id}` to poll its state and expiry.
- `POST /api/v1/demos/{id}/credentials` once it is ready to retrieve the
  WordPress administrator username, password and URL. Credentials are erased
  on claim, so a lost claim response cannot be recovered.

The worker independently stops expired demos and destroys their site files and
database, retaining the hostname reservation until portal cleanup. The Laravel
scheduler and queue retry portal-owned route, worker-record and source-backup
cleanup; uncertain operations remain fenced for inspection. Run the scheduler and a database or Redis queue
with `retry_after` greater than 1050 seconds. A revoked token cannot retrieve a
demo's credentials. WordPress plugins and themes can retain integrations and
other private data; table resets do not provide complete isolation.
New source backups record their runtime so a clone uses the source release,
not a subsequently selected worker default. Older backups without runtime
metadata cannot be used for demo cloning. A source without a pinned release
still uses the worker's shared legacy templates and cannot provide the same
immutable-runtime guarantee.

## Email notifications and mail log

Notifications are grouped by category (users, customers, organisation, site
environments, site operations, site availability and billing). Each settings
screen shows the categories that apply to it. The three site categories are
shown in **Settings > Mail** only while the Web Hosting feature is enabled,
and on organisation and site screens only while the Web Hosting customer service
is enabled. Saving a form keeps any existing selections it does not show. Opt-in notifications are **off by default**;
notifications marked **Always sent** cannot be turned off.

- **Settings > Mail** (super administrators): recipients and opt-in
  notifications for all of Aeris. Opt-in: new users, password changes, new
  customer registrations (when customer portals are enabled) and new
  environments. Always sent: every operation failure, down and recovery, and
  new, ending and ended subscriptions. When no recipients are listed, always-sent
  notifications go to every super administrator.
- **Organisation settings > Notifications**, operator side: **Operator
  notifications** for that organisation's sites (environment, operation and
  availability events). It is available whenever the Web Hosting feature is
  enabled, including for operator-run organisations without customer portals.
  Super administrators and assigned organisation managers can edit it, and
  recipients default to the signed-in operator. Emails link back to the
  operator portal.
- **Organisation settings > Notifications**, customer side (customer owners,
  and authorised operators under **Customer notifications**): shared recipients
  for new organisation users and environment, operation and availability
  notifications across every site. Recipients default to the signed-in owner.
- **Site notifications** on each customer site page: owners share one group per
  site; site administrators keep personal settings for each assigned site.
- Customer billing emails come from Stripe and go to the billing contact; see
  the Stripe guide for the Dashboard settings to enable. Aeris also always
  emails the billing contact (or verified owners when none is set) when a
  subscription is set to end.
- Enter explicit email addresses, including your own if desired. Clearing all
  selections disables that group's opt-in notifications.
- Start/stop notifications describe requested operations, not ordinary status
  polling; an unconfirmed worker outcome is a failure notification.
- Each address receives one message per event, however many groups or
  always-sent rules include it. Delivery rechecks current selections and site
  administrator access; revoking a site assignment stops its pending
  notifications. Shared customer notifications require at least one verified
  owner who satisfies the organisation's MFA policy.

All portal email goes through one of two senders chosen on **Settings > Mail**:
operator mail (alerts and order notices for operators) and customer mail
(invitations, verification, password resets and customer alerts). Each defaults
to the host's configured Laravel mailer; `MAIL_MAILER=log` is suitable for local
testing. Each audience also has an optional From address (default
`MAIL_FROM_ADDRESS`) and From name (default the portal name). **Send test email**
sends a message to the signed-in operator through the saved sender.
The scheduler runs `php artisan aeris:alerts-dispatch` every minute. A durable
database or Redis queue consumer must be running; `retry_after` must exceed
the alert job's 60-second timeout. Keep the environment-monitoring queue
consumer running too.

`AERIS_ALERT_QUEUE_CONNECTION` defaults to `QUEUE_CONNECTION` (or `database`);
`AERIS_ALERT_QUEUE` defaults to that connection's queue. For a separate queue,
set `AERIS_ALERT_QUEUE=alerts` and run, for example:

```sh
php artisan queue:work database --queue=alerts --timeout=60 --tries=1
```

Queue workers keep the configuration and copy they booted with. After updating
Aeris or changing config, run `php artisan queue:restart` so your process
manager starts fresh workers; otherwise stale workers can fail alert sends that
the settings page test email (a fresh web request) delivers successfully.

The transactional outbox retries failed transport attempts with backoff, up to
eight attempts. The normal scheduler recovers abandoned queue leases. A mailer
can accept a message immediately before a process crashes, so a recovery retry
can occasionally duplicate it; SMTP delivery is not exactly-once.

**Logs > Mail** is a password-confirmed, super-administrator audit of message
times, subjects and To/Cc/Bcc recipients, including messages sent outside the alert
system. It works with log-only and sending transports. Alert records also show
queued, failed and cancelled attempts. **Processed by mailer** means transport
acceptance, not inbox delivery. Subjects are searchable; older entries without a
recorded subject show a dash. The dedicated `aeris-mail` daily channel contains
no bodies or shared logging context and uses the portal's log-retention setting.
Laravel's separate log mail transport still writes the complete email
to its configured normal log channel.

When Customer Services is enabled, **Logs > Stripe** lists every Stripe API call
and webhook from the dedicated `aeris-stripe` daily channel. API calls record
the method, path, HTTP status, Stripe `Request-Id` and error, and webhooks
record whether they were processed, rejected or failed. Use the request ID to
find the call in the Stripe Dashboard's request logs. The channel holds no
request bodies or credentials and follows the portal's log-retention setting.

Features can advertise extra senders by registering `MailSender` descriptors
in a `Feature`'s `mailers` group; available senders appear in both selects.
If a selected sender becomes unavailable, mail fails rather than falling back
to another sender: alert deliveries stay in the outbox for retry, customer
email failures are reported to the user, and **Settings > Mail** shows a warning.

### Cloudflare email

A connected Cloudflare account is offered as the **Cloudflare Email Service**
sender. Selecting it checks the token using Cloudflare SMTP authentication
without sending a message; it requires **Email Sending: Edit**. **Check email
sending** on the Cloudflare page repeats the check; after a failed check
Cloudflare is not offered until a check succeeds. Onboard the sender's domain
in Cloudflare Email Sending for the selected account first. Authentication does
not verify domain ownership or recipient eligibility, and Cloudflare's plan
limits apply. Cloudflare cannot be disconnected while either audience uses it.

## Environment down detection

Enable **Down detection** on an individual environment. Down and recovery
emails always go to the **Settings > Mail** recipients; organisation and site
recipients can opt in to them in their notification settings. A compatible worker advertises
`uptime_supported`; older workers must be updated before monitoring can be
applied. The portal reconciles the preference at its next scheduled environment
status check. `AERIS_WORKER_STATUS_ENABLED` must remain enabled.

REST clients with `sites:write` can opt in during provisioning by including
`"uptime_enabled": true` in `POST /api/v1/sites`,
`POST /api/v1/sites/{site}/environments`, or
`POST /api/v1/sites/{site}/environment-seeds` (remote environment preparation).
Omitting this optional boolean leaves monitoring disabled on the new environment.
The preference is retained while provisioning and reconciled once worker ownership
is confirmed; it does not mean the worker is already monitoring.

For an existing environment, use
`PUT /api/v1/sites/{site}/environments/{environment}/uptime` with
`{"enabled": true}` or `{"enabled": false}`. Enabling an unconfirmed environment
or one with a pending worker action/deletion returns `409`. Repeating an unchanged
preference preserves its revision. Organisation tokens can update only their own
sites. Environment resources expose `uptime_enabled`, `uptime_state` and
`uptime_error`, without internal monitoring tokens or transition history.
Older workers report monitoring unavailable during reconciliation; email
subscriptions remain a separate opt-in.

The worker checks its local application at one-minute intervals with a
five-second probe deadline. Three consecutive unsuccessful checks produce one
down event; the next successful check produces a recovery. A healthy initial
baseline does not send recovery mail. HTTP 2xx/3xx responses count as responding;
redirects are not followed. Planned worker operations and intentional stops
pause checks. Unexpected application/container failure is still monitored.

This is **worker-local application monitoring**, not a public DNS, Cloudflare
or external network check. An unreachable worker or a stale observation is
shown as unknown rather than being presented as a confirmed application outage.
There is no down email solely because the worker or portal is unreachable.
The worker retains its last 100 transitions across restarts so outages and
recoveries between portal polls can still be collected. Expired history is
reported explicitly. Worker moves restart the portal's history cursor for the
new placement, and disabling monitoring cancels pending availability emails.
Allow for worker checks, portal polling and queue processing when testing alerts.

## Environment sizing API

With `sites:read`, `GET /api/v1/sizes` returns the portal-defined sizes; add
`?environment=production` to select one environment type. With `workers:read`,
`GET /api/v1/workers/{id}/sizes?environment=production` adds an `available`
capacity verdict for each size. Optionally supply `site_id` with `sites:read`
to inspect `worker_assigned` and `placement_supported` for that site. The
capacity response may include `environments_registered`, counting worker
records including stopped and failed environments. Availability is a
point-in-time preview, not a reservation; admission is checked again when
provisioning.

Portal-wide credentials can inspect any registered worker and, with
`organizations:write`, assign it using
`POST /api/v1/organizations/{id}/workers` and `worker_connection_id`.
Organization credentials can inspect only assigned workers and cannot assign
workers. Assigning a worker does not itself move any environments.

To provision, send the selected `size_id` and `worker_connection_id` to the site
or environment creation endpoint. The worker must still have capacity for the
selected portal size when the request is admitted.
Each environment has its own reservation; future environments consume no capacity.

On the worker bundle form, optionally enter the container host's CPU cores and
RAM to review estimated environment capacity. The bundle includes initial
resource defaults and customization instructions. The installer checks the actual host and lets the installer
override those defaults. These estimates do not reserve capacity or include
disk quotas; additional headroom is needed when the host is shared. Resource
defaults require a worker release that supports bundle resource sizing.

The requesting super-administrator can return to an unclaimed, unexpired bundle
download from the worker connections list or worker details page. Downloads
remain private and single-use; an interrupted claimed download cannot be replayed.

Selective synchronization can be requested with
`POST /api/v1/sites/{site}/synchronizations` using `source`, `destination`,
`overwrite_confirmation: true` and a `selection` containing `theme`, `plugins`,
`uploads`, `database` and `tables`. A production destination also requires
`production_confirmation: "production"`. Source table names can be read from
`GET /api/v1/sites/{site}/environments/{environment}/sync-tables`.
Clone with `POST /api/v1/sites/{site}/clone`, `source`, `destination` and
`confirmation: "overwrite"`. For a new destination, optionally specify an
organization-assigned `worker_connection_id`; it must have environment capacity.
For a new noncommercial destination, optionally specify a catalog `size_id`; its exact
limits are used. Without a size, the clone inherits the source's common resource
limits; a worker with a hosting-size policy requires an available catalog size.
The full database and administrator
accounts are copied. Existing destinations remain on their current worker.
Both requests return an operation ID; inspect it
at `GET /api/v1/sites/{site}/synchronizations/{id}` or
`GET /api/v1/sites/{site}/recoveries/{id}`, respectively. These operations
retain their normal backup and safety checks. Inspect an uncertain sync without
repeating it using `POST /api/v1/sites/{site}/synchronizations/{id}/reconcile`;
`resume_monitoring: true` resumes monitoring of the original operation.
For a fresh environment on a different worker, first inspect
`GET /api/v1/sites/{site}/environments/capacity?name=staging&worker_connection_id={id}`,
then submit the selected `size_id`, `name`, and an assigned
`worker_connection_id` to `POST /api/v1/sites/{site}/environments` or
`POST /api/v1/sites/{site}/environment-seeds`.
Do not include administrator credentials in this request. The operation ID is
returned for inspection at `GET /api/v1/sites/{site}/recoveries/{id}`. Once its
phase is `awaiting_credentials`, submit `admin_user`, `admin_email`, `password`
and `password_confirmation` to
`POST /api/v1/sites/{site}/environment-seeds/{id}/create`. The original theme
is transferred; WordPress and its administrator are installed fresh, without
copying the source database. The browser uses the same two-step workflow.
Both workers must support theme seeds and distributed synchronization. A new
worker-local group and an additional environment both require available resources.
Grouped fresh provisioning also requires the destination
worker to advertise `theme_seed_group_supported`. Environment and resource
capacity are checked again at admission.

To pause preparation, POST to `environment-seeds/{id}/pause`; after inspecting
the operation, POST `{"confirmation":"inspect"}` to its `resume` endpoint.
Creation is never replayed after an uncertain outcome. Inspect the worker and
any managed route, then use `environment-seeds/{id}/release` with
`{"confirmation":"release","inspected":true}` only after resolving any
inconsistent state. Unconfirmed source exports, uploads or routing retain their
reservations. These paths are relative to `/api/v1/sites/{site}/`; mutating them
requires `sites:write`.

Environments on different workers can synchronize when every worker is
assigned to the organization, the site has no whole-site guarantee, and both
workers advertise distributed synchronization support. A pair on the same
worker uses that worker's verified local group root, even when other
environments are remote.
Distributed synchronization uses Aeris's native worker protocol and the
selection submitted for each operation; it does not apply the legacy
worker-local synchronization policy or require cross-worker SSH. Meros's
standalone synchronization remains separate.
After a completed sync, retained worker-side safety backups are retried by the
scheduled `aeris:sync-backup-cleanup` command; the portal backup is preserved.
When SSH revocation interrupts a distributed sync, the cancellation request is
recorded before waiting for the coordinator. SSH is not disabled until both
worker fences and the safety backup have settled; an uncertain result remains
reserved for inspection.
For native selective sync, SSH revocation requests cancellation while retaining
the worker fence and waits for the reserved destination safety backup to
settle; the snapshot may still need to be started or completed. An operator
must inspect and release the sync before retrying SSH revocation. A worker
without retained cancellation support cannot perform this cancellation.
SSH revocation is currently a service-level operation, not a portal UI or REST
endpoint.
Cross-worker recovery requires its originally approved organization and
placements to remain unchanged and assigned. If those checks fail, or an older
recovery lacks its placement snapshot, the recovery remains fenced for
inspection rather than continuing automatically.

## Interrupted backup transfers

The site record shows active and uncertain operations. A super administrator can
request cancellation of a backup transfer by confirming the site slug. This
pauses related retries and asks current portal transfer code to stop; it does
not stop worker backups or containers. Existing processes running older code or
blocked storage drivers may continue. Inspect the worker and queue process
before resuming or releasing reservations; cancellation remains unconfirmed
until that inspection. No site data or volumes are deleted by the request.

The site record also offers a super-administrator emergency stop. It first
records a site block, pauses tracked transfers and advances recovery and sync
generations so in-flight jobs stop at their next check, then requests worker
stops for the current environments and any affected migration placements.
Results are recorded per placement; unreachable or timed-out workers are
unconfirmed. From **Needs attention**, a super-administrator can check the
workers, retry unconfirmed stops and release the site.

Release requires every recorded worker placement to pass generation-bound
inspection and release. It also requires proof that no portal queue process is
still running an interrupted move, restore, sync, backup or runtime change.
Each attempt of those jobs records the queue consumer that ran it; the attempt
is proven finished when the job returns, or when that consumer later reports
idle, stops or is found dead on the same host. When proof is missing, release
shows the queue consumers and offers **Restart queue workers**
(`queue:restart`, which needs a database or Redis queue and a process manager
that restarts consumers). The operator can then confirm the restart to release
without proof. After release, moves, restores and syncs are paused and can be
resumed from their own controls; their safety backups return to the owning
operation; standalone backups are marked stopped so a new one can be taken.
Finished attempt history is pruned daily.

For a runtime request that was never accepted, release asks the worker to
durably cancel the original UUID first. The worker must confirm there is no
runtime journal, active runtime reservation or safety backup. Delayed
submissions of that UUID remain rejected after release or restart. The portal
clears that runtime reservation and leaves the environment stopped; accepted
runtime changes still require normal settlement or recovery.

## Operation problems

Moves, restores, clones, syncs, backups and runtime changes record a fixed
problem code (`error_code`), a readable explanation, optional technical detail
and a failure count. Errors from unexpected exceptions only record the class
name, so private paths never reach the page.

Problems Aeris can retry (an unreachable worker, a temporary worker or route
failure, a reservation conflict) show as **Retrying…** until three attempts
fail or two minutes pass; only then do they appear in **Needs attention**.
Problems that need a decision, such as a changed destination or an unconfirmed
outcome, stop retries immediately and hold the operation as unconfirmed.

Every action in **Needs attention**, the recovery and sync panels and the
runtime controls comes from one registry (`IssueActions`). It decides which role
may take an action and whether the operation's current state allows it, and the
controllers enforce the same rules: a forbidden role gets 403 and a state that
has moved on gets 409. **Check and fix** adopts an unconfirmed environment when
its worker reports the expected idle site. When an environment is pending
deletion and its worker cannot be reached, a super-administrator can remove the
record after confirming they inspected the worker. A clone or restore
interrupted while creating its worker site can be resumed: Aeris adopts a
matching worker site, or asks for credentials again when the worker has none.

Customers see the same problems without operator detail. Each one says who is
handling it: **Retrying automatically**, **Our team is resolving this**, or
**You can fix this**, which only appears when the customer has a safe
**Try again** or **Check status** action from the same registry. Quiet retries
stay hidden from customers too.

Worker tunnels have one recovery action. **Check and fix** on the Cloudflare
integration page (and on the worker's routing card) appears when a tunnel's
creation, connector start or stop, or deletion was interrupted, or when a
recorded tunnel is missing, down or has failed routes. It settles the
interrupted step by reading Cloudflare and the worker instead of repeating it:
an unconfirmed creation adopts the tunnel with the same unique name or creates
it if none exists, and an unconfirmed deletion removes the reservation only
when Cloudflare and the worker both confirm the tunnel is gone. It then
reconnects the connector, ingress and routes, except after a connector stop,
which it never restarts. An operation still within its first two minutes is
left alone. A failed route shows **Try again** in **Needs attention** for
super-administrators. **Disconnect and clean up** resumes routes and tunnels it
was deleting when it stopped; other unfinished tunnels need **Check and fix**
first.

## Site analytics

Aeris tracks production sites with a self-hosted [Umami](https://umami.is)
instance. Connect it under **Integrations > Umami**, or set
`AERIS_ANALYTICS_URL` (internal), `AERIS_ANALYTICS_PUBLIC_URL` (public HTTPS
origin), `AERIS_ANALYTICS_USERNAME` and `AERIS_ANALYTICS_PASSWORD`. Hosting
plans opt in with **Include website analytics**; operator-created sites are
always tracked.

Aeris owns every Umami team, website and user. A reconciler runs every five
minutes, and model events queue one sooner. It creates one team per site and
one website per production environment, and pushes the tracker URL and website
ID to the worker when the environment is idle. The worker exposes them to the
app as `AERIS_ANALYTICS_SCRIPT_URL` and `AERIS_ANALYTICS_WEBSITE_ID`. Dashboard
accounts are created the first time someone opens analytics; the **Open
analytics** button signs them in with a single-use, 60-second code. Site owners
and site administrators can edit by default, and readers can view; an
organization can override a member's level. View-only operators can read every
site, and organization managers can edit their assigned organizations.

The dashboard must sit behind a proxy that blocks Umami's own sign-in and
account management, such as `analytics-proxy` in the Aeris Docker kit.

## Development and testing

```sh
composer install
npm ci
npm run build
npm run test:js
vendor/bin/phpunit
vendor/bin/pint --test
```

The package migrations are a consolidated pre-release baseline: one create
migration per area (core, workers, sites, Cloudflare, settings and demos,
customer portal, customer services and alerts). Databases created from the
earlier incremental migrations are not upgraded; recreate them with
`php artisan migrate:fresh`. Add new incremental migrations after this baseline.
