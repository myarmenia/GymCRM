# Activity log access

With permission teams enabled, the existing `audit` gym module and `audit.view`
permission control both the activity log list and record details. The role
editor exposes one permission. The sidebar uses the same section capability;
controller checks also protect direct requests. There are no log mutation routes.

The platform owner enables the module. A gym's super_admin grants view access
to selected roles through the existing atomic publication and synchronization
flow. Reading configuration grants nothing. Missing/disabled module settings
deny access, and disabled modules cannot have their grants changed. No migrations,
automatic module activation, or blanket grants are introduced.

The controller resolves fresh actor identity and uses the current gym and global
owner assignment for visibility. Non-owners see only their assigned gym, excluding
owner actions identified by current owner assignments or the saved owner flag.
The same visibility query scopes filters and direct record URLs. Platform owners
retain visibility across gyms, including owner and platform activity.

This permission controls viewing. Audit writers continue recording when the module
is disabled or the actor cannot view logs. A log viewer can inspect recorded changes
through the existing detail screen; grant this permission to trusted roles.

Install compatible code in local SEV and SPITAK before configuring the module and
role permission. Test with owner module settings, gym-role settings, direct URLs,
and ordinary publication synchronization. Production configuration remains an
explicit deployment step. Existing legacy mode retains its role checks.
