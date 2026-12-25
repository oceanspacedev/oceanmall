/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { uploadPart } from '@/lib/upload-helpers';
// The encoder expo/fetch (the app's global fetch since SDK 56) runs on a FormData body.
import { convertFormDataAsync } from '../node_modules/expo/src/winter/fetch/convertFormData';

/** A FormData as expo/fetch reads it: its entries, in order. */
const formOf = (entries: [string, unknown][]) =>
  ({ entries: () => entries }) as unknown as FormData;

describe('uploading a picked photo', () => {
  it('reads the file only when the request is built, under the picked name and type', async () => {
    const reads: string[] = [];
    const part = uploadPart(
      { uri: 'file:///cache/ImagePicker/1f2e.png', name: 'qa-proof.png', type: 'image/png' },
      async (uri) => {
        reads.push(uri);
        return new Uint8Array([137, 80, 78, 71]);
      }
    );

    assert.equal(part.name, 'qa-proof.png');
    assert.equal(part.type, 'image/png');
    assert.deepEqual(reads, []);
    assert.deepEqual(await part.bytes(), new Uint8Array([137, 80, 78, 71]));
    assert.deepEqual(reads, ['file:///cache/ImagePicker/1f2e.png']);
  });

  it('is sent by expo/fetch as a file part next to the text fields', async () => {
    const part = uploadPart(
      { uri: 'file:///cache/a.jpg', name: 'retur-1.jpg', type: 'image/jpeg' },
      async () => new TextEncoder().encode('JPEGDATA')
    );

    const { body } = await convertFormDataAsync(
      formOf([
        ['reason', 'Barang rusak / cacat'],
        ['evidence[]', part],
      ]),
      'B'
    );

    assert.equal(
      new TextDecoder().decode(body),
      '--B\r\n' +
        'content-disposition: form-data; name="reason"\r\n\r\n' +
        'Barang rusak / cacat\r\n' +
        '--B\r\n' +
        'content-disposition: form-data; name="evidence[]"; filename="retur-1.jpg"\r\n' +
        'content-type: image/jpeg\r\n\r\n' +
        'JPEGDATA\r\n' +
        '--B--\r\n'
    );
  });

  it("React Native's { uri, name, type } object is refused before anything is sent", async () => {
    await assert.rejects(
      convertFormDataAsync(
        formOf([['evidence[]', { uri: 'file:///cache/a.jpg', name: 'a.jpg', type: 'image/jpeg' }]])
      ),
      /Unsupported FormDataPart implementation/
    );
  });
});
