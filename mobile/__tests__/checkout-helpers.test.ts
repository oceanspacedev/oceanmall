/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  PIN_POINT_REGEX,
  cartNotice,
  courierLabel,
  courierSelection,
  deliveryReview,
  destinationResultScrollTarget,
  allSelectedRatesSupportCod,
  SHOWN_CART_READ,
  buyNowBody,
  buyNowRefusalReloadsCart,
  etaLabel,
  findPlacedOrderWith,
  lineShortage,
  isCodPaymentMethod,
  matchPlacedOrder,
  orderRefused,
  paymentDisabledReason,
  paymentLimitNote,
  paymentSelectionAfter,
  placeOrderBody,
  rateCodBadge,
  rateCodStatus,
  rateSupportsCod,
  resolveDestinationSearchError,
  resolveEmptyShippingHint,
  shippingOptionBody,
  withShownCart,
} from '@/lib/checkout-helpers';
import {
  ApiError,
  type OrderSummary,
  type PaymentMethodOption,
  type ShippingRate,
} from '@/lib/api';
import { TimeoutError } from '@/lib/network';

describe('checkout-helpers: empty shipping rates & hints', () => {
  it('prioritizes shipping_rates_hint over generic fallback across failure reasons', () => {
    const quotaHint =
      'Batas cek ongkir harian toko ini sudah tercapai. Silakan coba lagi setelah 27 Nov 2026 00:00 WIB atau hubungi kami untuk menyelesaikan pesanan.';
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: true,
        searchEnabled: true,
        shippingRatesHint: quotaHint,
      }),
      quotaHint
    );

    const noAllocationHint =
      'Stok produk di keranjang tidak dapat dipenuhi oleh lokasi gudang toko saat ini.';
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: true,
        searchEnabled: false,
        shippingRatesHint: noAllocationHint,
      }),
      noAllocationHint
    );

    const noDestHint =
      'Kecamatan tujuan pengiriman belum dipilih. Silakan kembali ke langkah Alamat dan pilih kecamatan dari hasil pencarian otomatis.';
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: true,
        searchEnabled: true,
        shippingRatesHint: noDestHint,
      }),
      noDestHint
    );
  });

  it('falls back cleanly when shipping_rates_hint is absent or whitespace', () => {
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: false,
        searchEnabled: true,
        shippingRatesHint: null,
      }),
      'Isi alamat dulu untuk melihat pilihan kurir dan ongkir.'
    );
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: true,
        searchEnabled: true,
        shippingRatesHint: '   ',
      }),
      'Ongkir belum tersedia untuk alamat ini. Coba kecamatan lain.'
    );
    assert.equal(
      resolveEmptyShippingHint({
        addressPresent: true,
        searchEnabled: false,
        shippingRatesHint: null,
      }),
      'Ongkir belum tersedia untuk alamat ini. Periksa kembali alamat pengirimanmu.'
    );
  });
});

