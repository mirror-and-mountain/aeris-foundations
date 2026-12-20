A provisioning profile holds the non-secret settings used to prepare a server of one machine size. Pools use the profile that matches their machine size.

## Create a profile

1. Add a machine size with a provider package ID under **Machine sizes**.
2. Choose **Add profile** and enter a name.
3. Select the machine size.
4. Choose a connector, or leave the default connector from the GitHub integration.
5. Enter the system disk size and worker API port.
6. Enter the CPU, memory and disk allowance for sites.
7. Save.

## Site allowances

Leave room for the host:

- CPU and memory must leave at least 10% of the machine, and at least 250 millicores and 256 MiB.
- Site disk must fit on the system disk with space to spare.

These are checks, not guarantees. Verify real workloads and provider capacity.

## Connectors

Runs for the profile start the selected connector's workflow. Use a customised connector, which can be a private repository, to change how servers are created. Manage connectors in **Settings → Integrations → GitHub**.

## Provisioning releases

Optional, for future automatic provisioning. Enter all three values or leave all blank:

- **Worker version tag**, for example `v1.2.3`.
- **Runtime version tag**, for example `v1.2.3`.
- **Runtime release digest reference**, for example `ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:…`.

Only the format is checked. Preview and preflight runs still use the versions set in the connector's GitHub environment.
