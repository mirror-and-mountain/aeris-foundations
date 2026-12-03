# Aeris Foundations

The reusable Laravel package behind Aeris, namespaced `MM\Aeris`. Requires
PHP 8.3+ and Laravel 13. Install through `mirror-and-mountain/aeris` for a ready
application, or add this package to an existing Laravel application.

## Installation

```sh
composer require mirror-and-mountain/aeris-foundations:^1.0
php artisan vendor:publish --tag=aeris-config
php artisan vendor:publish --tag=aeris-assets
php artisan migrate
php artisan aeris:portal-user
```

For local development, use a Composer path repository pointing at this directory
and assign its development version `1.0.0`.

The service provider is auto-discovered. It registers namespaced views,
authenticated routes, Livewire components, console commands and the hourly
managed-SSH-key rotation schedule. Run Laravel's queue worker and scheduler.
The host must configure a persistent application key and writable storage.

The package owns the `users`, `portal_users`, `sessions` and related Aeris
tables. Remove conflicting default create-users/session migrations from a new
host **before migrating**. Keep the host's queue/cache migrations. This is a
fresh v1 schema, not an upgrade path for the former portal.

Both account types share one database but have separate `web` and `management`
guards. Existing hosts must reserve these guards and the package's route paths.
Do not install over an unrelated application's user schema without adapting it.

Publishable tags: `aeris-config`, `aeris-views`, `aeris-assets`. Republish assets
when upgrading. Browser dependencies are bundled and shipped in `public/`;
operators do not need Node. Maintainers run `npm ci && npm run build` before
releasing and commit the generated editor bundle and its license notices.

## Application configuration

Set `AERIS_NAME` (default **Aeris**) and `APP_URL` in the host `.env`. Saved
branding in portal settings overrides the initial name. See `config/aeris.php`
and the starter's `.env.example` for feature flags.

Optional **Portal support email** and **Portal support link** fields in Portal
settings add contacts to user-facing operation errors. Supply either, both, or
neither; support links must use HTTP or HTTPS. With neither, users are directed
to their portal administrator. Site pages
show dismissible error notices; organization users see plain-language messages,
while portal operators retain diagnostic details. Queue retry failures are shown
immediately, and progress indicators resume when monitoring succeeds.
Red delete icons in the environment action bars open deletion confirmation.
Development's icon is disabled until its other environments are removed.
Deletion has a busy indicator and duplicate-submit protection. Confirmed
environment deletion returns to the site page,
including when updating the remaining environment settings needs attention.

Register at least one worker in the portal before provisioning sites. Organization
sites also require a worker assignment. Existing sites without an assigned worker
remain in the portal but cannot be operated until their placement is resolved.
Check a registered connection with `php artisan aeris:worker-check <worker-id>`.
Bundled workers use individually managed TLS identities; manually registered
workers use the system trust store.

On a new portal without a worker, the management dashboard offers an optional
setup guide. It explains worker connections and optional Cloudflare domains;
skipping it changes neither configuration. Reopen it from portal settings.
Organization sites still require an assigned worker, and localhost addresses
are only accessible from the worker host unless separate routing is configured.
Portal users are managed on dedicated create, edit and delete pages; a signed-in
super admin cannot delete or demote their own account.

Site and WordPress admin links for public HTTPS addresses appear when the
environment is ready and confirmed. Localhost links are hidden by default;
set `AERIS_ALLOW_LOCAL_SITE_LINKS=true` only when portal users access the site
from the worker host. `localhost` refers to each user's browser host, not
necessarily the worker. Restart or reload cached configuration after changing it.

Without automatic Cloudflare domains, sites can use the worker-local address
`http://localhost:<port>`. To expose a site with another DNS or ingress provider,
configure its DNS, TLS and reverse proxy to reach that worker and site port,
then use the environment's **Change site address** action. Organization domains
must first pass the portal's DNS ownership challenge. The operator is responsible
for securing the origin, preserving the public hostname and confirming routing
before switching WordPress; Aeris does not configure external providers.

