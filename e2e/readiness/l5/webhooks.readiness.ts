import { expect, test } from '@playwright/test';
import { apiClient, Evidence, makeFixtures, php, signKomerce } from './support';
import type { Fixtures } from './support';

/**
 * L5-15 .. L5-19: every route under /webhooks without a signature, with a wrong
 * one, with a replayed body, and with a valid signature for an order Komerce
 * never marked paid. Signed requests use this checkout's KOMERCE_WEBHOOK_SECRET
 * (a signed replay, not a provider callback).
 */
let fx: Fixtures;
const ev = new Evidence('webhooks');

test.beforeAll(() => {
    fx = makeFixtures();
    ev.setContext(`fixtures run ${fx.run}: order A ${fx.a.order.number} payment ${fx.a.order.payment_reference} shipment #${fx.a.order.shipment_id}`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

function orderState(id: number): string {
    return php(`$o = Shopper\\Core\\Models\\Order::find(${id}); echo $o->status->value.'/'.$o->payment_status->value;`);
}

test('L5-15 Komerce payment webhook: unsigned, wrong, mismatched and signed-but-unpaid callbacks change nothing', async () => {
    const hook = await apiClient();
    const A = fx.a.order;
    const body = JSON.stringify({ payment_id: A.payment_reference, order_id: A.number, status: 'PAID', amount: 871700 });
    const before = orderState(A.id);

    const unsigned = await ev.record('L5-15 POST /webhooks/komerce/payment (no X-Callback-Api-Key)', await hook.post('/webhooks/komerce/payment', {
        data: body,
        headers: { 'Content-Type': 'application/json' },
    }));
    expect.soft(unsigned.status()).toBe(401);

    const wrong = await ev.record('L5-15 POST /webhooks/komerce/payment (wrong key)', await hook.post('/webhooks/komerce/payment', {
        data: body,
        headers: { 'Content-Type': 'application/json', 'X-Callback-Api-Key': 'f'.repeat(64) },
    }));
    expect.soft(wrong.status()).toBe(401);

    // A signature made for another body.
    const other = JSON.stringify({ payment_id: 'SOMETHING-ELSE', status: 'PENDING' });
    const mismatched = await ev.record('L5-15 POST /webhooks/komerce/payment (signature of another body)', await hook.post('/webhooks/komerce/payment', {
        data: body,
        headers: { 'Content-Type': 'application/json', 'X-Callback-Api-Key': signKomerce(other) },
    }));
    expect.soft(mismatched.status()).toBe(401);

    // Correctly signed PAID for a payment Komerce never captured: read back, refused.
    const signature = signKomerce(body);

    for (const attempt of ['first', 'replayed']) {
        const res = await ev.record(`L5-15 POST /webhooks/komerce/payment (valid signature, ${attempt})`, await hook.post('/webhooks/komerce/payment', {
            data: body,
            headers: { 'Content-Type': 'application/json', 'X-Callback-Api-Key': signature },
        }));
        expect.soft(res.status(), 'not acknowledged as paid').not.toBe(200);
    }

    // Signed PAID naming a payment id no order holds.
    const unknown = JSON.stringify({ payment_id: `L5-UNKNOWN-${fx.run}`, status: 'PAID' });
    const stray = await ev.record('L5-15 POST /webhooks/komerce/payment (valid signature, unknown payment)', await hook.post('/webhooks/komerce/payment', {
        data: unknown,
        headers: { 'Content-Type': 'application/json', 'X-Callback-Api-Key': signKomerce(unknown) },
    }));
    expect.soft([200, 503]).toContain(stray.status());

    const after = orderState(A.id);
    ev.note(`L5-15 order A state before ${before}, after ${after}`);
    expect(after).toBe(before);
});

test('L5-16 QRISLY webhook (unsigned by contract): a PAID claim is verified with Komerce, never trusted', async () => {
    const hook = await apiClient();
    const A = fx.a.order;
    const before = orderState(A.id);

    for (const attempt of ['first', 'replayed']) {
        const res = await ev.record(`L5-16 POST /webhooks/komerce/qrisly payment.success (${attempt})`, await hook.post('/webhooks/komerce/qrisly', {
            data: { event: 'payment.success', data: { history_id: A.qris_reference, status: 'paid', amount: 871700 } },
        }));
        expect.soft([200, 503]).toContain(res.status());
    }

    const after = orderState(A.id);
    ev.note(`L5-16 order A state before ${before}, after ${after}`);
    expect(after).toBe(before);
});

test('L5-17 Delivery webhook (unsigned by contract): a claimed status is not applied and does not spend the Shipping Cost quota', async () => {
    const hook = await apiClient();
    const A = fx.a.order;
    const awb = php(`echo App\\Models\\OrderShipment::find(${A.shipment_id})->awb;`);
    const counter = () => Number(php("echo app(App\\Integrations\\Komerce\\Support\\KomerceCapabilities::class)->requestsToday('shipping_cost');"));
    const before = counter();
    const statusBefore = php(`echo App\\Models\\OrderShipment::find(${A.shipment_id})->status;`);

    for (const attempt of ['first', 'second']) {
        await ev.record(`L5-17 POST /webhooks/komerce/delivery {cnote: A's AWB, status: Diterima} (${attempt})`, await hook.post('/webhooks/komerce/delivery', {
            data: { order_no: `FORGED-${fx.run}`, cnote: awb, status: 'Diterima' },
        }));
    }

    const after = counter();
    const statusAfter = php(`echo App\\Models\\OrderShipment::find(${A.shipment_id})->status;`);
    ev.note(`L5-17 shipment #${A.shipment_id} status ${statusBefore} -> ${statusAfter}; Shipping Cost requests today ${before} -> ${after}`);
    expect.soft(statusAfter, 'a forged "delivered" is not applied').toBe(statusBefore);
    expect.soft(after - before, 'an unsigned request spends no Shipping Cost quota').toBe(0);
});

test('L5-18 dormant providers (no key or switched off) acknowledge and process nothing', async () => {
    const hook = await apiClient();
    const A = fx.a.order;
    const before = orderState(A.id);
    const probes: Array<[string, Record<string, unknown>, number[]]> = [
        ['/webhooks/xendit/invoice', { external_id: A.number, status: 'PAID', paid_amount: 871700 }, [200]],
        ['/webhooks/midtrans/notification', { order_id: A.number, transaction_status: 'settlement', status_code: '200', gross_amount: '871700.00', signature_key: 'x' }, [200]],
        ['/webhooks/biteship', { event: 'order.status', order_id: 'x', status: 'delivered' }, [200]],
        ['/webhooks/kiriminaja', { method: 'processed_packages', data: [{ awb: 'x', order_id: A.number }] }, [200]],
        ['/webhooks/stripe', { type: 'payment_intent.succeeded', data: { object: { metadata: { order_number: A.number } } } }, [404]],
    ];

    for (const [url, data, expected] of probes) {
        const res = await ev.record(`L5-18 POST ${url} (unsigned)`, await hook.post(url, { data }));
        expect.soft(expected, url).toContain(res.status());
        expect.soft(await res.text(), url).toContain('disabled');
    }

    const after = orderState(A.id);
    ev.note(`L5-18 order A state before ${before}, after ${after}`);
    expect(after).toBe(before);
});
