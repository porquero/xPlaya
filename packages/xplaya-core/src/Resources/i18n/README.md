# i18n labels

Convention: technical names (tables, columns, entity names, field names -
everything under `role_permission_field.field`, `entity_type.name`, etc.)
are always in English and never change per locale. As of docs/04, "field
names" specifically means the LOGICAL (camelCase) name declared on each
entity's FieldDefinition (`creditLimit`, not the physical column
`credit_limit`) - the dictionary keys below match that, not the schema.
What a user sees is resolved at display time from a dictionary keyed by
the technical name, one JSON file per entity per locale - this mirrors
EspoCRM's own `application/Espo/Resources/i18n/{locale}/{Entity}.json`
layout exactly.

`Account.json` here is a worked example for the one entity that carries
the prototype's sample sensitive field (`creditLimit`). The other 5 core
entities are not filled in yet on purpose - Phase 1's job was to establish
the convention and prove it end to end for one entity, not to translate
the whole system before there is a UI to render it in. Adding a new
locale is: add a `{locale}/` folder with the same file names; adding a
label for a new field is: add one key to each locale's file. Neither
requires a code change or a schema migration - this is the same design
principle as `entity_type` (data, not code, is what changes when the
system grows).

No resolution logic exists yet (there is no UI in this phase to resolve
labels for). This directory is the data half of that future mechanism.

## Superseded by docs/27

The "future mechanism" above is now built, and it is NOT this directory:
docs/27 replaced file-based i18n with `xplaya_label`, a plain table
administrable from the browser through the same generic CRUD screens as
any other entity (Schema\Definition\LabelDefinition) - see
Access\LabelResolver and Http\Labels. A label editable only by editing a
JSON file and redeploying never satisfied the actual requirement (admin
should be able to fix a label from the UI, live), so the file-per-locale
approach documented above was abandoned before it was ever wired to
anything. `Account.json` in this directory was migrated into
`database/seed_demo.sql`'s `xplaya_label` rows verbatim, both locales.
These JSON files are kept only as a historical record of the docs/04 era
design and are read by nothing - safe to delete whenever this stops being
useful as a reference.