New staging and production environments show their generated vanity address
when automatic domains are enabled, or a localhost label otherwise (the worker
assigns the port during creation). The address is read-only unless vanity
domains and unused, verified organization domains are both available; then a
dropdown offers those choices. Custom addresses still require separate DNS
and routing setup. Submitted custom addresses are checked against the current
choices and their DNS ownership challenge before provisioning.

When automatic Cloudflare domains are enabled, the address selector instead
offers the environment's configured vanity route and prepared custom domains.
Confirm DNS, certificate validation and public routing before changing WordPress.
Prepared custom domains use the environment's vanity hostname as their Cloudflare
custom origin, so the vanity route must remain until those domains are removed.
Authorized portal users can inspect hosting details on the site page. Super
admins and assigned organization managers can repair or remove managed vanity
routes there; organization users cannot. Repair restores owned tunnel ingress
and missing DNS without changing WordPress or checking public reachability.
Customers should contact their portal administrator when managed routing must be
removed before an environment or site can be deleted.
Managed tunnel deletion also clears the disabled connector on its worker after
Cloudflare confirms deletion. Upgrade the worker alongside the portal to support
this operation. Unconfirmed connector operations and deletions retain their
reservations; stop the original request and inspect the worker and Cloudflare
before using the corresponding recovery action.

Synchronization uses a portal-managed automation key. Authorized portal
administrators can rotate it from the site's hosting details without changing
the SSH access state. Syncs automatically enable SSH temporarily if needed;
the worker restores its original state afterward.

Site managers can add a new WordPress administrator to a running environment
from its site page. The account is created only in that environment, and an
existing username or email is never changed. The portal does not store or email
the initial password; share it securely. If creation cannot be confirmed, check
WordPress before retrying. Upgrade the worker alongside the portal to use this
feature.

Hosted access requires a canonical HTTPS origin, `APP_DEBUG=false`, secure
HTTP-only cookies and explicitly trusted reverse proxies where applicable.
The starter provides this bootstrap. For another host, replace Laravel's
global `Illuminate\Http\Middleware\TrustProxies` with
`MM\Aeris\Http\Middleware\TrustPortalProxies`; never configure wildcard trust.
The same middleware must apply to the Livewire update endpoint.

## Extending account and organization forms

Add your own application migration with the extra columns, then publish
`config/aeris.php` and declare fields under `forms.portal_user`, `forms.user`
or `forms.organization`:

```php
'forms' => [
    'portal_user' => [],
    'user' => [
        'telephone' => [
            'label' => 'Telephone',
            'type' => 'text',
            'rules' => ['nullable', 'string', 'max:40'],
            'help' => 'Optional contact number.',
        ],
    ],
    'organization' => [
        'billing_reference' => [
            'label' => 'Billing reference',
            'type' => 'text',
            'rules' => ['required', 'string', 'max:80'],
            'realms' => ['portal'],
        ],
    ],
],
```

Fields render and validate on supported create/edit forms, including account
profiles, invitations, administrative user creation, organization-owner forms
and Livewire organization creation. Portal-user creation also prompts for these
fields in `aeris:portal-user`. Only configured, validated fields are persisted,
in the same transaction as core changes; custom fields need not be mass
assignable. Existing authorization and password-confirmation rules still apply.

Options:

- `type`: `text` (default), `email`, `number`, `date`, `textarea`, `select`, `checkbox`.
- `options`: value-to-label mapping for selects.
- `default`, `help`: initial value and descriptive text.
- `operations`: `['create', 'update']` by default; limit to either operation.
- `realms`: `['portal', 'user']` by default. Restrict administrative-only fields
  to `['portal']`; hidden fields are also excluded from validation/persistence.
- `create_rules` / `update_rules`: override `rules` for an operation.
- `view`: optional Blade partial receiving `field`, `name`, `value` and `id`.
  Livewire custom controls must bind to `extensionFields.<name>`.

Use scalar arrays and Laravel rule strings or rule class names so configuration
can be cached. Do not put closures into configuration. Core fields such as roles,
MFA, verification, ownership IDs and limits cannot be registered as extensions.
Unknown submitted fields are ignored. Defaults are display defaults; database
defaults/nullability must cover account creation outside these forms (for example
OAuth/onboarding), and fields restricted to a different realm.

