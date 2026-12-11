# L2 owner decisions

## Start of the return window

The web order page refuses returns after seven days based on the order's last update. On order 51, a first internal note changed the order timestamp and brought the return button back. The code also permits partially delivered orders to request a return. Choose the authoritative starting event for a completed order and for individual parcels in a partial delivery. Options are the courier delivery timestamp, customer confirmation, or a documented staff exception. A durable event or timestamp is needed for older orders and later edits. [Browser evidence](evidence/return-window.txt)

## COD payout fees

The locally simulated COD sale recorded a gross capture and remittance of Rp289,000. The sandbox booking carries a separate carrier shipping charge, cashback, and COD service fee. A real courier payout and bank deposit were unavailable. Decide how receipt of net cash, provider fees, and shipping deductions should appear in settlement and which statement the finance team will reconcile. [Remittance evidence](evidence/cod-remittance.txt), [Komerce Store Order fields](https://rajaongkir.com/docs/delivery-order-api/Store_order/store_order)
