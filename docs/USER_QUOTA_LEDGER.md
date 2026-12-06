# Permanent personal GB quota

Personal quota is database-scoped and separate from the reseller-bot construction quota.
The unified updater migrates existing allowance and its currently displayed used amount
into InnoDB account and journal tables. Deleted historical orders cannot be reconstructed
from the live database; reconcile old discrepancies from verified backups, never reset
all customer balances. After migration, deleting an order, deleting a payment record,
changing a plan, or moving an order cannot credit personal quota.

The account has a grant limit, committed used GB, and reserved GB. The journal stores
each admin adjustment, initial migration, delivered order, volume renewal and hold.
Normal successful paid purchases also consume an enabled personal allowance (legacy
behavior), capped by the available balance, without charging another invoice's hold.
No quota debt is carried into a new grant. Fixed plans use the whole-GB per-service
charge at delivery; custom orders use their actual invoice volume.

Quota checkout is reserved atomically before remote provisioning. An old zero-price
invoice without a trustworthy snapshot must be regenerated. A confirmed pre-panel
capacity failure releases only its unconsumed reservation. An uncertain remote response
is not automatically refunded or retried: the invoice goes into quota_review and the
unused hold stays reserved for an operator to reconcile against the panel. Completed
debits are never reversed by service deletion. Explicit admin grant, zero, mode change
and reset remain separate audited operations; reset/disable is blocked during a hold.

Deployment: use the universal updater with a passing exact main-commit CI, stopped
web/cron workers and its verified full database backup. Do not copy config.php or
bot.php alone, and do not run the legacy install/update.php. Verify migrated balances
and a small live test purchase before enabling broad sales.
Initial rollout rollback: the updater holds the exclusive worker guard until services have restarted successfully. If the first rollout fails before cutover, only an unopened migration (opening entries, no holds or usage) may be rolled back; the verified SQL backup is retained. Non-deleted inactive reseller databases with existing orders tables are included in migration so a later reactivation cannot use stale personal quota totals.
