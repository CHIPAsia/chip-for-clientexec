# Changelog

## 1.0.1 - 2026-12-25

### Security
- The payment callback now requires a successful per-invoice database lock before crediting; a failed `GET_LOCK` answers `503` with `Retry-After`, and the lock is released in a `finally` block.
- Outbound gateway requests now have connect and total timeouts so a stalled request cannot keep an invoice lock and block the callback.
- Refunds now send the administrator-chosen amount in minor units after checking the purchase's remaining refundable amount, and log a warning if CHIP returns a different amount.
- The callback now calls the base gateway-enabled check before processing.
- The payment return path treats `cleared` and `settled` purchases as paid.

### Fixed
- Refunds of `cleared`, `settled` and partially refunded purchases work again; `pending_refund` responses are recorded as pending with a do-not-retry message instead of rejected.
- A refund response without a `payment` object no longer raises a warning before recording the result: the administrator-requested amount is recorded (and a warning is logged) instead of RM0.00.
- Refund transactions now record the same amount that is accepted, even when CHIP reports a different refunded amount.

## 1.0.0 - 2024-11-02

### Added
- Initial release.
