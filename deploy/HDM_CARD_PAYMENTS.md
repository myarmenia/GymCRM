# Integrated card payments

New integrated HDM card payments wait for bank confirmation before income is recorded.
Unknown results block another payment and sale changes. Never resend a submitted
integrated POS request automatically. The existing WAMP gateway is unchanged.

A cashier can review a pending submitted card payment, choose confirmed charged
or confirmed not charged, and explicitly confirm the result. The comment is optional.
The first choice records income and recalculates debt; the second cancels only
that attempt so a new payment can be made. This action does not call the bank or
HDM, create a fiscal receipt, or refund money.

The manual decision is a separate `card_resolution` HDM operation linked to the
original operation, with actor UUID/name, time, outcome and optional comment.
Its successful status records the CRM decision, not a successful fiscal receipt.
The sales list labels a manually confirmed payment separately from fiscal status.
These existing shared fields are preserved by SEV's sale synchronization.

Cashiers are selected by the authenticated CRM user on the original device.
Each shift worker needs their own active HDM cashier binding. No fallback to
another user's credentials is allowed.

Automatic CRN/rseq receipt lookup is deferred until the gateway command/response
is corrected and verified. Error 164 means cashless payment failure; it does not
by itself prove that no money was charged. No migration or historical backfill is
needed. Refresh open browser tabs after deploying the CRM changes.

## Reviewing old recorded card payments

Old paid HDM card payments without a successful or external fiscal receipt can
be reviewed, including payments with no HDM operation. Confirming a charge keeps
existing income. Confirming no charge cancels the payment, recalculates debt and
posts one linked correction against any existing income, using its recorded
amount. Missing income creates no correction expense. Numeric legacy ledger
keys and UUID keys are supported.

A full refund already completed outside CRM can be recorded as
`refunded_externally`. This creates one paid child refund and its financial
expense, without a bank or HDM request. Membership cancellation is a separate
action. A confirmed charge can later have a separate external-refund event;
earlier decisions remain immutable. Existing pending or paid refunds and
advances included in a later final receipt are protected from this exception
flow.

The list shows separate manual confirmation, cancellation and external-refund
labels. The payment page keeps the event history and identifies the actor and
time. Spitak uses its ordinary payment amount and final price; it does not
require SEV's internal amount fields. SEV's aggregate sync copies these events
and payments and rebuilds financial projections idempotently in both databases.
Install the matching SEV sync change before using the new decisions in Spitak.
No migration, gateway update or historical backfill is required.
