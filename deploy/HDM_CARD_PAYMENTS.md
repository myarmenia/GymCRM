# Integrated card payments

New integrated HDM card payments wait for bank confirmation before income is recorded.
Unknown results block another payment and sale changes. Never resend a submitted
integrated POS request automatically. The existing WAMP gateway is unchanged.

A cashier can review a pending submitted card payment, choose confirmed charged
or confirmed not charged, and explicitly confirm the result. The comment is optional.
The first choice records income and recalculates debt; the second cancels only
that attempt so a new payment can be made. This action does not call the bank or
HDM, create a fiscal receipt, or refund money. Existing paid payments are untouched.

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
