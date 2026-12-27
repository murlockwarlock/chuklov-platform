export function formatMajorPrice(amount: string, currency: string, locale: string): string {
    const [whole, fraction] = amount.split('.');
    const isCustomCurrency = currency === 'USDT';
    const formatter = new Intl.NumberFormat(locale === 'ru' ? 'ru-RU' : 'en-GB', {
        ...(isCustomCurrency ? {} : { currency }),
        maximumFractionDigits: 0,
        style: isCustomCurrency ? 'decimal' : 'currency',
    });
    const parts = formatter.formatToParts(BigInt(whole));

    if (fraction === undefined) {
        const formatted = parts.map((part) => part.value).join('');

        return isCustomCurrency ? `${formatted} ${currency}` : formatted;
    }

    const lastNumberPart = parts.findLastIndex((part) => part.type === 'integer' || part.type === 'group');

    if (lastNumberPart !== -1) {
        parts.splice(
            lastNumberPart + 1,
            0,
            { type: 'decimal', value: locale === 'ru' ? ',' : '.' },
            { type: 'fraction', value: fraction },
        );
    } else {
        parts.push(
            { type: 'decimal', value: locale === 'ru' ? ',' : '.' },
            { type: 'fraction', value: fraction },
        );
    }

    const formatted = parts.map((part) => part.value).join('');

    return isCustomCurrency ? `${formatted} ${currency}` : formatted;
}
