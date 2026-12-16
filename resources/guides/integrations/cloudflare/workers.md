Install `cloudflared` on the worker host, then test compatibility and set up its managed tunnel on the worker connection page. Creating a tunnel does not install cloudflared.

Checks are saved against each worker; results older than five minutes need retesting. Compatibility does not verify public DNS, certificates or account permissions. Configure Domains & Tunnels before setting up tunnels.

Connect Cloudflare and configure Domains & Tunnels, then test each worker. Create Cloudflare tunnel appears on the worker page only after a recent check confirms no connector or tunnel is assigned and no reservation exists. Manage existing or unresolved tunnels through the Cloudflare integration. New sites require Cloudflare routing; an organization can connect a verified custom domain.

Setting up a worker never rewrites existing addresses. Cloudflare readiness requires a recent compatible-worker check and a running connector for the correct managed tunnel, account and zone; compatibility alone is not readiness.

To retire Cloudflare on a worker, first move or delete the sites and environments using its public addresses. Deletion removes their managed hostnames, DNS and tunnel routes automatically. The shared worker tunnel remains until explicitly removed after all dependencies are gone. Customer-managed DNS and organization domain verification are not deleted.
