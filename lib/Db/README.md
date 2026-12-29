Entities and mappers for the eighteen tables: vehicles, odometer readings, access, trips, the
audit trail, energy, maintenance, expenses, reminders, their receipts and their recipients,
documents, bookings and their recipients, partners, cost centres, budgets and outages. The schema is in
../../docs/architecture.md#data-model.

The base mapper carries optimistic concurrency: an update sends the `updated_at` it read, and a
stale one is rejected with 412. `AuditMapper` refuses every write but the insert — the trail is
append-only.