For custom behavior/casts, extend the package models and configure:

```php
'models' => [
    'portal_user' => App\Models\PortalUser::class,
    'user' => App\Models\User::class,
    'organization' => App\Models\Organization::class,
],
```

Each class must extend its matching `MM\Aeris\Models` base class. Table names,
relationships, authentication, user factories and implicit organization route
binding retain the configured subclasses. Do not change their table/key names
or database connection: Aeris uses one database.

## Worker status and remote updates

The worker list uses the sites-style table: select a worker name for its detail
page, connection checks, edit/removal and existing Cloudflare actions. The list
is paginated (50 workers) and performs **no worker or GitHub API calls**. Installed
version is the last authenticated `/v1/worker` observation, never the source tag
used to build a bundle. New registrations show unknown/never checked. Checks
older than five minutes show unknown/stale; a failed check shows offline/check
failed, not proof that the host itself is down. Check and last-reachable times
use relative human-readable text, with exact time/timezone in hover titles and
machine-readable `<time>` attributes. Existing site status badges distinguish
healthy, unavailable, unknown and update-uncertain states. Changing the
endpoint/token invalidates previous observations.

Use **Test connection / refresh status** on a worker detail page to check one
worker. Its identity and, when supported, update status each have a five-second
deadline. Background monitoring performs the same checks automatically, without
page-load fanout across all workers. During an accepted/running/unconfirmed update
the list shows connection uncertainty; API loss during restart does not mean
success. The list reloads once per minute while visible; detail pages provide
**Reload recorded status** without discarding in-progress forms automatically.

### Automatic monitoring and existing Compose services

The scheduler runs `aeris:workers-monitor` every minute. It dispatches only IDs
and expiring lease tokens to the **default queue**, not `worker-bundles`.
The existing portal Compose `queue` service (`queue:work --sleep=3 --tries=1
--timeout=180`) already consumes this queue with the distributed
`QUEUE_CONNECTION=database`; `scheduler` runs `schedule:work`. The separate
`bundle-builder` continues consuming only `worker-bundles`. No extra service
or Compose change is required. This compatibility was checked against
`aeris-docker/compose.yaml` and `.env.example` read-only; no services were started
or modified.

Apply the Foundations migrations and keep those queue/scheduler services
running. Each status job has a 20-second deadline and one attempt, compatible
with the Compose 180-second worker limit and `DB_QUEUE_RETRY_AFTER=1200`.
Normal checks are due after 60 seconds; accepted/running/uncertain updates after
30 seconds, subject to the scheduler's one-minute tick, queue throughput and
the bounded batch. New workers are automatically eligible without manual checks.
Checks confirm updates only when both running version and succeeded status
match; a later idle response never clears an ambiguous outcome.

### Site backup inventory

The Backups page lists retained environment backups, including those whose source
site or environment has been deleted. Super administrators see local and
organization backups; organization managers see their assigned organizations;
view-only portal users can inspect organization backup metadata but cannot delete
backups. Deletion requires password confirmation and removes the private portal
copy and any outstanding worker copy.

Creating a backup temporarily stops the environment's WordPress, development and
SSH services. Stop external writers separately; a transactional database dump
cannot guarantee consistency for non-transactional tables changed externally.
Bundles contain sensitive site configuration and database contents, and are kept
in `storage/app/private/site-backups` with private file permissions. Monitor disk
space: quotas and retention policies are not yet enforced.

Backups use the default database or Redis queue. Its `retry_after` must exceed
the 1050-second backup job timeout (1200 seconds is recommended), and a queue
worker must run continuously. Backup jobs override the worker's default timeout.
Portal and queue processes must share the private storage directory and an
atomic cache-lock backend; use a shared backend when running multiple hosts.
Failures or unconfirmed outcomes leave the environment fenced for inspection;
an outstanding temporary worker copy must be cleaned up before deleting its
inventory record. Scheduled backups and quotas are not implemented yet.

Site records refresh backup progress every ten seconds while visible and remove
the progress notice when finished, without discarding unsaved edits. In a
devcontainer, backup files live in its storage volume, not the host checkout.
Create backups using the environment action icon; creation and deletion use
confirmation modals rather than inline dropdown forms.
Backup table organization, site and environment names link to their records;
deleted sources remain readable without broken links. Environment links open
the matching section of the site record.

