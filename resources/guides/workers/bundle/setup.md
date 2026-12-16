Build a private installer from a published aeris-worker version tag. The worker is registered only after a successful build. Installation does not contact Aeris; Aeris must be able to reach the worker's HTTPS API.

The build runs on the worker-bundles queue; the next page checks its status. Ready downloads expire after 15 minutes and can be claimed only once. Server and Aeris client certificates are valid for 825 days; renew them from the worker details page.

An interrupted download leaves an unverified connection: remove that unused connection and rebuild under a new name.

The certificate matches the worker URL's hostname or IP. The bundle listens on 0.0.0.0 at this port (443 if omitted). Ports below 1024 may require elevated privileges.
