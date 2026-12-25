/**
 * What an error report from the browser may say, the same rules as App\Support\ErrorReport on the
 * server: first line only, no query strings, no email, phone number or token. No lookbehind: iOS
 * before 16.4 refuses the whole file for one.
 */
const HIDDEN = '[disaring]';

const RULES: [RegExp, string][] = [
    [/(\w:\/\/[^\s?#"'`<>]*)[?#][^\s"'`<>]*/g, '$1'],
    [/[\w.+-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+/g, HIDDEN],
    [
        /(^|[^\dA-Za-z-])(?:\+?62|0)[\s.-]?8\d(?:[\s.-]?\d){6,11}(?!\d)/g,
        `$1${HIDDEN}`,
    ],
    [/\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?/g, HIDDEN],
    [/\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}/g, HIDDEN],
];

export function cleanText(text: string): string {
    return RULES.reduce(
        (clean, [pattern, by]) => clean.replace(pattern, by),
        text.trimStart().split('\n', 1)[0],
    );
}

/** An address on this site or another: the path is kept, the query string and the fragment are not. */
export function cleanUrl(url: string): string {
    return cleanText(url.split(/[?#]/, 1)[0]);
}