Every site record includes a Backups card covering all of its environments,
including removed environments. Organization owners/admins and authorized portal
managers can delete settled backups using the confirmation modal; members and
view-only users cannot. Global inventory search covers site/environment names
and organizations, with environment and status filters applied before pagination.
Site cards have the same search and filters across all backups belonging to that
site. Progress refresh preserves filter selections and pauses during confirmation.

### Restoration, cloning and whole-site moves

Apply the recovery migration, deploy an updated worker, and restart any
long-running portal queue workers before using these actions. Destinations must
advertise `restores_supported`; migration sources must also advertise
`backup_keep_stopped_supported`. The portal checks these capabilities before
taking safety snapshots or pausing sources. Recovery jobs use the same private
storage, shared atomic cache locks and database/Redis queue requirements as
backups (`retry_after=1200`, job timeout 1050 seconds).

The restore icon in a site's Backups card restores a completed backup into an
**existing environment of that source site only**. Organization owners/admins
and authorized portal managers can restore; members and view-only users cannot.
All destination files and its database are replaced. A mandatory safety backup
is saved first, and the destination address, credentials and worker placement
are preserved. The source WordPress table prefix is retained and stored URLs are
rewritten with serialization-aware WordPress tools. Source application keys are
retained for encrypted application data; worker infrastructure and automation
credentials are not copied from the source archive.

The clone icon on an environment copies all files and its database into another
environment of the **same site and worker**. Existing destinations are overwritten
after a safety backup. An unused development, staging or production slot can be
created; only one of each is allowed. Customer creation of a new slot follows the
existing site-provisioning feature flag. Cloning does not apply selective sync
policies; theme/plugin/database/table-selective sync is a separate workflow.

**Move site** is portal-only and moves every environment together to a different
worker. Organization sites can move only to a worker already assigned to their
organization. All environments must initially be running and idle, and routing
reservations must be settled; remove managed SSH routes first. Each migration
snapshot keeps its source environment stopped, including SSH, so no site writes
resume after the snapshot. All destinations are restored before switching any
routing or atomically changing the portal's environment placements.

Portal-owned vanity DNS and custom-hostname ingress are moved between managed
Cloudflare tunnels in the same account and zone. Ownership markers and original
DNS IDs are verified; unrelated routes are preserved. Interrupted cutovers can
resume using the same ownership snapshots without adopting foreign DNS or
repeating completed imports. Manually managed addresses require an explicit
portal routing confirmation after the destination is ready. A restored
environment's current custom address and its owned vanity ingress hostname are
kept separately. Destination SSH starts disabled; old portal automation
credentials are invalidated, and the sync policy must be reapplied.

Original worker data remains stopped, not deleted, after a move; its snapshots
stay in private portal storage. Retained local source copies are not re-imported
into the portal inventory. Backups involved in unfinished recoveries cannot be
deleted. The whole site is fenced while a recovery runs. Failures retain those
fences, archives and safety snapshots for operator inspection rather than
silently restarting partially restored sites. Uncertain monitoring can be resumed
by a portal operator using the original operation IDs; a worker-reported failure
requires inspecting and resolving the partial destination first.
After stopping related jobs and confirming stable worker data, a portal operator
can release a failed operation without replaying imports or deleting worker data.
Failed migrations require the original managed DNS and ingress to be restored
and verified before release; active worker restores cannot be released. This
does not roll back overwritten content: use the retained safety backup after
repairing the destination, or clean up a disposable failed destination explicitly.

Progress appears on the site record and disappears after successful completion.
Confirmation dialogs warn about overwrites and downtime. As with backups, stop
external host/database writers separately; the portal cannot fence them.
Backups whose source site has been deleted remain retained, but are not accepted
as input to an unrelated site's restore or clone action.

