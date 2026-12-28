/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { buttonA11y, textOf } from '@/lib/a11y-helpers';

/** A React element as far as `textOf` reads one. */
function el(children?: unknown) {
  return { type: 'x', props: { children } };
}

describe('a11y-helpers: textOf', () => {
  it('reads the text of a button label', () => {
    assert.equal(textOf(el('Beli lagi')), 'Beli lagi');
  });

  it('joins the pieces of one text as written', () => {
    assert.equal(
      textOf(el(['Lihat / Cetak Invoice', ' (INV-12)'])),
      'Lihat / Cetak Invoice (INV-12)'
    );
    assert.equal(textOf(el(['Kirim tautan (', 30, ')'])), 'Kirim tautan (30)');
  });

  it('skips an icon and keeps sibling texts apart', () => {
    assert.equal(textOf([el(), el('Simpan QRIS')]), 'Simpan QRIS');
    assert.equal(textOf([el('Keranjang'), el(3)]), 'Keranjang 3');
  });

  it('collapses the whitespace JSX leaves around a wrapped label', () => {
    assert.equal(textOf(el('\n   Kirim pengajuan retur\n  ')), 'Kirim pengajuan retur');
  });

  it('is empty for nothing to read', () => {
    for (const node of [null, undefined, false, true, '', [], el(), el([null, false])]) {
      assert.equal(textOf(node), '');
    }
  });

  it('keeps a zero', () => {
    assert.equal(textOf(el(0)), '0');
  });
});

describe('a11y-helpers: buttonA11y', () => {
  it('always names busy as a boolean next to a label, on both platforms', () => {
    for (const platform of ['android', 'ios']) {
      const idle = buttonA11y({ label: 'Masuk', busy: false, disabled: false, platform });
      assert.equal(idle.accessibilityLabel, 'Masuk');
      assert.deepEqual(idle.accessibilityState, { disabled: false, busy: false });
      // An absent key is never applied by Android: the earlier "busy" would stay.
      assert.ok(Object.hasOwn(idle.accessibilityState, 'busy'));

      const loading = buttonA11y({ label: 'Masuk', busy: true, disabled: true, platform });
      assert.deepEqual(loading.accessibilityState, { disabled: true, busy: true });
    }
  });

  it('sends Android no busy state for a button without a label', () => {
    const android = buttonA11y({ label: '  ', busy: true, disabled: true, platform: 'android' });
    assert.equal(android.accessibilityLabel, undefined);
    assert.deepEqual(android.accessibilityState, { disabled: true });
    assert.equal(Object.hasOwn(android.accessibilityState, 'busy'), false);

    const ios = buttonA11y({ label: '', busy: true, disabled: true, platform: 'ios' });
    assert.equal(ios.accessibilityLabel, undefined);
    assert.deepEqual(ios.accessibilityState, { disabled: true, busy: true });
  });

  it('keeps the other states the caller passed and overrides busy and disabled', () => {
    const { accessibilityState } = buttonA11y({
      label: 'Pilih',
      busy: false,
      disabled: true,
      state: { selected: true, busy: true, disabled: false },
      platform: 'android',
    });

    assert.deepEqual(accessibilityState, { selected: true, disabled: true, busy: false });
  });

  it('drops a stale busy the caller passed when Android has no label to carry it', () => {
    const { accessibilityState } = buttonA11y({
      label: '',
      busy: true,
      disabled: false,
      state: { busy: true, expanded: false },
      platform: 'android',
    });

    assert.deepEqual(accessibilityState, { expanded: false, disabled: false });
  });
});
