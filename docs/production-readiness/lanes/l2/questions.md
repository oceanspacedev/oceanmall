# L2 owner decisions

## Start of the return window

The web order page refuses returns after seven days based on the order's last update. On order 51, a first internal note changed the order timestamp and brought the return button back. The code also permits partially delivered orders to request a return. Choose the authoritative starting event for a completed order and for individual parcels in a partial delivery. Options are the courier delivery timestamp, customer confirmation, or a documented staff exception. A durable event or timestamp is needed for older orders and later edits. [Browser evidence](evidence/return-window.txt)

## COD payout fees

The locally simulated COD sale recorded a gross capture and remittance of Rp289,000. The sandbox booking carries a separate carrier shipping charge, cashback, and COD service fee. A real courier payout and bank deposit were unavailable. Decide how receipt of net cash, provider fees, and shipping deductions should appear in settlement and which statement the finance team will reconcile. [Remittance evidence](evidence/cod-remittance.txt), [Komerce Store Order fields](https://rajaongkir.com/docs/delivery-order-api/Store_order/store_order)

## What settlement means, and whether refunds belong in it

The settlement export (`FinanceReportService::settlementAndCod`) has the columns Bruto, Biaya Gateway and Net Settlement per payment channel. It counts every captured order, cancelled or refunded ones included, and never subtracts a refund: a sale of Rp111,000 refunded in full still shows Rp111,000 net settlement. The margin report does subtract refunds. Nothing in the code or documents says whether settlement is the gateway payout before refunds (what the provider pays out) or the money the store keeps. Options: keep settlement as the gateway payout and label it so, add a Refund column and a net-after-refund total, or both. The PPN export has no refund column either.

## Period of a refund

Every report places a refund in the period of the sale (`paid_at`), not of the refund. A December refund of a November sale therefore changes a November margin and PPN report that may already be exported and filed. Options: report the refund in the period it was made (the November report stays fixed, December shows a negative line), or keep reporting it against the sale and treat exported reports as provisional. Tax treatment of a PPN correction is the deciding fact.

## The customer's other pending payment proofs once one is approved

When staff approve one transfer proof, the order is paid and any other proof the customer uploaded for that order stays pending. Approving one of those later is refused with an error (D-L2-005), so they sit in the proof queue until someone rejects each by hand. Options: close the others automatically with a status such as "superseded" and a note, reject them with a standard reason the customer sees, or keep them pending for staff to review (a second transfer may mean the customer paid twice and is owed a refund).

## Cost of goods of an open order whose return was restocked

A cancelled order now books the cost of the units its own stock rows still hold out, so a restocked return lowers it. An order that stays open (Completed, partly refunded after a return) still books the full item cost even when staff put the returned units back into stock. Options: keep the full cost and treat the refund as the only correction, or book only the units that stayed out for every order, open ones included. [Round 5 note](review-r2-fixes.md)

## Cancelled orders without parcel rows keep their stock out (D-L2-014)

Cancelling a paid order that has no `order_shipments` rows does not put its units back, although nothing shipped. Options: release from the order's own reservation rows (back to the warehouse checkout took them from), or create the parcel row first and release from it (the default warehouse, which may differ). It also needs a one-off look at production: open orders with no `order_shipments` row. [Round 5 note](review-r2-fixes.md)
