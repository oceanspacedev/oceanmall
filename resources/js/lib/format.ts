export { formatMoney, isNoDivisionCurrency } from './money';

export function formatPercentage(value: number, locale = 'id-ID'): string {
    return new Intl.NumberFormat(locale, {
        style: 'percent',
        maximumFractionDigits: 0,
    }).format(value / 100);
}

export function stripHtml(html: string | null | undefined): string {
    if (!html) {
        return '';
    }

    return html
        .replace(/<[^>]*>/g, '')
        .replace(/\s+/g, ' ')
        .trim();
}
