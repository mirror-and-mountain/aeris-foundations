Automatic vanity sites use a separate managed tunnel on each worker. Install cloudflared on the worker first; Aeris creates and starts the tunnel when needed. Existing manually configured tunnels are not imported or replaced.

If a managed tunnel is deleted in Cloudflare, its worker shows “tunnel missing”. Use Replace tunnel to create a new one, restart the worker’s connector and repoint the worker’s managed hostnames. If anything is interrupted, run it again; finished steps are skipped.

If a tunnel operation is interrupted or a route fails, use Check and fix on the tunnel. It confirms what happened in Cloudflare and on the worker before changing anything, and never repeats a request that may already have succeeded.
