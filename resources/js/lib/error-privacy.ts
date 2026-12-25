/**
 * What an error report from the browser may say, the same rules as App\Support\ErrorReport on the
 * server: the first line, up to 500 characters, without query strings, emails, phone numbers or
 * tokens. No lookbehind: iOS before 16.4 refuses the whole file for one.
 */
const HIDDEN = '[disaring]';
const LONGEST = 500;

const RULES: [RegExp, string][] = [
    [/(:\/\/)[^/\s@]+@/g, `$1${HIDDEN}@`],
    [/(\w:\/\/[^\s?#"'`<>]*)[?#][^\s"'`<>]*/g, '$1'],
    [/([\w/])\?[\w.[\]%-]+=[^\s"'`<>]*/g, '$1'],
    [/[\w.+%-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+/g, HIDDEN],
    [
        /(^|[^\dA-Za-z-])\(?(?:\+?62|0)\)?[\s().-]{0,3}8\d(?:[\s().-]{0,2}\d){6,11}(?!\d)/g,
        `$1${HIDDEN}`,
    ],
    [/\bBearer\s+\S+/gi, HIDDEN],
    [/\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?/g, HIDDEN],
    [/\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}/g, HIDDEN],
];

export function cleanText(text: string): string {
    const line = text.trimStart().split('\n', 1)[0];
    // Not half an address: the word that is cut goes as a whole.
    const short =
        line.length > LONGEST
            ? line.slice(0, LONGEST).replace(/\S*$/, '...')
            : line;

    return RULES.reduce(
        (clean, [pattern, by]) => clean.replace(pattern, by),
        short,
    );
}

/** An address on this site or another: the path is kept, the query string and the fragment are not. */
export function cleanUrl(url: string): string {
    return cleanText(url.split(/[?#]/, 1)[0]);
}
