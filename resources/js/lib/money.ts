/**
 * Currencies the server stores in whole units: Shopper's zero-decimal list plus
 * IDR (patches/shopper-core-idr-zero-decimal.patch). Every other currency is
 * stored in hundredths (USD 6.49 is 649).
 */
const ZERO_DECIMAL_CURRENCIES = [
    'BIF',
    'CLP',
    'DJF',
    'GNF',
    'HTG',
    'IDR',
    'JPY',
    'KMF',
    'KRW',
    'MGA',
    'PYG',
    'RWF',
    'VND',
    'VUV',
    'XAF',
    'XAG',
    'XAU',
    'XDR',
    'XOF',
    'XPF',
];

export function isNoDivisionCurrency(currency: string): boolean {
    return (
        !currency || ZERO_DECIMAL_CURRENCIES.includes(currency.toUpperCase())
    );
}

/**
 * An amount in the minor units the server stores, shown in its currency with
 * that currency's decimals: rupiah whole (Rp 15.000), dollars with cents
 * (US$6,49).
 */
export function formatMoney(
    amount: number,
    currency: string,
    locale = 'id-ID',
): string {
    const code = (currency || 'IDR').toUpperCase();
    const digits = isNoDivisionCurrency(code) ? 0 : 2;

    return new Intl.NumberFormat(locale, {
        style: 'currency',
        currency: code,
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(digits === 0 ? amount : amount / 100);
}