Default limits are ten dispatches per tick and twenty outstanding checks.
Both **total default queue depth** (including reserved/unrelated jobs) and active
per-worker leases apply backpressure. A blocked queue cannot accumulate a new
batch of expired checks every minute. Scheduling uses a shared atomic cache lock
and each worker has an atomic five-minute database lease; duplicate deliveries
cannot overlap a running check. Stale queued jobs skip network I/O; expired
reservations can be reclaimed once queue capacity is available. Due-time/ID
ordering rotates checks instead of repeatedly selecting the same first workers.

Network I/O runs outside database row locks. Results are committed only when the
lease, connection credentials and observation/update fence still match the
snapshot. A credential rotation, endpoint change, manual refresh or newly accepted
update during a request causes the old result to be discarded; it cannot overwrite
newer observations or clear update uncertainty. There are no credentials or worker
models in queue payloads and monitoring never queries GitHub.

The scheduler also runs `aeris:environments-monitor` every minute. It uses the
same enabled flag, interval, queue and bounded batch/backpressure settings.
Confirmed environments without a pending operation are checked independently;
failed checks retain the last recorded state and show a warning. A site page
checks for changes every 30 seconds while visible and reloads when safe, or asks
the user to reload if there are unsaved changes or an open form. These checks
read the worker's recorded state, not public reachability or live container
health; they do not send alerts.

Use the shared persistent application cache (distributed default: database) for
scheduler locks, with normal queue/cache migrations applied. If checks remain
stale, inspect scheduler/queue logs and backlog, then scale queue consumers or tune
limits to capacity rather than treating stale status as healthy. Optional settings:

```dotenv
AERIS_WORKER_STATUS_ENABLED=true
# Defaults to QUEUE_CONNECTION (database in distributed Compose):
AERIS_WORKER_STATUS_QUEUE_CONNECTION=database
# Leave unset to use that connection's default queue, consumed by existing queue:
# AERIS_WORKER_STATUS_QUEUE=default
AERIS_WORKER_STATUS_INTERVAL=60
AERIS_WORKER_STATUS_BATCH_SIZE=10
AERIS_WORKER_STATUS_MAX_PENDING=20
```

Intervals are clamped to 30–300 seconds, batches to 1–100 and pending capacity to
1–200. Custom queue names require a consumer for that queue. Inline/sync queues
are rejected, and the durable database/Redis connection's `retry_after` must be
greater than 20 seconds. To diagnose a dispatch without waiting for the scheduler:

```sh
php artisan aeris:workers-monitor
```

Remote updates require a superadministrator management session, configured MFA,
password confirmation, CSRF, a fresh reachable identity and update-status check,
and typing the worker name as explicit confirmation. Requests are throttled and
serialized per worker. The portal sends only the selected version to the worker;
it never invokes remote shell commands or changes running services itself.
All worker API requests retain the saved worker's token and per-worker mTLS.

Tag discovery uses only
`https://api.github.com/repos/mirror-and-mountain/aeris-worker/tags`, with up to
three pages/300 tags and a three-second deadline per page. It runs only on detail
pages for workers that report version/update support or when requesting an
update. Results are shared in the application cache for ten minutes; failures
are cached for one minute, and rate/access limits for ten minutes (bounded
`Retry-After`/rate-reset headers can adjust this to 1–60 minutes). Discovery
errors and truncated snapshots are visible; “no newer tag in this snapshot”
does not assert that every GitHub release was examined. Configure persistent
application cache for effective caching across web requests.

Only valid `vMAJOR.MINOR.PATCH` SemVer tags are considered, including valid
prerelease/build metadata. Comparison follows SemVer precedence (numeric
prerelease identifiers, stable precedence and ignored build metadata), not
lexical tag order. Stable installations are never offered a prerelease; already
prerelease workers may advance to newer prereleases or stable releases.
Unpublished targets, downgrades and metadata-only changes are rejected.

Worker update contract:

```text
GET  /v1/worker          → service, api_version, version, updates_supported
POST /v1/worker/updates  {version} → 202 {state:"accepted",version}
GET  /v1/worker/updates  → {state,version,error}
```

