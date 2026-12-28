A hosting size is the allocation one site environment receives. Plans assign a hosting size to each environment, and the worker's machine size limits apply across all of them.

## Add a hosting size

1. Choose **Add size** under the environment type.
2. Enter a name, CPU (millicores), memory (MiB) and storage (MiB). Storage `0` means no enforced quota, not unlimited disk.
3. Save. Changes apply to new environments only; existing environments are not resized.

## Container limits

Each size's CPU and memory are split into hard limits for the environment's containers. Save the totals first, then customize the split if needed. The container limits must add up to the size totals.

Remote VS Code runs in the development SSH container. 256 MiB has caused out-of-memory failures; start at 512 MiB or more and test your builds and plugins.

Hosting sizes are shared by every application. The **application container** runs the site itself, such as WordPress for Meros sites.

The setup container only runs while a new environment is being provisioned, before the application starts. Once provisioning finishes, the worker adds the setup limit to the application container, so it runs with both limits combined. For example, the production Basic size runs the application with 750 millicores and 1024 MiB. The environment's total reservation does not change. The sizes editor, plan sizing, environment resource form and sizing calculator show this **Application container after provisioning** limit.

## Recommended starting sizes

These are the initial defaults, not guarantees. CPU is in millicores and memory is in MiB. Managed DNS is a per-environment proxy used for network isolation by installed Linux workers, not public domain DNS. Its limit is included in the totals below but is added by the worker rather than the editable hosting size.

| Environment | Size | Application | Database | Setup | SSH | Editor | Test DB | Managed DNS | Total |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Production/staging | Basic | 500 / 512 | 250 / 512 | 250 / 512 | 100 / 256 | — | — | 100 / 64 | 1200 / 1856 |
| Production/staging | Standard | 750 / 768 | 500 / 512 | 500 / 512 | 250 / 256 | — | — | 100 / 64 | 2100 / 2112 |
| Production/staging | Advanced | 1500 / 1536 | 1000 / 1024 | 1000 / 1024 | 500 / 512 | — | — | 100 / 64 | 4100 / 4160 |
| Development | Basic | 500 / 512 | 250 / 512 | 250 / 512 | 250 / 512 | 250 / 512 | 100 / 256 | 100 / 64 | 1700 / 2880 |
| Development | Standard | 750 / 768 | 500 / 512 | 500 / 512 | 250 / 512 | 500 / 512 | 250 / 256 | 100 / 64 | 2850 / 3136 |
| Development | Advanced | 1500 / 1536 | 1000 / 1024 | 1000 / 1024 | 500 / 1024 | 1000 / 1024 | 500 / 512 | 100 / 64 | 5600 / 6208 |

Use **Infrastructure → Sizing calculator** to combine the current catalog's sizes, estimate the worker's site allowance and find the minimum CPU and RAM for a machine. It always includes 100 millicores and 64 MiB per environment for managed DNS, as used by installed Linux workers; other worker configurations may report no DNS overhead. Shared plans are assumed identical. The optional Aeris portal allowance is only a rough estimate; measure portal usage and allow for other workloads. Check actual detected resources and disk capacity on the target machine.

## Worker headroom

The headroom table compares each worker's capacity with its host overhead and current reservations, using the last saved check. Refresh a worker from its details page for current figures.

Size estimates use the selected worker's total site allowance as if empty, include its reported per-environment overhead, and assume every environment uses the same size. The calculator instead combines the selected environment sizes and assumes installed Linux worker overhead, so the numbers are not directly interchangeable. Worker disk quotas and environment limits can also reduce the estimate. Neither accounts for existing reservations or other workloads. If overhead is not reported, the estimate is unavailable; refresh the worker or update it to a version that reports overhead.
