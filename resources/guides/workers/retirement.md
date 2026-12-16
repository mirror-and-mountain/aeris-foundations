Removing a connection does not stop or uninstall a worker. Remote decommissioning is not supported; use the worker host.

1. Install and verify a replacement worker, assign it to each affected organization, and plan downtime and backups.
2. For each site on the old worker, start all environments and settle routing and ongoing operations; remove managed SSH routes. Open the site and choose Move site. Select the replacement and confirm the address plan. All environments move together; individual environments cannot be moved separately.
3. Wait for each move to complete, resolve any failed or uncertain recovery, confirm routing and test the destination. Source environments remain stopped on the old worker; inspect them and retained backups before retiring it.
4. Remove unused organization assignments and resolve pending backups, bundle downloads, updates and managed resources. Remove the worker connection only after these dependencies are cleared.
5. On the old host, run the following command and type the displayed confirmation to disable the service and stop/remove recorded managed containers: Linux `sudo aeris decommission` or macOS `~/.aeris/bin/aeris decommission`.
6. Then remove the worker installation and credentials with the following command and type the displayed confirmation: Linux `sudo aeris uninstall` or macOS `~/.aeris/bin/aeris uninstall`.

Both commands preserve site data and volumes. Uninstall refuses while managed containers are running. Inspect and dispose of retained data separately according to your policy.
