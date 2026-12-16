Verified buckets are offered as backup locations for sites and as the default location in Settings \> Backups. Existing sites with a saved location keep it, and existing backups stay in their original location.

1. Enable R2 in the connected Cloudflare account. No domain, Zone ID or tunnel is required. The account token needs Workers R2 Storage Read to inspect bucket privacy and Write to create buckets.
2. Enter a private bucket name. Testing uses an existing bucket or creates it only if Cloudflare confirms it is missing. Permission and connection errors never trigger creation. Keep public development URLs and custom-domain access disabled.
3. For a new bucket, test with its name first to create it. Then generate bucket-scoped Object Read & Write keys in Cloudflare R2 and test again.
4. Paste the separate S3-compatible access key ID and secret access key, not the account API token. Leave both blank to retain saved keys for this bucket.
5. Test and save each bucket separately. This checks a temporary private upload, read and removal before saving. Adding a bucket does not change the default, and a new service remains disabled until you enable it.
6. Enable R2 and save storage settings. Then choose a verified bucket as the default for new sites and customer purchases in Settings \> Backups if required.

Use Access Key ID (32 hexadecimal characters) and Secret Access Key (64 hexadecimal characters). Do not use the separate Token Value. Cloudflare shows the secret only when creating the keys; create replacement credentials if it was not saved.

Local storage uses the configured Laravel disk. Before disabling R2, choose another default location in Settings \> Backups and change any sites assigned to R2. Existing R2 backups remain available using their saved bucket and credentials.

Changing the default does not change existing sites with a saved location. Keep access to old buckets so previous backups can still be restored or deleted. Changing a bucket's access keys updates access to its existing backups too. Do not expose backup buckets through public Workers or other services.
