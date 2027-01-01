UPGRADE FROM 8.4 to 9.0
=======================

Form
----

 * Replace any validation group named `*` in the `validation_groups` option. It now selects all groups on the data and form fields.

Validator
---------

 * Rename any validation group called `*` in constraints and group sequences.
   Passing `*` to `validate()`, `validateProperty()` or `validatePropertyValue()` now selects all groups.
   The wildcard takes precedence over other groups passed alongside it and bypasses the default group sequence.
   A constraint in several groups runs once. Explicit group restrictions on the `Valid` constraint still apply.
