Connect a Stripe account and configure the listed webhook events. A fresh worker capacity hold is required before checkout. Run the Laravel scheduler continuously to expire abandoned sessions and retry releases. Paid failures remain visible for operator recovery or refund; never treat the browser return as proof of payment.

### Customer billing emails

Stripe sends invoices, receipts and payment emails to the organisation's billing contact, but each email must be switched on in the Stripe Dashboard. Check these settings in live mode, and again in a sandbox if you test there.

In **Settings → Billing → Subscriptions and emails**:

- Under **Email notifications and customer management**, enable **Send emails when card payments fail**, **Send emails about expiring cards** and the email sent when a subscription is cancelled.
- Set **Payment method updates** and **Subscription management** to the Stripe-hosted customer portal, so emails include links to update a card or manage the subscription.
- Under **Manage invoices sent to customers**, enable **Send finalized invoices to customers** and **Send reminders if a recurring invoice hasn't been paid** if you use invoices that customers pay manually.

In **Settings → Customer emails**, enable **Successful payments** to send receipts, and **Refunds** if you issue them.

Aeris emails the billing contact when a cancellation is scheduled. It always emails the recipients in **Settings → Mail** about new, ending and ended subscriptions, because Stripe's team notifications don't cover these.
