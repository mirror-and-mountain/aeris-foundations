Choose the machine size every site on the plan uses. A dedicated machine size gives each site its own server; a shared one places several sites on each server. Then choose the locations customers can pick from. Each location needs a pool for the machine size before customers can choose it.

Choose a required production size and any development or staging sizes to include. Production is provisioned when the plan is purchased; customers create optional environments when needed. Prices are integer minor units, such as cents. Check worker budgets before offering a plan.

Production is included and provisioned at purchase. Included development and staging environments are available for customers to create later and are not provisioned automatically. Their space is still reserved on the site's server from purchase, so a plan is only sold when the server can hold every included environment.

Custom domains are included in the hosting price, not billed separately. Price the plan accordingly. Each included environment may connect one verified domain.

Operators and site owners can move a site to any other active plan of the same service with **Change plan**. Site owners can also move a site to another location on its plan. A site keeps its server when the machine size and location stay the same; its environments restart briefly while they are resized. Otherwise the whole site moves to a server in the matching pool. A plan cannot drop an environment the site still has. After the change finishes, the Stripe subscription switches to the new price and the prorated difference is invoiced immediately. Environments on plan sites are resized only by changing the plan.
