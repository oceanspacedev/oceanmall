/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { bundleLines, bundleSpeech, pickedBundleLines } from '@/lib/bundle-helpers';

describe('bundle-helpers: bundleLines', () => {
  it('writes one line per component, quantity first', () => {
    assert.deepEqual(
      bundleLines([
        { name: 'Case Clear', quantity: 1 },
        { name: 'Tempered Glass', quantity: 2 },
      ]),
      ['1 × Case Clear', '2 × Tempered Glass']
    );
  });

  it('shows nothing for a SKU that is no bundle, or a server released before bundles', () => {
    assert.deepEqual(bundleLines(null), []);
    assert.deepEqual(bundleLines(undefined), []);
    assert.deepEqual(bundleLines([]), []);
  });

  it('leaves out a component it cannot write', () => {
    assert.deepEqual(
      bundleLines([
        { name: '  ', quantity: 1 },
        { name: 'Case Clear', quantity: 0 },
        { name: 'Case Clear', quantity: 1.5 },
        { name: ' Tempered Glass ', quantity: 1 },
      ]),
      ['1 × Tempered Glass']
    );
  });
});

describe('bundle-helpers: pickedBundleLines', () => {
  const bundle = [{ name: 'Case Clear', quantity: 1 }];

  it('reads the product itself when it has no variants', () => {
    assert.deepEqual(pickedBundleLines({ bundle_items: bundle }, null), ['1 × Case Clear']);
    assert.deepEqual(pickedBundleLines({ bundle_items: bundle, variants: [] }, null), [
      '1 × Case Clear',
    ]);
    assert.deepEqual(pickedBundleLines({}, null), []);
  });

  it('reads the picked variant only', () => {
    const product = {
      variants: [{ id: 1, bundle_items: bundle }, { id: 2, bundle_items: null }, { id: 3 }],
    };

    assert.deepEqual(pickedBundleLines(product, 1), ['1 × Case Clear']);
    assert.deepEqual(pickedBundleLines(product, 2), []);
    assert.deepEqual(pickedBundleLines(product, 3), []);
    assert.deepEqual(pickedBundleLines(product, null), []);
    assert.deepEqual(pickedBundleLines(product, 99), []);
  });

  it('ignores the product field once the product has variants', () => {
    assert.deepEqual(
      pickedBundleLines({ bundle_items: bundle, variants: [{ id: 1, bundle_items: null }] }, 1),
      []
    );
  });
});

describe('bundle-helpers: bundleSpeech', () => {
  it('reads the lines without the multiplication sign', () => {
    assert.equal(
      bundleSpeech(['1 × Case Clear', '2 × Tempered Glass']),
      'isi per paket: 1 Case Clear, 2 Tempered Glass'
    );
    assert.equal(bundleSpeech([]), '');
  });
});
