Pools, profiles and locations are available when **WordPress Hosting** is offered to customers in **Settings → Services**.

## What each part is

- **Worker:** a server running the Aeris worker. Site environments run on workers.
- **Location:** a place where you run servers, such as London. It is a label in Aeris; the data centre and network are set in the connector's GitHub environment.
- **Connector:** the GitHub Actions workflow and GitHub environment that create servers in one location. Set it up in **Settings → Integrations → GitHub**.
- **Machine size:** a type of server from your provider. Its *usage* makes it a shared or dedicated server, and it sets how many site environments fit on it.
- **Hosting size:** the CPU, memory and storage one site environment receives.
- **Provisioning profile:** how to prepare a server of one machine size with one connector, so it belongs to that connector's location.
- **Pool:** the workers for one machine size in one location, with targets for spare capacity.
- **Plan:** what customers buy, under **Services → Plans**. It chooses a machine size, the locations customers can pick, and a hosting size for each environment.

## How they fit together

- When a customer buys a plan, they choose one of its locations. Aeris places the site in the pool for the plan's machine size in that location.
- Every worker in a pool has the pool's machine size and enforces its limits.
- The plan's environments must fit together on one server of its machine size.
- Automatic provisioning for a pool uses a profile with the same machine size whose connector is in the same location.

## Set up in this order

1. **Locations:** add each place you run servers.
2. **Connectors:** in **Settings → Integrations → GitHub**, add a connector for each location, usually the same repository with a different GitHub environment.
3. **Hosting sizes:** define what each environment receives.
4. **Machine sizes:** add each server type, with its usage, environment limits and provider package ID.
5. **Profiles:** add a profile for each machine size and connector, and pin worker and runtime releases.
6. **Pools:** add a pool for each machine size and location you offer. Add registered workers, or turn on automatic provisioning.
7. **Plans:** in **Services → Plans**, choose the machine size, locations and hosting sizes.

Workers you register yourself and leave out of every pool can host your own sites without a plan.

Before a billable provisioning run, configure the connector's provider credentials, allow provisioning only after its network, package, SSH key and firewall settings have been verified, and use preview and preflight from the pool's **Provisioning runs**.

Backups are independent of these steps. Set them up at any time.
