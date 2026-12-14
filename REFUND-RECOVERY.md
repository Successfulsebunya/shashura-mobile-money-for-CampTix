# Refund recovery

(Payment lookup for the timeout sweep is documented in the plugin readme changelog, 1.0.6.)

## Gateway contract used for retries

`POST /refund` is treated as a **proven rejection (nothing moved)** only when BOTH the error code and the HTTP status match this table. Each was verified against the gateway source (`api/v1/refund.php`, `gw_process_refund()`): they are returned before any money moves, or after the only write (the `refunded_amount` compare-and-set) was undone.

| Code | HTTP |
| --- | --- |
| MISSING_IDENTIFIER, INVALID_INPUT, INVALID_AMOUNT, INVALID_TRANSACTION | 400 |
| NOT_FOUND | 404 |
| ALREADY_REFUNDED, REFUND_CONFLICT | 409 |
| INSUFFICIENT_FUNDS | 402 |
| WALLET_FROZEN | 403 |

Everything else is **ambiguous** and keeps the hold: timeouts, transport errors, HTTP 5xx, 401/403/429 from the router, unreadable bodies, unknown codes, a known code with another status, and a 2xx without a reversal reference. Not every 4xx is safe.

Retries are made safe by an idempotency key. The plugin sends the hold's operation id as `idempotency_key` on `POST /refund`. The gateway runs a keyed refund under a per-collection lock and returns the ORIGINAL refund (`data.replayed: true`) for a repeated key, so repeating after a timeout can never reverse twice. If the first attempt reversed the ledger but died before creating the payout, the replay creates the payout once. `GET /refund/{refund_ref|idempotency_key}` reports the reversal and the live payout state; `404 NOT_FOUND` means no reversal exists. `REFUND_BUSY` and `IDEMPOTENCY_KEY_REUSED` (409) are NOT proof of anything: the busy one may be our own earlier attempt.

Automatic resolution: an unknown outcome is repeated once with the same key straight away. Held refunds are re-checked hourly (WP-Cron) and from the recovery box ("Check the gateway now"), which finishes a delivered refund, and re-sends an unknown one with the same key only when the gateway has no reversal for it. Principal-only refunds are a Shashura decision: the processing fee is kept.

## Outcomes

| Outcome | Meaning | Hold |
| --- | --- | --- |
| refunded | reversal done, payout `TS` | released |
| rejected | proven rejection | released, reason kept (CampTix log, shown to managers, recovery box) so a corrected refund can be sent |
| reversed_unconfirmed | reversal done, payout pending/failed/unknown | kept; the reversal is never repeated |
| ambiguous | unknown whether anything moved | kept |

## Per-ticket partial refunds

Before the gateway is contacted, the hold stores an operation id, the transaction id, the affected attendee IDs, the exact per-ticket split and the amount. When a verified `transaction.refunded` webhook reports payout `TS`, the plugin applies CampTix's own per-ticket accounting to exactly those tickets, under the order lock. Identity is the gateway `refund.refund_ref`, never the amount. Applied references are remembered, so a replay can never apply twice, even if a newer refund of the same amount is waiting. A failed or unknown payout leaves the tickets active and the hold in place; if the payout is retried at the gateway and later delivers, the same webhook path finishes the refund.

## Admin recovery

The first ticket of an order with an unreconciled refund shows a "Shashura refund recovery" box (administrators only, nonce protected, order lock held):

- **Mark refund completed**: after confirming in the gateway dashboard that the reversal happened AND the payout was delivered. Applies the stored tickets once.
- **Check the gateway now**: asks the gateway, finishes a delivered refund, never reverses twice.
- **Release hold**: only when no reversal reference is known and the request is not still running. Use it after confirming in the gateway that NO reversal exists.

If a reversal reference is known the hold can never be released, only completed. If the payout failed, retry ONLY the payout in the gateway dashboard; do not click refund again.
