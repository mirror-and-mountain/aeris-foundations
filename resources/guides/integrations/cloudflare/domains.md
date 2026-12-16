Give sites public vanity addresses and route traffic securely to their workers. Test and save the zone configuration to enable the service.

When enabled, new local and organization sites receive vanity domains directly under the selected zone. For a site named theme in example.com, development uses theme-dev.example.com, staging uses theme-stage.example.com, and production uses theme.example.com.

Vanity hostnames are a single label beneath the selected zone, so Cloudflare Universal SSL can cover them without Advanced Certificate Manager. Universal SSL must be enabled and its certificate active. Existing site addresses are retained until explicitly changed.

1. In Cloudflare, select the account and website (zone) you want to use. Copy the Account ID and Zone ID from the API section of the website's Overview page.
2. Create an account API token under Manage account → Account API tokens, or a custom user token under My Profile → API Tokens. Restrict it to the selected account and zone with Cloudflare Tunnel Edit, DNS Edit, and Zone Read. Cloudflare One Connector: cloudflared Edit or Cloudflare One Connectors Edit are alternatives to Cloudflare Tunnel Edit. Connectivity Directory is a different permission.
3. For customer-owned domains, add Zone → SSL and Certificates → Edit. Enable Cloudflare for SaaS on the zone and configure its proxied fallback origin in Cloudflare. Prepare a site with a vanity route first, then configure the custom hostname separately. Customer domains need not be within the selected zone.
4. Aeris selects a custom origin for each site; matching Cloudflare Worker routes such as `*/*` can intercept requests before that origin is used. Customers must publish the supplied validation records and update their own DNS.
5. Connect your account, enter the Zone ID, then test and save configuration. The zone must belong to the connected account and be reachable with its token. Its verified name determines all new vanity hostnames.
6. Install cloudflared on each worker once. Aeris creates and starts managed tunnels as needed for vanity sites; manual tunnel creation is not required.
7. After saving the zone, test compatibility and set up Cloudflare routing on each worker connection.
