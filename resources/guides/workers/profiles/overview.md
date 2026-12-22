A provisioning profile holds the non-secret settings used to prepare a server of one machine size with one connector. The connector sets the profile's location. Pools use a profile with their machine size in their location.

## Create a profile

1. Add a machine size with a provider package ID under **Machine sizes**.
2. Choose **Add profile** and enter a name.
3. Select the machine size. Aeris fills in the system disk and site allowances, leaving the recommended host headroom.
4. Choose the location and connector.
5. Check the system disk size and enter the worker API port.
6. Check the CPU, memory and disk allowance for sites.
7. Save.

Suggestions apply only while adding a profile. Changing an existing profile's machine size keeps its saved disk and allowance values, so review them yourself.

## Site allowances

Leave room for the host:

- CPU and memory must leave at least 10% of the machine, and at least 250 millicores and 256 MiB.
- Site disk must fit on the system disk with space to spare. The suggestion leaves 25% of the system disk, at least 20 GB, for Ubuntu, container images, logs and backup work.

These are checks, not guarantees. Verify real workloads and provider capacity.

## Connectors

Runs for the profile start the selected connector's workflow. Use a customised connector, which can be a private repository, to change how servers are created. Manage connectors in **Settings → Integrations → GitHub**.

## Provisioning releases

Optional, for future automatic provisioning. Enter all three values or leave all blank:

- **Worker version tag**, for example `v1.2.3`.
- **Runtime version tag**, for example `v1.2.3`.
- **Runtime release digest reference**, for example `ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:…`.

Only the format is checked. Preview and preflight runs still use the versions set in the connector's GitHub environment.
