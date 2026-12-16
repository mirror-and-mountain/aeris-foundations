Workers require HTTPS in hosted mode. Their API token is encrypted and never displayed after saving. Bundles generate private per-worker mTLS credentials; separately registered workers use system TLS trust.

The server label is a name you provide, not a verified server identity.

Tags are comma-separated labels, such as shared, dedicated, uk. Tags do not allocate workers or enforce isolation.

<!-- if:existing_worker -->
Leave the token blank to keep it. A new token is required if the URL changes.
<!-- endif -->

<!-- if:new_worker -->
The API token must contain at least 32 characters.
<!-- endif -->