`api_version` is `"1"` and `updates_supported` is a boolean. Older workers
without version/update support remain checkable but cannot be remotely updated.
Valid update states are idle, accepted, running, succeeded and failed.
Acceptance is **not success**: success requires an authenticated running version
equal to the requested target and matching succeeded update status. A mismatched
target/version, invalid status, request timeout or API loss stays uncertain and
blocks blind retries. Idle after a pending update also remains unconfirmed;
inspect worker logs and reconcile worker-side status rather than assume success.
An explicit HTTP rejection (400/401/403/404/409/422/429, without an
accepted/running/succeeded claim) is recorded separately as rejected, not
uncertain. It may be retried after a fresh reachable idle/finished-state check,
subject to throttling. Contradictory responses, timeouts, server errors and
malformed acceptance stay fenced even if a later status is idle.
Worker-reported error text is never shown or persisted verbatim; local worker logs
hold diagnostics. The portal does not implement a TLS bypass, rollback or updater
fallback. Worker-side build/restart support and prerequisites remain necessary.
When updates are unavailable, `GET /v1/worker` may provide the safe
`updates_unavailable_reason` (for example Git/Go missing from the worker service
PATH). Monitoring validates this as single-line text up to 300 characters and
the detail page displays it escaped; malformed/oversized reasons use a safe
fallback. The explanation is cleared once update support becomes available.

## Private worker bundles

Super administrators can use **Worker connections → Build worker bundle**, after
management authentication, configured MFA and password confirmation. Supply a
unique worker name, a portal-reachable HTTPS API origin (for example
`https://worker.example.com:8443`), a published version tag (`v1.2.3` or
`v1.2.3-rc.1`), and `linux`/`darwin` with `amd64`/`arm64`.
The source is fixed to `https://github.com/mirror-and-mountain/aeris-worker.git`;
there is no arbitrary repository, branch, local-source or prebuilt-binary fallback.
The selected tag must already exist and include `cmd/aeris`,
`deploy/bundle/install.sh` and non-empty `deploy/wordpress` templates.

The portal cross-compiles `./cmd/aeris` with `CGO_ENABLED=0` and injects the version
using `-X github.com/mirror-and-mountain/aeris-worker/internal/cli.version=vTAG`.
The private `.tar.gz` has these root entries:

```text
aeris                         executable for the selected platform
install.sh                    executable from the same source tag
deploy/wordpress/             templates from that source tag
bundle.json                   {"listen":"0.0.0.0:PORT","version":"vTAG"}
credentials/worker.crt        server certificate with hostname/IP SAN
credentials/worker.key        private server key
credentials/ca.crt            this worker's CA certificate
credentials/token             random 256-bit worker bearer token
```

The URL determines the listen port (443 when omitted); ports below 1024 may require
elevated privileges. The prescribed `0.0.0.0` listener is IPv4: an IPv6 URL needs
host routing/forwarding to that listener. TLS must still present the matching
hostname/IP certificate; do not terminate or bypass worker mTLS.

Each bundle gets an independent RSA-3072 CA and server/portal-client identities.
The CA certificate, portal client certificate and client key are encrypted on
the worker record using the application key; the token is separately encrypted.
The CA signing key is discarded. Neither the CA signing key nor portal client
private key is included in the download. All saved-worker API operations use
that worker's mTLS identity. Separately registered workers use ordinary system
TLS trust with no custom client certificate; global
`AERIS_WORKER_CA_CERT`, `AERIS_WORKER_CLIENT_CERT` and `AERIS_WORKER_CLIENT_KEY`
settings are not used.

CA validity is 3650 days; server and portal client certificates expire after
825 days, displayed on the worker details page. After expiry the portal cannot
authenticate to the worker. Renewal or replacement of a bundled identity on an
existing connection, and migration of its environments to a new connection,
are not currently supported. Back up sites and plan maintenance before expiry;
do not remove the existing connection or install a new bundle over the worker
until a renewal or migration process is available. Do not disable TLS verification.

Downloads are sensitive and sent with `no-store`/`no-cache`; their authenticated
POST endpoint is atomically claimable only once and must not pass through a caching proxy. Keep the
archive private and securely remove it after installation. A record is created
only after a successful build, but registration is **not** a connection check.
Install on the worker, then return to Worker connections and select **Test
connection**. The worker never needs to call the portal; the portal must reach
the worker API through the host firewall/network. An interrupted download
retains the unverified connection rather than claiming success or silently
rotating its credentials: remove the unused connection and rebuild. Do not
reuse that connection if the partial archive may have been exposed.

