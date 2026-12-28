Aeris uses a self-hosted [Umami](https://umami.is) instance for privacy-friendly website analytics. Aeris creates the Umami teams, websites and users; nobody signs in to Umami directly.

## Run Umami

The Aeris Docker stack includes Umami, its PostgreSQL database and an access proxy. Answer yes to **Enable site analytics?** in `setup.sh`. It generates the database password, application secret and administrator password and saves the connection settings the portal reads. Those settings are used until you save a connection here.

If you run Umami yourself, put it behind a proxy that blocks direct sign-in and account management, as the Aeris proxy does. Without it, customers could change their own access.

## Publish the dashboard

Visitors' browsers load the tracker, and customers open the dashboard, from the public address. Give Umami its own HTTPS hostname, such as `analytics.example.com`. If you use a Cloudflare Tunnel, add a public hostname for it that points at the analytics proxy (`http://localhost:8090` by default).

Use a separate hostname rather than a path on the portal's hostname. This keeps Umami's browser storage apart from the portal's.

## Connect Aeris

1. Enter the **internal URL** the portal uses to reach Umami, for example `http://analytics:3000`.
2. Enter the **public URL**: the HTTPS origin of the analytics proxy, with no path.
3. Enter the administrator username and password. When Umami still has its default `admin`/`umami` login, Aeris changes the password to the one you enter.
4. Save, then choose **Check connection**.

## Offer analytics

Turn on **Include website analytics** for each hosting plan that should include it. Sites created by operators are always tracked. Aeris tracks production environments that have a public HTTPS address. Within about five minutes it adds the tracker by briefly restarting the site's app container, waiting until no other operation is running on the environment.
