A provisioning run starts the connector workflow for this pool. Runs currently preview a deployment or check existing provider resources. They do not create servers or register workers.

## Before you start

1. The pool has a machine size, and a provisioning profile exists for that size.
2. The GitHub App is set up and checked in **Settings → Integrations → GitHub**.
3. The profile's connector (or the default connector) shows **Access confirmed**.
4. The connector's GitHub environment has its provider Variables and Secrets.

## Start a run

1. Choose the provisioning profile.
2. Enter a private address you have reserved for the server, with its prefix (for example `10.42.0.20/24`). Exclude gateways, DNS and other infrastructure addresses.
3. Tick **Also check existing Katapult resources** for a read-only preflight, or leave it unticked for a preview only.
4. Choose **Start run**.

## Follow a run

1. Open the linked GitHub run to see its progress.
2. Choose **Refresh status** to update the run in Aeris.
3. If a run's dispatch is unconfirmed, search for its request ID in the connector repository's Actions history before starting another.

## Katapult API tokens

A read-only preflight needs an organization-scoped API token with:

- [`virtual_networks:read`](https://docs.katapult.io/docs/api/core/get-organization-virtual-networks)
- [`security_groups:read`](https://docs.katapult.io/docs/api/core/get-organization-security-groups)
- [`virtual_machine_packages:read`](https://docs.katapult.io/docs/api/core/get-virtual-machine-packages)
- [`disk_templates:read`](https://docs.katapult.io/docs/api/core/get-disk-template-versions)

A separate token for the billable VM creation test also needs [`virtual_machines`](https://docs.katapult.io/docs/api/core/post-organization-virtual-machines-build-from-spec).

An organization SSH key is not an API token and has no scopes. Its key ID identifies a public key only.
