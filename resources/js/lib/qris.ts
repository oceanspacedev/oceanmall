// Same rules as the app (mobile/lib/qris.ts).

/**
 * Merchant name of a QRIS payload (EMV tag 59), or null when it has none or is malformed. Only
 * the top level is read: nested templates (the merchant accounts in tags 26-51) are skipped by
 * their length.
 */
export function qrisMerchantName(payload?: string | null): string | null {
    const text = payload?.trim() ?? '';
    let index = 0;

    while (index + 4 <= text.length) {
        const tag = text.slice(index, index + 2);
        const lengthText = text.slice(index + 2, index + 4);

        if (!/^\d{2}$/.test(tag) || !/^\d{2}$/.test(lengthText)) {
            return null;
        }

        const length = Number(lengthText);
        const value = text.slice(index + 4, index + 4 + length);

        if (value.length < length) {
            return null;
        }

        if (tag === '59') {
            return value.trim() || null;
        }

        index += 4 + length;
    }

    return null;
}

/** 'QRIS-ORD-2026-0001.png': the payment reference, with anything a file name cannot hold dropped. */
export function qrisFileName(reference?: string | null): string {
    const safe = (reference ?? '')
        .replace(/[^A-Za-z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '');

    return `QRIS-${safe || 'OceanMall'}.png`;
}
