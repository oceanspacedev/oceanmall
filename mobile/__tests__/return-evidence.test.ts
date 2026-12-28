/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  addEvidencePhotos,
  evidenceSkippedMessage,
  RETURN_EVIDENCE_MAX_BYTES,
  type EvidencePhoto,
} from '@/lib/return-evidence';

const photo = (index: number): EvidencePhoto => ({
  uri: `file:///p${index}.jpg`,
  name: `p${index}.jpg`,
  type: 'image/jpeg',
});

describe('return evidence: picking photos', () => {
  it('keeps what the API accepts, with a usable name and type', () => {
    const { photos, skipped } = addEvidencePhotos(
      [],
      [
        {
          uri: 'file:///a/IMG_0001.jpg',
          fileName: 'IMG_0001.jpg',
          mimeType: 'image/jpeg',
          fileSize: 1000,
        },
        { uri: 'file:///a/shot.PNG', mimeType: null },
        { uri: 'content://media/42', mimeType: 'image/jpg' },
      ]
    );

    assert.deepEqual(photos, [
      { uri: 'file:///a/IMG_0001.jpg', name: 'IMG_0001.jpg', type: 'image/jpeg' },
      { uri: 'file:///a/shot.PNG', name: 'retur-2.png', type: 'image/png' },
      { uri: 'content://media/42', name: 'retur-3.jpg', type: 'image/jpeg' },
    ]);
    assert.deepEqual(skipped, { tooLarge: 0, unsupported: 0, overLimit: 0 });
  });

  it('leaves out HEIC, files over 5 MB and anything past the fifth photo', () => {
    const { photos, skipped } = addEvidencePhotos(
      [photo(1), photo(2), photo(3), photo(4)],
      [
        { uri: 'file:///x.heic', fileName: 'x.heic', mimeType: 'image/heic' },
        { uri: 'file:///big.jpg', mimeType: 'image/jpeg', fileSize: RETURN_EVIDENCE_MAX_BYTES + 1 },
        { uri: 'file:///five.jpg', mimeType: 'image/jpeg', fileSize: RETURN_EVIDENCE_MAX_BYTES },
        { uri: 'file:///six.jpg', mimeType: 'image/jpeg' },
      ]
    );

    assert.equal(photos.length, 5);
    assert.equal(photos[4].uri, 'file:///five.jpg');
    assert.deepEqual(skipped, { tooLarge: 1, unsupported: 1, overLimit: 1 });
    assert.equal(
      evidenceSkippedMessage(skipped),
      'Tidak ditambahkan: 1 foto bukan JPG, PNG, atau WEBP, 1 foto lebih dari 5 MB, 1 foto melebihi batas 5 foto.'
    );
  });

  it('says nothing when every photo was added', () => {
    assert.equal(evidenceSkippedMessage({ tooLarge: 0, unsupported: 0, overLimit: 0 }), null);
  });

  it('names a payment proof without a file name after what it is', () => {
    const { photos } = addEvidencePhotos(
      [],
      [{ uri: 'content://media/7', mimeType: 'image/png' }],
      'bukti-transfer'
    );

    assert.deepEqual(photos, [
      { uri: 'content://media/7', name: 'bukti-transfer-1.png', type: 'image/png' },
    ]);
  });
});
