# Owner decisions

**D-L6-04: may a customer replace a QRISLY QR which the provider can still
accept?** The store currently allows it. The PostgreSQL record for
`ORD-20261211-000109` has one successful Rp115,000 capture, one successful
Rp115,000 refund and a *new* pending Rp115,000 QR. Its provider reference
replaced the original. The scenario did not show a customer paying the
replacement or receiving its instructions (`retry-direct` returned null).

The sandbox account has no QRISLY credential. This was a local provider
substitute, not the QRIS product sold through the separate Payment API.
Keep QRISLY off until the owner chooses the policy: wait for provider-confirmed
expiry before replacement, or support overlapping QRs with explicit accounting
and reconciliation for all references. Adding an order lock only to the
refund form would not retract an already issued QR. No operator setting or
other lane's refund code was changed.
