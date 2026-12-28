// Node's built-in test runner (`npm run test:js`); Node strips the helper's TypeScript types.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { courierDetail, courierTitle } from '../../resources/js/lib/courier.ts';

describe('courierTitle: a courier as the buyer reads it', () => {
    it('names the courier before its service', () => {
        assert.equal(
            courierTitle({ carrier_name: 'J&T Express', service_name: 'EZ' }),
            'J&T Express - EZ',
        );
    });

    it('names the courier of a service whose code only starts like it', () => {
        // QA 2026-12-26 R3-3: checkout read "SPXSTD" and nothing else.
        assert.equal(
            courierTitle({ carrier_name: 'SPX', service_name: 'SPXSTD' }),
            'SPX - SPXSTD',
        );
    });

    it('does not name a courier twice', () => {
        assert.equal(
            courierTitle({
                carrier_name: 'SiCepat',
                service_name: 'SiCepat REG',
            }),
            'SiCepat REG',
        );
        assert.equal(
            courierTitle({
                carrier_name: 'J&T Express',
                service_name: 'J&T Express EZ',
            }),
            'J&T Express EZ',
        );
    });

    it('reads whichever of the two there is', () => {
        assert.equal(courierTitle({ carrier_code: 'jne' }), 'JNE');
        assert.equal(
            courierTitle({ service_name: 'Kurir toko' }),
            'Kurir toko',
        );
        assert.equal(courierTitle({}), '');
    });
});

describe('courierDetail: the line under the courier', () => {
    it('leaves out a description that repeats the service', () => {
        assert.equal(
            courierDetail({
                carrier_name: 'SPX',
                service_name: 'SPXSTD',
                description: 'Layanan SPXSTD',
                estimated_days: '2-3',
            }),
            'Estimasi 2-3 hari',
        );
    });

    it('keeps one that says more', () => {
        assert.equal(
            courierDetail({
                carrier_name: 'JNE',
                service_name: 'YES',
                description: 'Sampai besok',
            }),
            'Sampai besok',
        );
    });
});
