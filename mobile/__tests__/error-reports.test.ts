/// <reference types="node" />
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterEach, describe, it } from 'node:test';
import { createTransport, getCurrentScope, ServerRuntimeClient } from '@sentry/core';
import type { ErrorEvent } from '@sentry/react-native';
import * as web from '../../resources/js/lib/error-privacy';
import { ApiError, api } from '@/lib/api';
import { cleanText, cleanUrl, RULES } from '@/lib/error-privacy';
import { cleanBreadcrumb, cleanEvent, sdkFailures } from '@/lib/error-reports';
import { NetworkError, TimeoutError } from '@/lib/network';

const texts: { said: string; sent: string }[] = JSON.parse(
  readFileSync(new URL('../../tests/Fixtures/error-texts.json', import.meta.url), 'utf8')
);

const BUYER = /budi|santoso|081234567890|jl\. kenanga|ORD-SECRET|siti/i;
const originalFetch = globalThis.fetch;

afterEach(() => {
  globalThis.fetch = originalFetch;
});

describe('an error report from the app names nobody', () => {
  for (const { said, sent } of texts) {
    it(said.split('\n')[0], () => assert.equal(cleanText(said), sent));
  }

  it('keeps the rules of the web shop', () => {
    const rules = (list: [RegExp, string][]) =>
      list.map(([pattern, by]) => [pattern.source, pattern.flags, by]);
    assert.deepEqual(rules(RULES), rules(web.RULES));

    const long = `Gagal ${'a'.repeat(490)} siti.aminah@contoh.id`;
    for (const text of [...texts.map(({ said }) => said), long, ' \n\u00a0x', '']) {
      assert.equal(cleanText(text), web.cleanText(text));
      assert.equal(cleanUrl(text), web.cleanUrl(text));
    }
  });

  it('writes a JavaScript report anew from what may leave', () => {
    const error = new TypeError('Gagal untuk budi.santoso@example.com 081234567890');
    const hint = { originalException: error, attachments: [{ filename: 'layar.png', data: 'x' }] };
    const event = {
      event_id: 'abc',
      timestamp: 1,
      platform: 'javascript',
      level: 'fatal',
      environment: 'staging',
      release: 'id.co.oceanspace.mall@1.0.0+1',
      dist: '1',
      sdk: { name: 'sentry.javascript.react-native', version: '8.41.0' },
      user: { id: 'installasi-123', username: 'Budi Santoso' },
      tags: { pembeli: 'Budi' },
      extra: { alamat: 'Jl. Kenanga 9' },
      fingerprint: ['Budi'],
      request: { url: 'https://toko.test/?nama=Budi' },
      contexts: {
        os: { name: 'Android', version: '16', kernel_version: 'x' },
        device: { model: 'Pixel 9', name: 'HP Budi Santoso', id: 'installasi-123' },
        app: { app_version: '1.0.0', app_name: 'OceanMall', device_app_hash: 'hash' },
        culture: { timezone: 'Asia/Jakarta' },
        react_native_context: { component_stack: 'in Alamat (Budi)' },
      },
      exception: {
        values: [
          {
            type: 'TypeError',
            value: error.message,
            mechanism: { type: 'onerror', handled: false, data: { budi: 1 } },
            stacktrace: {
              frames: [
                {
                  filename: 'app:///main.jsbundle?nama=Budi',
                  function: 'simpan',
                  lineno: 1,
                  colno: 4021,
                  in_app: true,
                  vars: { email: 'budi.santoso@example.com' },
                  context_line: 'Budi',
                },
              ],
            },
          },
        ],
      },
      debug_meta: {
        images: [
          { type: 'sourcemap', code_file: 'app:///main.jsbundle', debug_id: 'd-1' },
          { type: 'macho', debug_id: 'm-1', image_addr: '0x1', code_file: '/var/Budi/OceanMall' },
        ],
      },
      breadcrumbs: [
        {
          timestamp: 1,
          type: 'http',
          category: 'fetch',
          level: 'info',
          message: 'Budi',
          data: {
            url: 'https://api.test/api/v1/addresses?search=Jl.%20Kenanga',
            method: 'GET',
            status_code: 200,
            body: 'Budi',
          },
        },
      ],
    } as unknown as ErrorEvent;

    const report = cleanEvent(event, hint);

    assert.doesNotMatch(JSON.stringify(report), BUYER);
    assert.deepEqual(hint.attachments, []);
    assert.deepEqual(JSON.parse(JSON.stringify(report)), {
      event_id: 'abc',
      timestamp: 1,
      platform: 'javascript',
      level: 'fatal',
      environment: 'staging',
      release: 'id.co.oceanspace.mall@1.0.0+1',
      dist: '1',
      sdk: { name: 'sentry.javascript.react-native', version: '8.41.0' },
      exception: {
        values: [
          {
            type: 'TypeError',
            value: 'Gagal untuk [disaring] [disaring]',
            mechanism: { type: 'onerror', handled: false },
            stacktrace: {
              frames: [
                {
                  filename: 'app:///main.jsbundle',
                  function: 'simpan',
                  lineno: 1,
                  colno: 4021,
                  in_app: true,
                },
              ],
            },
          },
        ],
      },
      debug_meta: {
        images: [{ type: 'sourcemap', code_file: 'app:///main.jsbundle', debug_id: 'd-1' }],
      },
      contexts: {
        os: { name: 'Android', version: '16' },
        device: { model: 'Pixel 9' },
        app: { app_version: '1.0.0' },
      },
      breadcrumbs: [
        {
          timestamp: 1,
          type: 'http',
          category: 'fetch',
          level: 'info',
          data: { url: 'https://api.test/api/v1/addresses', method: 'GET', status_code: 200 },
        },
      ],
    });
  });

  it('names an API error by its status and path, never by what the server said', async () => {
    const said = 'Alamat Jl. Kenanga 9 milik budi.santoso@example.com ditolak';
    globalThis.fetch = (async () =>
      new Response(JSON.stringify({ message: said, errors: { phone: ['081234567890'] } }), {
        status: 422,
        headers: { 'Content-Type': 'application/json' },
      })) as typeof fetch;

    const error = await api('/orders/ORD-1/return?nama=Budi').catch((caught: unknown) => caught);
    assert.ok(error instanceof ApiError);

    const report = cleanEvent(
      {
        exception: { values: [{ type: error.name, value: error.message }] },
        extra: { __serialized__: error.body },
      } as unknown as ErrorEvent,
      { originalException: error }
    );

    assert.equal(report?.exception?.values?.[0].value, 'HTTP 422 /orders/ORD-1/return');
    assert.doesNotMatch(JSON.stringify(report), BUYER);
  });

  it("an API error keeps the server's words out of its stack", () => {
    const error = new ApiError('Ditolak\n    at Budi Santoso (Jl. Kenanga:9:1)', 422, {});

    assert.doesNotMatch(error.stack ?? '', BUYER);
    assert.match(error.stack ?? '', /error-reports\.test/);
    assert.match(error.message, /Budi/);
  });

  it('a failure of the SDK itself leaves as the kind of error only', async () => {
    const sent: string[] = [];
    const client = new ServerRuntimeClient({
      dsn: 'https://kunci@sentry.invalid/1',
      integrations: [sdkFailures],
      stackParser: () => [],
      transport: (options) =>
        createTransport(options, async ({ body }) => {
          sent.push(String(body));
          return {};
        }),
      beforeSend: () => {
        throw new RangeError('Budi Santoso');
      },
    });
    client.init();
    getCurrentScope().setUser({ username: 'Siti' }).addBreadcrumb({ message: 'Jl. Kenanga 9' });
    client.captureException(new TypeError('Budi'), undefined, getCurrentScope());
    await client.flush(1000);
    getCurrentScope().clear();

    assert.equal(sent.length, 1);
    assert.doesNotMatch(sent[0], BUYER);
    assert.deepEqual(JSON.parse(sent[0].split('\n')[2]).exception.values, [
      { type: 'RangeError', mechanism: { type: 'internal', handled: false } },
    ]);
  });

  it('an API error linked as the cause of another error says nothing', () => {
    const report = cleanEvent(
      {
        exception: {
          values: [
            { type: 'ApiError', value: 'Alamat Jl. Kenanga 9 ditolak' },
            { type: 'Error', value: 'Simpan gagal' },
          ],
        },
      } as unknown as ErrorEvent,
      { originalException: new Error('Simpan gagal') }
    );

    assert.deepEqual(
      report?.exception?.values?.map(({ value }) => value),
      [undefined, 'Simpan gagal']
    );
  });

  it('does not report a lost connection or a slow server', () => {
    for (const error of [new NetworkError(), new TimeoutError()]) {
      assert.equal(cleanEvent({} as ErrorEvent, { originalException: error }), null);
    }
    assert.notEqual(cleanEvent({} as ErrorEvent, { originalException: new Error('x') }), null);
  });

  it('keeps the path of a request in a breadcrumb, nothing else', () => {
    assert.deepEqual(
      JSON.parse(
        JSON.stringify(
          cleanBreadcrumb({
            timestamp: 2,
            category: 'console',
            level: 'error',
            message: 'Gagal untuk budi.santoso@example.com',
            data: { arguments: ['Budi'], url: 'https://api.test/x?email=budi%40example.com#a' },
          })
        )
      ),
      { timestamp: 2, category: 'console', level: 'error', data: { url: 'https://api.test/x' } }
    );
  });
});
