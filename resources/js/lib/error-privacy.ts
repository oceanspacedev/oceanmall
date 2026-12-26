/**
 * What an error report from the browser may say, the same rules as App\Support\ErrorReport on the
 * server: the first line, up to 500 characters, without query strings, emails, phone numbers or
 * tokens. No lookbehind: iOS before 16.4 refuses the whole file for one. mobile/lib/error-privacy.ts
 * repeats it for the app: change both.
 */
const HIDDEN = '[disaring]';
const LONGEST = 500;

export const RULES: [RegExp, string][] = [
    [/(:\/\/)[^/\s@]+@/g, `$1${HIDDEN}@`],
    [/(\w:\/\/[^\s?#"'`<>]*)[?#][^\s"'`<>]*/g, '$1'],
    [/\?[\w.[\]%-]+[=&][^\s"'`<>]*/g, ''],
    [/[\w.+%-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+/g, HIDDEN],
    [/(^|[^\dA-Za-z-])\(?(?:\+?62|0)\)?(?:[ ().-]{0,3}\d){7,}/g, `$1${HIDDEN}`],
    [/\bBearer \S+/gi, HIDDEN],
    [/\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?/g, HIDDEN],
    [/\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}/g, HIDDEN],
];

export function cleanText(text: string): string {
    const line = text
        .trimStart()
        .split('\n', 1)[0]
        .slice(0, 4 * LONGEST)
        .replace(/[\s\u0085\u200B-\u200D\uFEFF]+/g, ' ')
        .trim();
    // Not half an address: the word that is cut goes as a whole.
    const short =
        line.length > LONGEST
            ? line.slice(0, LONGEST).replace(/[^ ]*$/, '...')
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

/** Browser and system with their versions; whatever else a user agent carries is dropped. */
export function browserName(agent: string): string {
    const known =
        /(?:Windows NT|Android|iPhone OS|CPU OS|Mac OS X) [\d._]+|(?:Chrome|CriOS|Firefox|FxiOS|Version|Safari|EdgA?|EdgiOS|OPR|SamsungBrowser|FBAV)\/[\d.]+|Instagram [\d.]+/g;

    return (agent.match(known) ?? []).join(' ');
}
