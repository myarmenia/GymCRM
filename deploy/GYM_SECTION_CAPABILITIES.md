# One permission per section

With `permission.teams=true`, the following sections require the gym's enabled
module (including its dependencies) and one published permission for the actor's
gym role:

| Section / module key | Permission | Required module |
| --- | --- | --- |
| Trainers / `trainers` | `trainers.access` | `staff` |
| Contact notes / `contact_notes` | `contact_notes.access` | — |
| Schedules / `schedules` | `schedules.access` | — |
| Trainer occupancy / `trainer_occupancy` | `trainer_occupancy.access` | `trainers` |
| Entry and exit reports / `entry_reports` | `reports.entry.access` | `entry_control` |
| Discount catalog / `discounts` | `discounts.manage` | `memberships` |

The platform owner manages modules on the gym form. The gym's `super_admin`
manages role permissions in `/hy/gym/{id}/roles`. The existing save button saves
all role changes together, with version checks and the existing publication sync.

The role editor shows disabled modules as read-only, including modules whose
dependencies are disabled or unconfigured. Saved checkboxes remain visible.
Manual saves recheck the module settings under the same gym row lock used by
owner module updates and module sync. Changing permissions of a disabled module
rejects the entire save, including direct requests and forms opened before the
owner disabled the module. Unchanged grants for disabled modules may be carried
through a save of another, enabled module. Re-enabling a module restores editing
without changing its saved role permissions. Imported publications retain their
existing synchronization rules; this check applies to manual role edits.

`contact_notes`, `trainer_occupancy`, and `discounts` are new module keys. Missing
settings are disabled. This change does not create rows, assign permissions,
change existing grants, or run migrations. Enable the desired modules and save
the desired role checkboxes explicitly before expecting staff access.

## Enforcement

`SectionAccessService` supplies `sectionCapabilities` to Inertia and the sidebar.
`AuthorizeSectionAccess` checks HTTP routes before form processing. The services
and generic table endpoints also enforce the relevant record's gym boundary.
Client-side menu visibility is therefore not the security boundary.

One checkbox grants the section's supported operations, subject to existing
ownership and business rules:

- Trainers restricted to their own data remain restricted to themselves. A
  trainer cannot edit shared timetables. Salary viewing and payroll mutations
  retain their existing financial role restrictions.
- A schedule shared with another gym cannot be changed by an employee of only
  one gym. Locked schedules remain locked.
- Contact notes retain responsible sales-manager assignment rules. The same
  section permission governs manually adding a note from a customer card.
- Entry-report exports use the same permission as the report screens and keep
  the current gym filter.
- `discounts.manage` governs the discount catalog. Applying a discount to a sale
  still requires the separate membership-sale discount permission.

## Compatibility and rollout

Legacy granular keys remain in the catalog and historical snapshots, but are
hidden for these sections in the editor. They do not implicitly grant the new
section permission. `members.notes.create` also remains a historical key; the
editor and runtime use `contact_notes.access` for manual contact notes.

Old complete module scopes are decoded without rewriting their fingerprints;
new section permissions are introduced through the existing explicit role
publication flow. The initial staff template is unchanged.

Deploy compatible code to both databases' applications before publishing a new
scope. Rebuild the frontend and restart long-running workers so they load the
new catalog. Existing `SYNC_ENABLED` controls the ordinary SEV → SPITAK delivery;
there is no separate section-sync switch. Confirm delivery before configuring
the same gym on the target application.

Local regression checks use SQLite in isolated containers, without access to
persistent databases. `tests/Feature/SectionAccessTest.php` covers the six flags,
foreign records, direct table endpoints, trainer restrictions, revocation and
publication rollback. `RuntimeScopedSyncTest` covers a new section permission
being delivered between isolated source and target databases.
