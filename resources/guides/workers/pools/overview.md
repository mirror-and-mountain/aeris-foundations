A pool holds the workers for one machine size in one location. Plans with that machine size place new sites in the pool for the location the customer chooses. Each machine size and location can have one pool.

The Pools page groups location cards by machine size. Open an existing pool from its card, or choose **Add pool** to create one for that size and location.

## Shared and dedicated hosting

- **Shared:** multiple sites and organizations can use the same worker, subject to confirmed resource capacity.
- **Dedicated:** a worker can host only one logical site, including its environments.

The machine size's usage sets whether the pool is shared or dedicated. The machine size and location cannot be changed after the pool is created. Existing sites, checkout holds and unfinished recovery or sync placements retain their worker ownership. Workers can join or leave a pool only when they have no retained work.

## Capacity targets

Set a minimum number of unused, ready workers and a maximum pool inventory. Shared pools can also define minimum aggregate spare CPU, memory and disk capacity. Dedicated pools use the spare-worker target; leave their shared-capacity targets at zero.

Policy reports use recent saved worker, pinned-runtime and Cloudflare observations. Pin a runtime and check each worker and its Cloudflare connection after adding it to a pool. Reports are estimates, not capacity guarantees: aggregate space can be fragmented across workers. Checkout always checks a single worker's live capacity and pinned runtime and reserves every environment the plan includes before payment. Included environments a customer has not created yet stay reserved and count against pool headroom.

New resource holds may not appear in shared headroom until the next worker check. Dedicated spare-worker counts exclude retained checkout claims immediately.

## Hosting plans

A plan offers its machine size in one or more locations. Production is required and provisioned at purchase. Included development and staging environments are not created automatically; customers can create or clone them later, using capacity held for them at purchase. Existing orders keep their recorded pool until their plan or location is changed.

Disabling a pool makes its location unavailable for new orders of plans with that machine size. It does not reassign existing sites or remove their isolation rules.

An unused pool can be deleted from its edit page after typing its name and confirming that its external resources have been inspected. This permanently deletes the pool's local run history and events, not servers. Workers, recorded site orders and unfinished runs prevent deletion.

## Provisioning

Open a pool and choose **Provisioning runs** to preview, preflight or provision a worker using a profile for the pool's machine size whose connector is in the pool's location. A provisioned worker is automatically added to that pool. See the Provisioning runs guide for required connector secrets, safety settings and reconciliation steps.

To opt into automatic provisioning, edit the pool, choose a profile with pinned worker and runtime releases, and list unused private IPv4 addresses with subnet prefixes reserved for Aeris on the provider network. Enter individual hosts such as `10.20.30.41/24` or inclusive ranges such as `10.20.30.40-10.20.30.59/24`, one per line. Ranges must remain within one subnet and are expanded into individual addresses when saved. The combined inventory may contain up to 1,000 distinct hosts; overlapping ranges, network and broadcast addresses are rejected.

Aeris checks the pool after a confirmed purchase, an accepted operator or invoice order, or a direct site reservation. An abandoned Stripe checkout does not trigger a check, and the site's installation does not need to succeed first. Automatic checks read each worker's live capacity, and Aeris also rechecks automatic pools every five minutes.

Each check can start one server when the pool is below its targets and within its maximum inventory. A recent incoming worker suppresses another automatic run while it is being prepared. Addresses used by earlier provisioning runs are not automatically reused, even if the run failed. Check **Provisioning runs** for dispatch outcomes and the worker-bundle queue for failures that prevented dispatch. This replenishes capacity for future orders; it does not queue purchases that could not obtain a worker, periodically scale the pool, or remove servers.
