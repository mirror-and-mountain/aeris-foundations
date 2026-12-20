## What each part is

- **Worker:** a server running the Aeris worker. Site environments run on workers.
- **Machine size:** a type of server from your provider. It sets the hardware, who can share the server (its *usage*) and how many site environments fit on it.
- **Hosting size:** the CPU, memory and storage one site environment receives.
- **Provisioning profile:** how to prepare a new server of one machine size: system disk, API port, the share of the machine sites can use, and the connector that runs.
- **Pool:** a group of workers with the same machine size and hosting setup, with targets for spare capacity.
- **Plan:** what customers buy, under **Services → Plans**. It chooses a machine size and pool, and a hosting size for each environment.
- **Connector:** the GitHub Actions workflow that talks to your provider. Set it up in **Settings → Integrations → GitHub**.

## How they fit together

- A **plan** places new orders on a worker in its **pool**.
- Every worker in a pool has the pool's **machine size**, and enforces that size's limits.
- Each environment in the plan uses a **hosting size**. Together they must fit within one worker of that machine size.
- A **provisioning profile** belongs to one machine size. Provisioning runs for a pool use a profile for the pool's machine size.

## Set up in this order

1. **General:** turn on infrastructure policies.
2. **Hosting sizes:** define what each environment receives.
3. **Machine sizes:** add each server type, with its usage, environment limits and provider package ID.
4. **Workers:** register each server, then configure it with its machine size's limits.
5. **Pools:** create a pool for a machine size and add idle workers to it.
6. **Plans:** in **Services → Plans**, choose the machine size, pool and hosting sizes.

To prepare new servers with provisioning runs, also:

7. Set up the GitHub App and a connector in **Settings → Integrations → GitHub**.
8. **Profiles:** create a profile for the pool's machine size and pin worker and runtime releases.
9. Configure the connector's provider credentials and allow provisioning only after its network, package, SSH key and firewall settings have been verified.
10. Open the pool and choose **Provisioning runs**. Use preview and preflight before starting a billable provisioning run.

Backups are independent of these steps. Set them up at any time.
