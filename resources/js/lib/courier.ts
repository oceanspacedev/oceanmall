type CourierOption = {
    carrier_name?: string | null;
    carrier_code?: string | null;
    service_name?: string | null;
};

const words = (text: string): string =>
    ` ${text
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim()} `;

/**
 * A courier as the buyer reads it: "J&T Express - EZ". A service that says its courier as a word of
 * its own stands alone; "SPXSTD" does not, and read as a code. The app's twin is `courierLabel()` in
 * mobile/lib/checkout-helpers.ts.
 */
export function courierTitle(option: CourierOption): string {
    const carrier =
        option.carrier_name || option.carrier_code?.toUpperCase() || '';
    const service = option.service_name ?? '';

    if (!carrier || !service) {
        return service || carrier;
    }

    return words(service).includes(words(carrier))
        ? service
        : `${carrier} - ${service}`;
}

/**
 * The line under the courier's name: how long it takes and what the service is, without a description
 * that only repeats the service name ("Layanan SPXSTD").
 */
export function courierDetail(
    option: CourierOption & {
        description?: string | null;
        estimated_days?: string | number | null;
    },
): string {
    const description = (option.description ?? '').trim();
    const named = description.replace(/^layanan\s+/i, '').toLowerCase();

    return [
        option.estimated_days ? `Estimasi ${option.estimated_days} hari` : '',
        courierTitle(option).toLowerCase().includes(named) ? '' : description,
    ]
        .filter(Boolean)
        .join(' · ');
}