describe('checkout-helpers: COD rate indicators & multi-package intersection', () => {
  const rate = (overrides: Partial<ShippingRate>): ShippingRate => ({
    service_code: 'REG',
    service_name: 'Reguler',
    amount: 15000,
    ...overrides,
  });

  it('detects COD support status across all provider flags', () => {
    assert.equal(rateCodStatus(rate({ is_cod: true })), true);
    assert.equal(rateCodStatus(rate({ is_cod: false })), false);
    assert.equal(rateCodStatus(rate({ is_cod: true, kiriminaja_cod: false })), false);
    assert.equal(rateCodStatus(rate({ available_for_cash_on_delivery: false })), false);
    assert.equal(rateCodStatus(rate({})), null);
    assert.equal(rateSupportsCod(rate({})), true);
    assert.equal(rateSupportsCod(rate({ is_cod: false })), false);
  });

  it('shows a courier COD badge only while the store sells COD', () => {
    const cod = { slug: 'cod', payment_type: 'cod' };
    const transfer = { slug: 'bca-va', payment_type: 'va' };

    assert.equal(rateCodBadge(rate({ is_cod: true }), [transfer, cod]), true);
    assert.equal(rateCodBadge(rate({ is_cod: false }), [cod]), false);
    assert.equal(rateCodBadge(rate({}), [cod]), null);
    // Prepaid only: what the courier could collect is not the shopper's choice.
    assert.equal(rateCodBadge(rate({ is_cod: true }), [transfer]), null);
    assert.equal(rateCodBadge(rate({ is_cod: false }), [transfer]), null);
    assert.equal(rateCodBadge(rate({ is_cod: true }), []), null);
    assert.equal(rateCodBadge(rate({ is_cod: true }), undefined), null);
  });

  it('evaluates COD support for single-package and split-shipment selections', () => {
    const jneReg = rate({ service_code: 'JNE-REG', is_cod: true });
    const jneYes = rate({ service_code: 'JNE-YES', is_cod: false });

    assert.equal(
      allSelectedRatesSupportCod({
        isSplitShipment: false,
        allocation: [],
        shippingRates: [jneReg, jneYes],
        selectedRate: 'JNE-REG',
        selectedRatesByShipment: {},
      }),
      true
    );
    assert.equal(
      allSelectedRatesSupportCod({
        isSplitShipment: false,
        allocation: [],
        shippingRates: [jneReg, jneYes],
        selectedRate: 'JNE-YES',
        selectedRatesByShipment: {},
      }),
      false
    );

    assert.equal(
      allSelectedRatesSupportCod({
        isSplitShipment: true,
        allocation: [{ inventory_id: 1 }, { inventory_id: 2 }],
        shippingRates: [],
        selectedRate: null,
        shippingRatesByShipment: {
          '1': [rate({ service_code: 'REG', is_cod: true })],
          '2': [rate({ service_code: 'REG', is_cod: false })],
        },
        selectedRatesByShipment: { '1': 'REG', '2': 'REG' },
      }),
      false
    );

    assert.equal(
      allSelectedRatesSupportCod({
        isSplitShipment: true,
        allocation: [{ inventory_id: 1 }, { inventory_id: 2 }],
        shippingRates: [],
        selectedRate: null,
        shippingRatesByShipment: {
          '1': [rate({ service_code: 'REG', is_cod: true })],
          '2': [rate({ service_code: 'ECO', is_cod: true })],
        },
        selectedRatesByShipment: { '1': 'REG', '2': 'ECO' },
      }),
      true
    );
  });
});

describe('checkout-helpers: payment limits & COD guard', () => {
  const codMethod: PaymentMethodOption = {
    id: 1,
    title: 'Bayar di Tempat (COD)',
    slug: 'cod',
    driver: 'manual',
    payment_type: 'cod',
  };
  const qrisMethod: PaymentMethodOption = {
    id: 2,
    title: 'QRIS',
    slug: 'qris',
    driver: 'komerce',
    payment_type: 'qris',
    min_amount: 1000,
    max_amount: 100_000_000,
  };

  it('enforces min/max bounds including QRIS 1k..100M limits', () => {
    assert.equal(paymentLimitNote(qrisMethod, 500, 'IDR'), 'Minimal Rp1.000 untuk metode ini.');
    assert.equal(
      paymentLimitNote(qrisMethod, 150_000_000, 'IDR'),
      'Maksimal Rp100.000.000 untuk metode ini.'
    );
    assert.equal(paymentLimitNote(qrisMethod, 50_000, 'IDR'), null);
  });

  it('disables COD payment method when selected rates do not support COD', () => {
    assert.equal(isCodPaymentMethod(codMethod), true);
    assert.equal(isCodPaymentMethod(qrisMethod), false);

    assert.equal(
      paymentDisabledReason(codMethod, { amount: 50_000, currency: 'IDR', ratesSupportCod: false }),
      'Kurir yang dipilih tidak mendukung Cash on Delivery (COD).'
    );
    assert.equal(
      paymentDisabledReason(codMethod, { amount: 50_000, currency: 'IDR', ratesSupportCod: true }),
      null
    );
  });
});

