# MySQL and MariaDB upgrades to UTC

Vora writes UTC and pins the database session to `+00:00`. Older releases
inherited the server time zone. On those installations the database may have
interpreted UTC wall-clock values in a different zone when storing `TIMESTAMP`
columns. Switching the session to UTC can move an existing expiration in either
direction. The offset today does not establish the offset at the original date.

## Before publication

Both release profiles run the same offline check before changing the live
release. Preflight reads the selected release's active configuration cache,
or its database configuration source if uncached, as data. It checks the
selected connection's UTC setting. It never connects to the database. Standard
installations already pinned to UTC need no marker. SQLite is unaffected.

If preflight stops publication, first check that the selected database connection
is correct. A database URL must not override the UTC pin or select a MySQL
driver through a connection lacking that pin. A confirmation cannot override
these checks. A missing, ambiguous or custom configuration needs review.
For an uncached installation with a custom connection URL, verify the previous
effective URL separately before publication, even if preflight passes. In
particular, check for a literal URL or a variable other than `DB_URL` that
could override the declared session zone.

- **New installation** — Verify the intended schema is empty. Only when the
  target also has no installed application, database configuration or cache,
  place a regular private file named `.vora-utc-upgrade` containing `empty`
  in the target root alongside its `.env`. A restored database is an upgrade.
- **Upgrade or restore** — Establish the historical session zone from records
  for the affected deployment and database. If it was always UTC, document the
  evidence. Otherwise pause writes and take a verified backup. Compare affected
  expiration and validity timestamps under the original and UTC settings on
  an isolated copy. Include apparently expired entries that could become valid
  again. Reconcile against authoritative issuance records and invalidate or
  reissue time-limited access when the intended deadline cannot be established.
  Verify access boundaries before cutover. Do not apply a blanket offset to
  historical records, UTC-era writes or `DATETIME` columns.
- **Confirmation** — After review and any required reconciliation, place
  `.vora-utc-upgrade` containing `reviewed` in the selected target root.
  Retry publication with writes still paused. Confirm UTC sessions and the
  reconciled deadlines before resuming traffic. Remove the marker if still
  present, including on a retained rollback release or after an aborted attempt.
  Keep it out of source control, deployment templates and shared storage.

The guard checks a release transition. It cannot establish how older data was
written on an installation that already switched to UTC. For an earlier switch
without a recorded review, or a restore onto already-pinned code, perform the
same historical review even if preflight succeeds. Manual deployments must
follow the same procedure before changing the active release.
