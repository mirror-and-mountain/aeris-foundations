A provisioning run starts the connector workflow for this pool. Choose a preview, a read-only preflight, or provisioning a new worker. Provisioning creates a billable server, installs a worker, and adds it to the pool.

## Before you start

1. The pool has a machine size, and a provisioning profile exists for that size.
2. The GitHub App is set up and checked in **Settings → Integrations → GitHub**.
3. The profile's connector (or the default connector) shows **Access confirmed**.
4. The connector's GitHub environment has its provider Variables and Secrets. For provisioning, it must also have `AERIS_ALLOW_PROVISIONING=true`, a `KATAPULT_API_TOKEN` secret with the `virtual_machines` scope, and the pinned `AERIS_GVISOR_RELEASE`.
5. The selected profile has worker and runtime releases pinned. The bundle builder queue must be durable, with its retry-after value greater than 900 seconds.
6. Cloudflare domain management is enabled, and the scheduler, worker monitoring queue and bundle builder queue are running. After the worker passes health, capacity and runtime checks, Aeris uses the bundle queue to create and verify its Cloudflare tunnel automatically.

## Start a run

1. Choose the provisioning profile.
2. Enter a private address you have reserved for the server, with its prefix (for example `10.42.0.20/24`). Exclude gateways, DNS and other infrastructure addresses.
3. Choose **Preview the deployment** to render files without provider requests, **Preview and check existing provider resources** for a read-only preflight, or **Provision a worker** to create and install a server.
4. Choose **Start run**. Provisioning can incur provider charges. Check your reserved address, machine size and provider configuration before starting.

## Follow a run

1. Open the linked GitHub run to see its progress.
2. Choose **Refresh status** to update the run in Aeris.
3. For provisioning, the progress and installer status are shown here. A registered worker becomes ready only after its health, capacity, pinned runtime and Cloudflare routing have been verified.
4. If a run's dispatch is unconfirmed or its outcome is uncertain, inspect the provider by the request ID before retrying. Never start another run with the same reserved address until the first outcome is reconciled.
5. If automatic Cloudflare setup fails, inspect the worker's Cloudflare readiness message and any retained tunnel reservation in the Cloudflare integration. Automatic setup does not retry failed attempts or replace existing reservations; use the manual setup or recovery actions after inspection.

If GitHub reports success but the subsequent worker installation failed, inspect the worker and provider first. On that run, choose **Mark provisioning failed**, record a reason without credentials and type the run ID. Aeris records the operator's outcome separately from GitHub's result. It does not stop jobs, revoke credentials, delete servers or release reservations; reconcile those separately before retrying.

## Katapult API tokens

A read-only preflight needs an organization-scoped API token with:

- [`virtual_networks:read`](https://docs.katapult.io/docs/api/core/get-organization-virtual-networks)
- [`security_groups:read`](https://docs.katapult.io/docs/api/core/get-organization-security-groups)
- [`virtual_machine_packages:read`](https://docs.katapult.io/docs/api/core/get-virtual-machine-packages)
- [`disk_templates:read`](https://docs.katapult.io/docs/api/core/get-disk-template-versions)

Provisioning also requires the [`virtual_machines`](https://docs.katapult.io/docs/api/core/post-organization-virtual-machines-build-from-spec) scope. Keep this token in the connector GitHub Environment as `KATAPULT_API_TOKEN`; do not store it in Aeris.

An organization SSH key is not an API token and has no scopes. Its key ID identifies a public key only.
