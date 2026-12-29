# Pagination integration

This integration merges each repository's `origin/pagination` into `tenant+mobile` through the review branch `tenant+mobile+pagination`.

The update adds page sizes 10/20/50/100 and incremental loading for All (batches of 100), independent pagination in profiles, table scrolling and membership movement details/customer search in the finance screen. Existing permissions, module switches, gym filters and mobile identity rules remain authoritative on every request, including append and customer lookup requests.

Conflict resolution retains owner-only fiscal configuration, scoped staff roles and action flags, selection of the gym in a shared customer profile, SPITAK reminders/photo/documents, separate sale/refund permissions and trainer salary restrictions. Closed contact notes return an empty paginator. The trainer controller consumes only salary relations that the service explicitly loaded, preventing a hidden relation from being reloaded.

No migrations or dependency updates are added by pagination. After application, clear cached routes in both applications; normal development Vite reloads changed components, and deployments must build frontend assets. Restart existing SEV workers so they use the updated services. Runtime operations and integration testing described here apply to the local installations; production deployment is separate.
