# Products and inventory access

With permission teams enabled, the existing `inventory` gym module controls four
reviewed sections. The role editor exposes `warehouses.manage` and
`inventory_categories.manage`, `products.access` and `stock.adjust`, one row per
section. The first three cover catalog listing, creation, editing, status changes
and deletion. Consumption covers listing, product selection and recording new
write-offs. These four grants are independent; historical write-offs have no
supported editing/deletion operations.

The platform owner enables the inventory module; each gym's super_admin assigns
the four permissions. Missing/disabled modules deny catalog access and lock its
role settings. Initial staff templates, existing module flags and grants are not
rewritten. The existing whole-module publication includes all eleven inventory keys,
preserving hidden grants, and uses ordinary role synchronization between CRM
instances. No migration or automatic permission grants are required.

`InventoryAccessService` supplies `inventoryCapabilities` to the sidebar and
catalog buttons. Route and service boundaries authorize the actual gym, with row
locks during mutations. Creation uses the fresh actor's assigned gym, ignoring
submitted gym IDs. Global owners can review existing catalogs across gyms;
creation still requires an assigned gym, matching the existing forms.

Category creation validates that its parent is a top-level category in the same
gym. Lists omit malformed foreign children. Deletion validates and locks the
whole tree first, rejecting foreign descendants and cycles without partial
changes. Both the category endpoint and generic table endpoint use this guarded
cascade. Generic status changes also require the relevant catalog permission.

Product list/create forms use dedicated, gym-scoped selection methods, allowing
reference selection without catalog management. Product creation validates the
warehouse, root category and matching subcategory in the form and again under
transaction locks in the service. This selection does not grant catalog access.
The consumption screen has its own searched product picker, allowing write-offs
without product management. Mixed foreign product selections roll back the whole
transaction; malformed foreign stock links cannot be consumed. Product management
does not enable consumption. Pricing, stock arithmetic, QR, cashier sales, HDM and
refunds retain their existing business rules and parent authorization. Old complete
ten-key inventory draft snapshots retain their fingerprints; no implicit product
management grants are projected from historical fine-grained keys.

Install compatible code in SEV and SPITAK before configuring the permissions.
Use isolated SQLite checks for HTTP/generic requests, foreign IDs and malformed
trees, reference selection, permission/module revocation and publication sync.
