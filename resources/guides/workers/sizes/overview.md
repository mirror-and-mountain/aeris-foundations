A hosting size is the allocation one site environment receives. Plans assign a hosting size to each environment, and the worker's machine size limits apply across all of them.

## Add a hosting size

1. Choose **Add size** under the environment type.
2. Enter a name, CPU (millicores), memory (MiB) and storage (MiB). Storage `0` means no enforced quota, not unlimited disk.
3. Save. Changes apply to new environments only; existing environments are not resized.

## Container limits

Each size's CPU and memory are split into hard limits for the environment's containers. Save the totals first, then customize the split if needed. The container limits must add up to the size totals.

Remote VS Code runs in the development SSH container. 256 MiB has caused out-of-memory failures; start at 512 MiB or more and test your builds and plugins.

## Worker headroom

The headroom table compares each worker's capacity with its host overhead and current reservations, using the last saved check. Refresh a worker from its details page for current figures.