describe('checkout-helpers: COD timeout order recovery & misc', () => {
  it('queries /orders without ?status=unpaid so COD orders are recovered', async () => {
    const requestedPaths: string[] = [];
    const submittedAt = Date.parse('2026-11-26T08:00:00Z');

    const result = await findPlacedOrderWith(async <T>(path: string): Promise<T> => {
      requestedPaths.push(path);
      if (path === '/cart') {
        return {
          data: {
            id: 1,
            currency: 'IDR',
            lines: [],
            totals: { subtotal: 0, discount: 0, tax: 0, total: 0 },
          },
        } as T;
      }
      if (path === '/orders') {
        return {
          data: [
            {
              id: 42,
              number: 'ORD-COD-999',
              status: 'processing',
              payment_status: 'unpaid',
              amount: 120000,
              created_at: '2026-11-26T08:00:05Z',
              payment_driver: 'manual',
            },
          ],
        } as T;
      }
      throw new Error(`Unexpected path: ${path}`);
    }, submittedAt);

    assert.deepEqual(requestedPaths, ['/cart', '/orders']);
    assert.equal(requestedPaths.includes('/orders?status=unpaid'), false);
    assert.deepEqual(result, { state: 'placed', number: 'ORD-COD-999' });
  });

  it('returns none when cart still has lines and ignores cancelled/stale orders', async () => {
    const submittedAt = Date.parse('2026-11-26T08:00:00Z');
    const orders: OrderSummary[] = [
      {
        id: 1,
        number: 'ORD-CANCELLED',
        status: 'cancelled',
        payment_status: 'voided',
        amount: 50000,
        created_at: '2026-11-26T08:00:02Z',
      },
      {
        id: 2,
        number: 'ORD-STALE',
        status: 'pending',
        payment_status: 'unpaid',
        amount: 50000,
        created_at: '2026-11-26T07:55:00Z',
      },
    ];

    assert.equal(matchPlacedOrder(orders, submittedAt), null);

    const nonEmptyCartResult = await findPlacedOrderWith(async <T>(path: string): Promise<T> => {
      if (path === '/cart') {
        return {
          data: {
            id: 1,
            currency: 'IDR',
            lines: [{ id: 10, quantity: 1, unit_price: 10000, name: 'Test', purchasable_id: 5 }],
            totals: { subtotal: 10000, discount: 0, tax: 0, total: 10000 },
          },
        } as T;
      }
      throw new Error('Should not query /orders when cart still has items');
    }, submittedAt);
    assert.deepEqual(nonEmptyCartResult, { state: 'none' });

    const errorResult = await findPlacedOrderWith(async () => {
      throw new Error('Network down');
    }, submittedAt);
    assert.deepEqual(errorResult, { state: 'unknown' });
  });

  it('validates pin_point coordinates, etaLabel, and destination error helper', () => {
    assert.equal(PIN_POINT_REGEX.test('-6.200000,106.816666'), true);
    assert.equal(PIN_POINT_REGEX.test(' -6.2 , 106.8 '), true);
    assert.equal(PIN_POINT_REGEX.test('jakarta'), false);
    assert.equal(destinationResultScrollTarget(320), 256);
    assert.equal(destinationResultScrollTarget(32), 0);
    assert.equal(destinationResultScrollTarget(-10), 0);
    assert.equal(etaLabel('2-3'), 'Estimasi 2-3 hari');
    assert.equal(etaLabel('1-2 hari'), 'Estimasi 1-2 hari');
    assert.equal(etaLabel(null), 'Estimasi belum tersedia');
    assert.equal(
      resolveDestinationSearchError(new Error('boom'), (_err, fallback) => fallback ?? ''),
      'Pencarian kecamatan sedang gangguan. Coba lagi beberapa menit.'
    );
  });
});

describe('checkout-helpers: refused order', () => {
  it('reloads checkout only when the server refused the order', () => {
    const changed = 'Harga di keranjangmu berubah. Total pesananmu sekarang Rp165.000.';
    assert.equal(orderRefused(new ApiError(changed, 422, { message: changed })), true);
    assert.equal(orderRefused(new ApiError('Checkout sedang diproses.', 409, {})), false);
    assert.equal(orderRefused(new TimeoutError()), false);
    assert.equal(orderRefused(null), false);
  });
});

describe('checkout-helpers: a cart line the stock no longer covers', () => {
  it('says what is left, or that nothing is', () => {
    assert.equal(lineShortage({ stock_left: 2 }), 'Stok tinggal 2');
    assert.equal(lineShortage({ stock_left: 0 }), 'Stok habis');
  });

  it('says nothing when the stock covers the line or the API predates the figure', () => {
    assert.equal(lineShortage({ stock_left: null }), null);
    assert.equal(lineShortage({}), null);
  });
});

