/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { qrisFileName, qrisMerchantName } from '@/lib/qris';

function tlv(tag: string, value: string): string {
  return `${tag}${String(value.length).padStart(2, '0')}${value}`;
}

// A dynamic QRIS: the merchant account template (26) itself holds a sub-tag "59"-looking value.
const PAYLOAD = [
  tlv('00', '01'),
  tlv('01', '12'),
  tlv('26', tlv('00', 'ID.CO.QRIS.WWW') + tlv('01', '5900000000000001')),
  tlv('52', '5411'),
  tlv('53', '360'),
  tlv('54', '150000'),
  tlv('58', 'ID'),
  tlv('59', 'OCEANMALL STORE '),
  tlv('60', 'JAKARTA'),
  tlv('63', 'ABCD'),
].join('');

describe('qris: merchant name', () => {
  it('reads tag 59 at the top level only', () => {
    assert.equal(qrisMerchantName(PAYLOAD), 'OCEANMALL STORE');
  });

  it('returns null without a name or for a broken payload', () => {
    assert.equal(qrisMerchantName(null), null);
    assert.equal(qrisMerchantName(''), null);
    assert.equal(qrisMerchantName('00020101021226640013ID.CO.KOMERCE.QRIS'), null);
    assert.equal(qrisMerchantName(`${tlv('00', '01')}5920SHORT`), null);
    assert.equal(qrisMerchantName(`${tlv('00', '01')}${tlv('59', '   ')}`), null);
  });
});

describe('qris: file name', () => {
  it('keeps the reference readable and safe', () => {
    assert.equal(qrisFileName('ORD-2026-0001'), 'QRIS-ORD-2026-0001.png');
    assert.equal(qrisFileName('a/b c'), 'QRIS-a-b-c.png');
    assert.equal(qrisFileName(undefined), 'QRIS-OceanMall.png');
  });
});
