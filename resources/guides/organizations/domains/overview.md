Connect a domain you own to a site. You'll need access to the place where you manage your domain's DNS records.

First we'll check that you own the domain. Verification does not configure DNS routing, certificates, or hosting.

In the site environment’s Change site address section, select the verified domain and choose Set up domain. Add the records shown in the dialog and check DNS and certificate there. Once the checks pass, close the dialog and confirm the WordPress address change.

Some DNS providers append the domain name automatically; avoid entering it twice.

Add the CNAME shown on the domain card. If your DNS is managed by Cloudflare, select DNS only unless Cloudflare-to-Cloudflare proxying has been configured. Root domains require CNAME flattening or an ALIAS record.

Check the domain and certificate and add any additional records Cloudflare requests. Wait for both to become active, then verify that the public address reaches your site. Cloudflare status alone does not verify public routing.

Once the public address works, open the site to confirm a WordPress address change. Connecting DNS does not change the WordPress address.

To remove a domain in use, first switch its environment back to the default address and complete the change. Remove the unused domain here; its managed Cloudflare hostname and ingress are cleaned up automatically. DNS records at your provider remain unchanged. If cleanup cannot be confirmed, the domain stays reserved.

<!-- if:automatic_domains -->
For example, `www.example.com`. Enter just the domain name, without https:// or a path.

<!-- endif -->

<!-- if:manual_domains -->
Adding custom domains requires a connected Cloudflare account with Domains & Tunnels enabled.

<!-- endif -->
