### Local Aeris log retention

Removes dated Aeris operation logs (aeris-operations), the dedicated mail log (aeris-mail), the Stripe log (aeris-stripe), and other supported local application logs. Supported single-file channels switch to daily rotation on startup. Existing undated files, remote worker logs, Docker output, and custom, tapped or external channels are not automatically removed. Cleanup runs on the Aeris schedule.
