# Changelog

## 2.3.0 — 2026-11-14

- `upsert()` now compiles for **SQL Server**. It previously fell through to the
  PostgreSQL branch and emitted `ON CONFLICT`, which SQL Server has never
  supported — so the one port method the architecture tells repositories to use
  instead of hand-writing driver SQL produced invalid SQL on a driver the
  configuration accepts. SQL Server gets a `MERGE` with `WITH (HOLDLOCK)` (the
  hint is what makes it atomic; without it two sessions can both decide "not
  matched"), a terminating semicolon, and each placeholder used exactly once.
  An upsert with no conflict column is now refused there rather than compiling
  to a statement that would match an arbitrary row.

## 2.2.0 — 2026-10-20

- Add `DB_EMULATE_PREPARES` (bool, default off) for MySQL/MariaDB. When on, PDO
  emulates prepared statements, so each query is one round trip instead of
  three. The adapter binds parameters by PHP type in that mode so `LIMIT`/`OFFSET`
  placeholders keep working. The default is unchanged.
