Give sites public vanity addresses and route traffic securely to their workers. Add and test each hosting zone, then mark it active and select a default.

When enabled, new local and organization sites receive vanity domains directly under the selected zone. For a site named theme in example.com, development uses theme-dev.example.com, staging uses theme-stage.example.com, and production uses theme.example.com.

Vanity hostnames are a single label beneath the selected zone, so Cloudflare Universal SSL can cover them without Advanced Certificate Manager. Universal SSL must be enabled and its certificate active. Existing site addresses are retained until explicitly changed.

1. In Cloudflare, select the account and website (zone) you want to use. Copy the Account ID and Zone ID from the API section of the website's Overview page.
2. Create an account API token under Manage account → Account API tokens, or a custom user token under My Profile → API Tokens. Restrict it to the selected account and zone with Cloudflare Tunnel Edit, DNS Edit, and Zone Read. Cloudflare One Connector: cloudflared Edit or Cloudflare One Connectors Edit are alternatives to Cloudflare Tunnel Edit. Connectivity Directory is a different permission.
3. For customer-owned domains, add Zone → SSL and Certificates → Edit. Enable Cloudflare for SaaS on the zone and configure its proxied fallback origin in Cloudflare. Prepare a site with a vanity route first, then configure the custom hostname separately. Customer domains need not be within the selected zone.
4. Aeris selects a custom origin for each site; matching Cloudflare Worker routes such as `*/*` can intercept requests before that origin is used. Customers must publish the supplied validation records and update their own DNS.
5. Connect your account, then add each Zone ID in **Domains and tunnels**. Zones must belong to the connected account. Leave the zone token blank to use the main token, or supply a token with Zone Read and DNS Edit for that zone. **Test** creates and removes a temporary TXT record and displays the zone's domain when successful.
6. Tick **Active** for the zones you want to offer and choose a **Default zone for hosting**. Operators can select a zone when creating a site; customer checkout uses the default. Later environments inherit their site's zone. Changing the default or unticking **Active** for a zone does not change existing sites. A zone can be removed with **×** once no sites, routes, tunnels or pending site requests use it.
7. Install cloudflared on each worker once. Sites in different zones use the same managed tunnel on a given worker. Aeris creates and starts it as needed; manual tunnel creation is not required.
8. Test compatibility and set up Cloudflare routing on each worker connection.
