A machine size describes one server from your provider. Hosting sizes describe what each site environment on that server receives. Aeris works out how many environments fit on a server from its CPU and memory, so there is no environment count to maintain.

## Add a machine size

1. Choose **Add machine size**.
2. Enter the provider, a size name and the provider package ID (for example `rock-8`). The package ID is required before the size can be used in a provisioning profile.
3. Enter the CPU cores, memory and storage from the provider's specification.
4. Choose the **usage**:
   - **Shared:** servers host environments for many sites and customers.
   - **Dedicated:** each server hosts the environments of a single site only.

   Pools and provisioning profiles must use a size with matching usage.
5. Check the **Capacity** estimate. It shows how many environments of each hosting size fit on one server.
6. Save.

A size used by a plan, pool or profile cannot change its provider, name, package, hardware or usage. Create a new size instead.

## How capacity is calculated

Aeris keeps at least 10% of the server's CPU and memory, and at least 250 mCPU and 256 MiB, for the operating system, Docker and the worker. The rest is shared by the server's environments. An environment is only placed on a server when its hosting size fits in the CPU, memory and disk that are still free.

The estimate assumes every environment uses the same hosting size. In practice servers hold a mix, and the worker checks the real remaining capacity on every placement. Provisioning profiles start from the same reserve and can hold back more.

## Cap environments by type (optional)

CPU and memory already limit how many environments fit. Use the caps under **Cap environments by type** only when you want to hold back room on a server, for example to allow at most two development environments. Enter `0` for no cap.

## When changes apply

Capacity settings are applied to a server when it is provisioned. Changing them affects new servers only; reprovision existing servers to apply them. A pool only places environments on servers that match their machine size's current settings.