### Portal runtime build dependencies

The PHP application user needs writable private storage, PHP's OpenSSL extension,
`proc_open`/Symfony Process support, `git`, `tar` with gzip support, and Go on PATH.
Go 1.24 is sufficient to bootstrap: `GOTOOLCHAIN=auto` downloads a newer toolchain
if required by the selected worker tag's `go.mod`. Outbound HTTPS must reach GitHub,
`proxy.golang.org`, `sum.golang.org`, Go toolchain download endpoints and any direct
module origins. Do not disable module checksums or TLS verification. Builds use
isolated Go/Git configuration and private per-build module/build caches rather
than the portal user's shared credentials. Provision sufficient disk/RAM for Go
compilation and run builds on the dedicated CLI queue described below.

### Asynchronous builds and deployment prerequisites

Source compilation does **not** run in a web/FPM request. The POST queues only a
build UUID; an owner-restricted status page polls every five seconds. The CLI
queue job registers a worker only after the complete build and encrypted
archive publication succeed. Results expire 15 minutes after publication.
Downloads require the same requesting super administrator, current MFA and
password confirmation; claiming consumes the result before reading it, so
interrupted/corrupted downloads cannot be replayed.

Set `AERIS_WORKER_BUNDLE_QUEUE_CONNECTION` to a configured durable connection
(default `database`; Redis is also suitable). Sync, deferred, background and null
drivers are refused. The deployment must provision the queue's tables/backend,
then supervise a separate CLI worker, for example:

```sh
php artisan queue:work database --queue=worker-bundles --timeout=900 --tries=1
php artisan schedule:run
```

Configure the queue connection's `retry_after` (or backend visibility timeout)
to **more than 900 seconds**, for example 1200, and install CLI PHP `pcntl` so
Laravel can enforce job timeouts. The source build has one shared 600-second
subprocess budget, not four separate 600-second allowances. Jobs are not retried
automatically. Keep the scheduler running every minute; it invokes
`aeris:worker-bundles-clean` to expire queued/stuck builds, ready/consumed archives
and orphaned results/workspaces left by killed processes. Queued requests expire
after one hour, running builds after 20 minutes, and orphaned files after two
hours. Expiry never deletes or modifies the pre-registered worker: its unused
connection must be removed explicitly before rebuilding.

Archives at rest are application-key encrypted and private (0700 directory,
0600 files) under `storage/app/private/worker-bundle-downloads`. Only encrypted
results survive the job; the raw archive, keys and source caches are deleted.
Compressed bundles are limited to 24 MiB to bound download memory; configure
at least 256 MiB PHP memory for web downloads and sufficient CLI build memory.
Safe failure messages identify the build stage, exit code and classified
tag/network/trust/checksum/storage/compiler issue. Raw subprocess output, command
arguments, private paths, certificates and tokens are never reported. Operators
can reproduce compiler failures in an isolated CLI checkout of the selected tag.

This package contains no distributed FPM/proxy configuration, and the available
local PHP is CLI with `max_execution_time=0`; this does not establish FPM limits.
Typical PHP web execution limits (30 seconds), Nginx upstream read limits
(60 seconds), and Cloudflare proxy read limits (120 seconds) cannot safely cover
a 600-second synchronous compilation. `set_time_limit()` cannot change FPM's
`request_terminate_timeout` or upstream limits. The queue design removes that
dependency, but production readiness still requires the durable queue worker,
visibility timeout and scheduler above; no running services are configured or
started by this package change.

Workspaces are random 0700 directories under
`storage/app/private/worker-bundles`; credentials and archives are 0600.
Files are removed after job failure/success and normal PHP shutdown; the scheduled
cleanup removes stale directories after the maximum job lifetime.
Do not expose or symlink this private directory into public storage.

## Development

```sh
composer install
npm ci
npm run build
vendor/bin/phpunit
vendor/bin/pint --test
```

Tests boot a clean Laravel application through Orchestra Testbench and use one
ephemeral SQLite database. Production starter smoke tests should also exercise
MariaDB and both Compose flag variants before release.
