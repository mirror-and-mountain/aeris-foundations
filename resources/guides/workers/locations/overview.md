A location is a place where you run servers, such as London or New York. Customers choose one of a plan's locations when they buy it.

Aeris only stores the name. The data centre, virtual network and provider credentials belong in the GitHub environment of the location's connector.

## Use a location

1. Add the location here.
2. In **Settings → Integrations → GitHub**, add a connector for it. Connectors for different locations can use the same repository with different GitHub environments.
3. Add a provisioning profile that uses that connector.
4. Add a pool for each machine size you offer in the location.
5. Offer the location on each plan under **Services → Plans**.

A location without an enabled pool for a plan's machine size is shown to customers as not available.

Renaming a location changes what customers see. A location cannot be deleted while connectors, pools or plans use it. Existing sites keep the location recorded on their order.
