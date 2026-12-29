# Gym finance access

With permission teams enabled, the owner enables the `finance` module and the gym's super_admin assigns five role permissions:

| Permission | Scope |
| --- | --- |
| `finance.view` | View the gym ledger, balances, filters, print and Excel export |
| `finance.transactions.create` | Create manual income/expense entries; also requires `finance.view` |
| `finance.transactions.reverse` | Reverse eligible manual entries; also requires `finance.view` |
| `finance.categories.manage` | Create income/expense categories; also requires `finance.view` |
| `finance.cashbox.view_own` | Today's existing personal cashbox, scoped to the current employee and gym |

`finance.export` remains stored for compatibility, is hidden in the editor, and does not grant access independently. The personal cashbox does not grant gym-wide ledger visibility or mutation access. It includes membership receipts, manual income and expenses registered by the employee for today. Manual income contributes to the received total, incoming-operation count, net total and payment-method totals. Reversed manual entries and reversal rows stay excluded under the existing daily cashbox rules.

`FinanceAccessService` uses fresh active identity and persisted gym assignment. Employee requests cannot select another gym. The global platform owner can review and manage any existing gym. Reversal checks use the gym of the locked transaction, and preserve the existing rule allowing only unreversed manual entries. Source automatic membership, product and salary ledger recording is independent of these UI permissions and module visibility.

HTTP routes and service entry points enforce the same checks. Shared `financeCapabilities` controls sidebar entries and the separate Vue action buttons. Other cash register children retain their existing role boundaries. Report filter labels cannot expose unrelated gym category/employee names.

Opening the role editor is read-only. Explicit edits extend the saved module scope using the existing role publication/sync flow; no role assignments or default grants are added. Disabled modules lock editor changes while preserving stored permissions.

No migration is needed. Deploy matching code to SEV and SPITAK together with the existing permission-team activation prerequisites. No live module switches or grants are enabled by this change. Persistent queue workers should be restarted as part of the usual deployment procedure. Verify publication delivery through the existing sync status before assuming the other CRM received role changes.

Verify on an isolated database: view-only, independent action permissions, personal cashbox isolation, foreign records and crafted filters, stale actor/record identity, revoked permission/module, disabled role editor, automatic ledger idempotence and publication delivery with different local gym IDs. Preserve each CRM's existing financial calculations and audit behavior.
