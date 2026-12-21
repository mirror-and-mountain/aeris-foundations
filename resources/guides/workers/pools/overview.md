Infrastructure policies are optional. Leave them disabled to keep the existing manual-worker setup. Enabling policies lets you organize manually registered workers into pools and select a pool for each WordPress Hosting plan.

## Shared and dedicated hosting

- **Shared hosting:** multiple sites and organizations can use the same worker, subject to confirmed resource capacity.
- **Dedicated to a site:** a worker can host only one logical site, including its environments.
- **Dedicated to an organization:** a worker can host multiple sites belonging to that organization, but no sites from other organizations.

Choose the isolation mode when creating a pool. It cannot be changed later. Existing sites, checkout holds and unfinished recovery or sync placements retain their worker ownership. Workers can join or leave a pool only when they have no retained work.

## Capacity targets

Set a minimum number of unused, ready workers and a maximum pool inventory. Shared pools can also define minimum aggregate spare CPU, memory and disk capacity. Dedicated pools use the spare-worker target; leave their shared-capacity targets at zero.

Policy reports use recent saved worker, pinned-runtime and Cloudflare observations. Pin a runtime and check each worker and its Cloudflare connection after adding it to a pool. Reports are estimates, not capacity guarantees: aggregate space can be fragmented across workers. Checkout always checks a single worker's live capacity and pinned runtime and reserves all plan environments before payment.

New resource holds may not appear in shared headroom until the next worker check. Dedicated spare-worker counts exclude retained checkout claims immediately.

## Hosting plans

Select a pool on a hosting plan to bind new orders to its placement and isolation rules. Existing orders keep their recorded pool. Plans without a pool use unpooled workers; they never borrow dedicated or shared pool inventory.

Disabling a pool or infrastructure policies prevents new pool orders. It does not reassign existing sites or remove their isolation rules.

An unused pool can be deleted from its edit page after typing its name and confirming that its external resources have been inspected. This permanently deletes the pool's local run history and events, not servers. Workers, plans, recorded site orders and unfinished runs prevent deletion.

## Provisioning

Open a pool and choose **Provisioning runs** to preview, preflight or provision a worker using the profile for the pool's machine size. A provisioned worker is automatically added to that pool. See the Provisioning runs guide for required connector secrets, safety settings and reconciliation steps.
