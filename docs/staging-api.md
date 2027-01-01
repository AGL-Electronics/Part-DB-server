# Engineering staging API

The routes below are mounted at `/api/staging` without a locale prefix. Send
`Authorization: Bearer <token>`, `Accept: application/json` and, for POST requests,
`Content-Type: application/json`. The caller needs API access plus parts and storage
location read permissions. A browser session alone is not sufficient.

## Read operations

- `GET /capabilities` reports `staging`, `transfers` and `location_writes`. These
  describe the server, not permission to write. A read-only token can check all three.
- `GET /locations/{id}/lots` returns only lots at that location. Use `amount` for the
  transfer's expected quantity, `available` for the pick limit. Unknown stock is not pickable.
- `GET /scan?q=...` resolves native labels and returns readable barcode candidates.
  A lot's `location_id` lets the client reload its current balance. A part candidate is
  not a lot. Choose explicitly when the status is `ambiguous`.
- `GET /parts/{id}` and `POST /parts/bulk` (`{"ids":["1","3"]}`, at most 50)
  expose part details and permitted attachment metadata, not files or storage paths.
- `GET /parts/{id}/purchases` lists purchase quantities and fulfillment for the exact
  part ID. It does not modify purchase orders.
- `GET /transfers/{request_id}` returns the original caller's transfer receipt or 404.

## Writes

Use a separate edit-level token with only the required account permissions. Pass
Part-DB IDs as decimal strings and a new UUID `request_id` for each logical operation.
Keep the same UUID, payload and Part-DB user when retrying after a timeout.

- `POST /locations` requires storage location creation permission and a `name`.
  `parent_id` and `comment` are optional.
- `POST /locations/{id}/parent` requires edit permission, `expected_parent_id` and
  `parent_id`. Use `null` for the root. Reparenting does not recreate lots.
- `POST /transfers` requires stock move and destination lot creation permissions.
  Example body:

```json
{
  "request_id": "04f2921d-f2c4-4086-9edf-bdc0ee68c014",
  "source_lot_id": "44", "expected_source_location_id": "12", "expected_source_amount": 10,
  "destination_location_id": "18", "quantity": 2, "unit": "m",
  "initiator": "engineering-user-id", "work_order": "WO-123"
}
```

The transfer creates a distinct lot preserving ownership, expiration and description.
It never merges batches or transfers reservations. The stock log, balance changes
and receipt commit together. Unknown quantities, fractional pieces, stale balances,
reserved stock and invalid destinations are rejected. `reason` and `correction_of`
are optional audit fields, not instructions to undo a previous transfer automatically.

Application errors use `{"error":{"code":"...","message":"..."}}`. A changed payload
or operation under the same key returns HTTP 409 `payload_conflict`. Reload the
affected records before making a new request after `stale_stock` or `stale_location`.

Migration `Version20261231180000` creates the internal receipt table. Rolling it
back drops deduplication history; do not retry old requests across such a rollback.
Run `php -d xdebug.mode=off bin/phpunit tests/Controller/StagingApiControllerTest.php`
against a migrated test database with the project's standard fixtures.
