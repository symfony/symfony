UPGRADE FROM 8.4 to 9.0
=======================

Validator
---------

 * Rename any validation group called `*` in constraints and group sequences.
   Passing `*` to `validate()`, `validateProperty()` or `validatePropertyValue()` now selects all groups.
   The wildcard takes precedence over other groups passed alongside it and bypasses the default group sequence.
   A constraint in several groups runs once. Explicit group restrictions on the `Valid` constraint still apply.