describe('checkout-helpers: cart notices', () => {
  const cart = {
    id: 1,
    currency: 'IDR',
    lines: [],
    totals: { subtotal: 0, discount: 0, tax: 0, total: 0 },
  };

  it('says what the server changed in the cart, in one message', () => {
    assert.equal(
      cartNotice({
        ...cart,
        notices: [
          'Harga Kabel Data berubah menjadi Rp90.000.',
          'Kode promo PROMOHILANG sudah tidak berlaku dan dilepas dari keranjangmu.',
        ],
      }),
      'Harga Kabel Data berubah menjadi Rp90.000. Kode promo PROMOHILANG sudah tidak berlaku dan dilepas dari keranjangmu.'
    );
  });

  it('says nothing when nothing changed or the API predates notices', () => {
    assert.equal(cartNotice({ ...cart, notices: [] }), null);
    assert.equal(cartNotice(cart), null);
    assert.equal(cartNotice(null), null);
  });
});

describe('checkout-helpers: place order body', () => {
  it('sends back the checkout the screen shows', () => {
    assert.deepEqual(placeOrderBody(7, 112000, '41:6'), {
      payment_method_id: 7,
      expected_total: 112000,
      checkout_revision: '41:6',
    });
  });

  it('sends no revision when the API predates it', () => {
    assert.deepEqual(placeOrderBody(7, 112000, undefined), {
      payment_method_id: 7,
      expected_total: 112000,
    });
    assert.deepEqual(placeOrderBody(7, 112000, null), {
      payment_method_id: 7,
      expected_total: 112000,
    });
  });
});

describe('checkout-helpers: the cart a cart-wide write names', () => {
  it('names the cart the screen shows', () => {
    assert.deepEqual(withShownCart({ address_id: 3 }, { id: 41 }), { address_id: 3, cart_id: 41 });
    assert.deepEqual(withShownCart({}, { id: 41 }), { cart_id: 41 });
  });

  it('names no cart (null) when the screen shows an empty cart without id', () => {
    assert.deepEqual(withShownCart({}, { id: null }), { cart_id: null });
  });

  it('names no cart (null) before the cart was read: never the legacy write without a cart', () => {
    // After an order the app forgets its cart (null) until it reads the next one. A write sent
    // meanwhile says "I showed no cart", so the server never empties or re-addresses a cart the
    // website filled since.
    assert.deepEqual(withShownCart({ address_id: 3 }, null), { address_id: 3, cart_id: null });
    assert.deepEqual(withShownCart({ address_id: 3 }, undefined), { address_id: 3, cart_id: null });
    assert.deepEqual(withShownCart({}, null), { cart_id: null });
  });

  it('names the shown cart on a coupon apply and removal', () => {
    assert.deepEqual(withShownCart({ code: 'HEMAT10' }, { id: 41 }), {
      code: 'HEMAT10',
      cart_id: 41,
    });
    assert.deepEqual(withShownCart({}, { id: 41 }), { cart_id: 41 });
  });
});

describe('checkout-helpers: after a refused buy now', () => {
  it('reloads the cart when it changed since the screen showed it (409)', () => {
    assert.equal(buyNowRefusalReloadsCart(new ApiError('Keranjangmu berubah.', 409, {})), true);
  });

  it('keeps the cart shown after a stock or price refusal (422): nothing changed', () => {
    assert.equal(buyNowRefusalReloadsCart(new ApiError('Stok tidak mencukupi.', 422, {})), false);
    assert.equal(
      buyNowRefusalReloadsCart(new ApiError('Harga produk belum tersedia.', 422, {})),
      false
    );
  });

  it('does not reload after a failure that says nothing about the cart', () => {
    assert.equal(buyNowRefusalReloadsCart(new ApiError('Server error', 500, {})), false);
    assert.equal(buyNowRefusalReloadsCart(new Error('Network request failed')), false);
    assert.equal(buyNowRefusalReloadsCart(null), false);
  });

  it('reloads with a read that neither merges the guest cart nor creates a cart', () => {
    assert.equal(SHOWN_CART_READ, '/cart?read_only=1');
  });
});

