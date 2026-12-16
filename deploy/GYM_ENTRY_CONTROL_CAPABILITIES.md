# Entry control

With `permission.teams=true`, the existing `entry_control` module now enforces
five role permissions in the existing role editor:

| Permission | Behavior |
| --- | --- |
| `entry.codes.view` | View the code list and its menu item |
| `entry.codes.create` | Create entry codes |
| `entry.codes.update` | Edit entry codes and change their status |
| `entry.codes.delete` | Delete entry codes |
| `entry.scan.manual` | Enable manual registration, additionally requiring the existing customer/staff attendance permission |

The module still requires `members`. Missing or disabled settings, including its
dependency, deny access. The owner enables modules and the gym's super_admin
saves role permissions. No migrations, automatic settings changes, or blanket
grants are introduced. Initial staff templates remain unchanged. The catalog's
historical `entry.view` and `entry.codes.manage` keys are retained but hidden.
Old published `entry.codes.manage` grants continue authorizing all four code
actions until the split is explicitly reviewed. The editor projects these four
checks without writing settings; reviewing the split preserves omitted roles.
After publication includes the new keys, legacy manage no longer overrides
individually disabled actions. Reserved `entry.view` never activates catalog
access on its own.

`EntryControlAccessService` supplies `entryCodeCapabilities` to the menu and
catalog buttons. Create/update-only writes redirect to the dashboard if the role
cannot view the list. Route middleware checks before form processing. Code service methods
and generic table mutations also check the actual record's gym. An employee
cannot create codes in another gym, move a code to it, select that gym in a
lookup, or mutate its records. Code writes lock the record before authorization
and mutation. Platform-owner review remains available across existing gyms.

Manual registration uses both `entry.scan.manual` and either
`members.visits.record` or `staff.attendance.record`. This is enforced centrally
by `AccessService`, so the existing customer/staff forms, capability flags and
keyboard scanner use the same decision. After resolving a scanned card, the
existing target-specific permission and ownership checks run before attendance
or broadcast side effects. RFID-only scanning, membership validity, blocked
customers, guest limits and duplicate-entry behavior retain their existing
business checks. Device EES requests keep their device/MAC and membership flow;
they do not use the employee's manual-registration permission.

Manual UI locations: the RFID input on `/hy/person/list`, customer visit form
`/hy/person/visits/{id}`, and employee attendance form `/hy/user/show/{id}`.
The keyboard scanner and customer form record entry only; the employee form
records both entry and exit. Device traffic remains outside this employee
permission.

Selecting or assigning a card inside an authorized customer/staff form remains
part of that form's existing permissions, even without catalog management.
Creating a customer's card inline requires `members.create` for that gym.
Internal activation and release during customer, staff and guest operations
retain their parent operation's authorization. Public card-picker requests
require an appropriate customer/staff create/update permission for the requested
gym. An already assigned `current_id` additionally requires update access to its
linked customer or employee; a forged ID cannot expose another entity's card.

Saving the newly exposed permissions extends the complete seven-key module
scope through the existing atomic role publication and synchronization flow.
Install compatible application code in SEV and SPITAK before configuring the
new permissions. Existing grants for manual attendance alone are insufficient
after this rollout: explicitly enable the module and save `entry.scan.manual`
for roles which should continue recording manual attendance.

Isolated tests cover direct requests, generic table endpoints, foreign gyms,
permission combinations, immediate revocation, picker access, inline card
creation and source-to-target role scope delivery. Existing turnstile, guest,
membership and attendance regression tests also run without real devices or
persistent databases.
