Worker and managed routing information for each environment.

<!-- if:local_addresses -->
Local addresses work only on the computer running the site; public routing is not configured for them.

<!-- endif -->

<!-- if:can_manage_sites -->
To retire Cloudflare on a worker, first move or delete the sites and environments using its public addresses. Deletion removes their managed hostnames, DNS and tunnel routes automatically. The shared worker tunnel remains until explicitly removed after all dependencies are gone. Customer-managed DNS and organization domain verification are not deleted.

<!-- endif -->
