A machine size describes one whole server from your provider. Hosting sizes describe what each site environment on that server receives.

## Add a machine size

1. Choose **Add provider size**.
2. Enter the provider, a size name and the provider package ID (for example `rock-8`). The package ID is required before the size can be used in a provisioning profile.
3. Enter the memory, CPU cores and storage from the provider's specification.
4. Choose the **usage**: shared, dedicated to a site, or dedicated to an organization. Pools and profiles must use a size with matching usage.
5. Set **Max environments** for one server.
6. Enter the provider cost and, optionally, the suggested prices in the instance currency's smallest unit (for example `3750` for 37.50).
7. Save.

A size used by a plan, pool or profile cannot change its hardware, provider, name or usage. Create a new size instead.

## Optional limits

- **By environment type:** cap development, staging and production environments separately. Enter `0` for no additional limit.
- **By hosting size:** cap each hosting size within its environment type.

## Apply limits to workers

Workers only accept pool placements once they enforce the same limits as their machine size.

1. Stop the worker.
2. Set the environment-type limits with `aeris configure --max-development-environments`, `--max-staging-environments` and `--max-production-environments`.
3. If you set hosting-size limits, run `aeris configure --hosting-size-policy '<policy>'` using the JSON shown under the size.
4. Start the worker and check it from its details page.