describe('checkout-helpers: buy now', () => {
  it('replaces the shown cart with the product and quantity', () => {
    assert.deepEqual(buyNowBody({ productId: 5, variantId: 9, quantity: 2 }, { id: 41 }), {
      product_id: 5,
      variant_id: 9,
      quantity: 2,
      cart_id: 41,
    });
  });

  it('sends no variant for a product without variants', () => {
    assert.deepEqual(buyNowBody({ productId: 5, variantId: null, quantity: 1 }, { id: 41 }), {
      product_id: 5,
      quantity: 1,
      cart_id: 41,
    });
  });

  it('sends the content revision of the cart the screen shows', () => {
    // An empty cart with an id has a revision too: lines another device added since are kept.
    assert.deepEqual(buyNowBody({ productId: 5, quantity: 1 }, { id: 41, revision: 'e3b0c442' }), {
      product_id: 5,
      quantity: 1,
      cart_id: 41,
      cart_revision: 'e3b0c442',
    });
  });

  it('sends no revision for a cart read from an API that predates it', () => {
    assert.deepEqual(buyNowBody({ productId: 5, quantity: 1 }, { id: 41, revision: null }), {
      product_id: 5,
      quantity: 1,
      cart_id: 41,
    });
    assert.deepEqual(buyNowBody({ productId: 5, quantity: 1 }, { id: 41 }), {
      product_id: 5,
      quantity: 1,
      cart_id: 41,
    });
  });

  it('says it showed no cart (null) when the screen has not read one', () => {
    assert.deepEqual(buyNowBody({ productId: 5, quantity: 1 }, null), {
      product_id: 5,
      quantity: 1,
      cart_id: null,
    });
    assert.deepEqual(buyNowBody({ productId: 5, quantity: 1 }, { id: null }), {
      product_id: 5,
      quantity: 1,
      cart_id: null,
    });
  });
});

describe('checkout-helpers: the courier the screen shows', () => {
  it('shows the courier the answer stored, not the one the tap asked for', () => {
    // The app asked for option 1; a pick from another device landed in between and the answer
    // holds option 2 at a newer revision: the radio shows 2, the revision the order sends is 2's.
    const answer = {
      shipping_option: { service_code: 2, service_name: 'Kilat', amount: 15000 },
      shipping_options_by_shipment: {},
      checkout_revision: '41:3',
    };
    assert.deepEqual(courierSelection(answer), { rate: '2', byShipment: {} });
  });

  it('shows no courier when the answer stored none', () => {
    assert.deepEqual(courierSelection({ shipping_option: null }), { rate: null, byShipment: {} });
  });

  it('shows each package courier the answer stored', () => {
    assert.deepEqual(
      courierSelection({
        shipping_option: { service_code: 'split-shipment' },
        shipping_options_by_shipment: { '3': 'jne:REG', '4': null, '5': '' },
      }),
      { rate: 'split-shipment', byShipment: { '3': 'jne:REG' } }
    );
  });
});

describe('checkout-helpers: courier pick body', () => {
  it('names the checkout the screen offered the courier on', () => {
    assert.deepEqual(shippingOptionBody({ service_code: 'jne:REG' }, '41:2'), {
      service_code: 'jne:REG',
      checkout_revision: '41:2',
    });
    assert.deepEqual(shippingOptionBody({ rates: { '3': 'jne:REG' } }, '41:2'), {
      rates: { '3': 'jne:REG' },
      checkout_revision: '41:2',
    });
  });

  it('names none when the API predates the revision', () => {
    assert.deepEqual(shippingOptionBody({ service_code: 7 }, undefined), { service_code: 7 });
    assert.deepEqual(shippingOptionBody({ service_code: 7 }, null), { service_code: 7 });
  });
});

