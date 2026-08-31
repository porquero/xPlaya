# custom/

This directory is the only place client- or vertical-specific code may
live. `backend/core/` is the untouchable base engine (the permission
engine, the 6 fixed entities, the data access layer) - it is never edited
per client, mirroring EspoCRM's own Core/Custom split.

- `Entity/` - any entity beyond the 6 fixed ones (e.g. a hypothetical
  `Contract` entity for a specific client), added here once Phase 2's
  Entity Manager exists. Empty in Phase 1.
- `Extension/` - overrides or additions to a core entity's fields/behavior
  (e.g. Autofocus-specific fields on Account) without touching
  `core/Domain/Entity`.
- `Service/` - custom application services (e.g. the future contactability
  addon).
- `Resource/` - any other custom resource: metadata, i18n overrides, etc.

Nothing in `core/` may reference anything under `custom/` - the dependency
only ever points one way, the same as EspoCRM's Core never referencing its
own Custom module.
