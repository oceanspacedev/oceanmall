# Lane L3 Open Questions

Unclear business rules encountered during production-readiness testing (code behavior recorded; owner decision needed).

- D-L3-011: Before the customer supplies a shipping country, should the storefront show the untaxed subtotal labelled "belum pajak", or estimate PPN for an identified default jurisdiction? The current cart skips tax without a shipping country. Verify addressed checkout independently; an estimate is not a final tax calculation.
- D-L3-009 rollout: rows that already have `store_two_factor_secret` from before the pending columns are treated as confirmed. The additive migration cannot tell a legacy unconfirmed attempt from a proved factor. No bulk clear or forced re-proof is applied; that choice is still open.
- D-L3-009 rollout: promoting a pending store secret regenerates the current panel session only. It does not revoke other sessions or Sanctum tokens. Token deletion listens for Fortify's `TwoFactorAuthenticationConfirmed`, which this store promotion does not dispatch. Whether store promotion should revoke the same way is still open.