describe('checkout-helpers: the payment method the screen shows', () => {
  const methods = [{ id: 7 }, { id: 9 }] as PaymentMethodOption[];

  it('keeps the buyer pick while the checkout and the server method are unchanged', () => {
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: null },
        { checkout_revision: '41:3', payment: null, payment_methods: methods }
      ),
      7
    );
    // Tapped another method after the server remembered one: the tap stays.
    assert.equal(
      paymentSelectionAfter(
        { methodId: 9, revision: '41:3', serverMethodId: 7 },
        {
          checkout_revision: '41:3',
          payment: { id: 7 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      9
    );
  });

  it('follows a method the server changed for the same version', () => {
    // An order refused on another device remembered method 9 without changing the delivery.
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: 7 },
        {
          checkout_revision: '41:3',
          payment: { id: 9 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      9
    );
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: null },
        {
          checkout_revision: '41:3',
          payment: { id: 9 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      9
    );
  });

  it('clears the pick once the server cleared its method for the same version', () => {
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: 7 },
        { checkout_revision: '41:3', payment: null, payment_methods: methods }
      ),
      null
    );
  });

  it('clears a pick made for a checkout the server since changed', () => {
    // The website saved another address: the reloaded checkout is a new version with no method.
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: null },
        { checkout_revision: '41:4', payment: null, payment_methods: methods }
      ),
      null
    );
  });

  it('shows the method the server kept for the new version, if the screen still offers it', () => {
    assert.equal(
      paymentSelectionAfter(
        { methodId: null, revision: null, serverMethodId: null },
        {
          checkout_revision: '41:4',
          payment: { id: 9 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      9
    );
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: null },
        {
          checkout_revision: '41:4',
          payment: { id: 11 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      null
    );
    // Same version, but the server's method is no longer offered.
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: '41:3', serverMethodId: 7 },
        {
          checkout_revision: '41:3',
          payment: { id: 11 } as PaymentMethodOption,
          payment_methods: methods,
        }
      ),
      null
    );
  });

  it('keeps the pick when the API predates the revision', () => {
    assert.equal(
      paymentSelectionAfter(
        { methodId: 7, revision: undefined, serverMethodId: null },
        { payment_methods: methods }
      ),
      7
    );
  });
});

describe('checkout-helpers: delivery review next to the order button', () => {
  it('shows the receiver, street, region and courier the checkout stores', () => {
    assert.deepEqual(
      deliveryReview({
        shipping_address: {
          first_name: 'Budi',
          last_name: 'Santoso',
          phone_number: '081234567890',
          street_address: 'Jl. Baru No. 2',
          street_address_plus: 'Blok C',
          city: 'Jakarta Pusat',
          state: 'DKI Jakarta',
          postal_code: '10110',
        },
        shipping_option: {
          service_code: 'jne:REG',
          service_name: 'REG',
          carrier_name: 'JNE',
          amount: 12000,
        },
      }),
      {
        receiver: 'Budi Santoso',
        phone: '081234567890',
        street: 'Jl. Baru No. 2, Blok C',
        region: 'Jakarta Pusat, DKI Jakarta 10110',
        courier: 'JNE - REG',
      }
    );
  });

  it('names each package courier of a split shipment', () => {
    const review = deliveryReview({
      shipping_address: {
        first_name: 'Budi',
        last_name: '',
        street_address: 'Jl. Baru No. 2',
        city: 'Bandung',
      },
      shipping_option: { service_code: 'split-shipment', service_name: 'Split shipment' },
      shipping_options_by_shipment: { '3': 'jne:REG', '4': 'sicepat:BEST' },
      shipping_rates_by_shipment: {
        '3': [
          { service_code: 'jne:REG', service_name: 'REG', carrier_name: 'JNE', amount: 1 },
        ] as ShippingRate[],
        '4': [
          {
            service_code: 'sicepat:BEST',
            service_name: 'SiCepat BEST',
            carrier_name: 'SiCepat',
            amount: 1,
          },
        ] as ShippingRate[],
      },
    });
    assert.equal(review?.receiver, 'Budi');
    assert.equal(review?.phone, null);
    assert.equal(review?.region, 'Bandung');
    assert.equal(review?.courier, 'JNE - REG + SiCepat BEST');
  });

  it('shows nothing before an address is stored', () => {
    assert.equal(deliveryReview({ shipping_address: null, shipping_option: null }), null);
  });
});

describe('courierLabel', () => {
  it('names the courier as the web checkout does', () => {
    assert.equal(
      courierLabel({ carrier_name: 'J&T Express', service_name: 'EZ' }),
      'J&T Express - EZ'
    );
    assert.equal(courierLabel({ carrier_name: 'SPX', service_name: 'SPXSTD' }), 'SPX - SPXSTD');
    assert.equal(
      courierLabel({ carrier_name: 'SiCepat', service_name: 'SiCepat REG' }),
      'SiCepat REG'
    );
    assert.equal(courierLabel(null), null);
  });
});
