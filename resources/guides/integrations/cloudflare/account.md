Enter your account credentials, test access to both services, then connect.

Paste the API token itself, not its ID. Credentials are encrypted and never displayed. Disconnect before changing the account or token.

Enable R2 on the account first. Scope the API token to your account and selected zone, with these permissions:

- Account → Cloudflare Tunnel → Edit (or Cloudflare One Connector: cloudflared → Edit).
- Account → Workers R2 Storage → Edit.
- For alert or customer emails: Account → Email Sending → Edit.
- Zone → Zone → Read and Zone → DNS → Edit.
- For customer-owned domains: Zone → SSL and Certificates → Edit.

The connection test checks tunnel and R2 account access without changing Cloudflare. Zone access is checked when saving a Zone ID; tunnel and DNS write permissions are checked when those operations run.
