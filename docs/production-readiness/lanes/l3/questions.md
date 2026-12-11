# Lane L3 Open Questions

Unclear business rules encountered during production-readiness testing (code behavior recorded; owner decision needed).

- D-L3-011: Before the customer supplies a shipping country, should the storefront show the untaxed subtotal labelled "belum pajak", or estimate PPN for an identified default jurisdiction? The current cart skips tax without a shipping country. Verify addressed checkout independently; an estimate is not a final tax calculation.
