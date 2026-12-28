/**
 * What an error report from the app may say: a copy of resources/js/lib/error-privacy.ts, which Metro
 * cannot import from outside mobile/. Both read tests/Fixtures/error-texts.json, and
 * __tests__/error-reports.test.ts fails when the two lists differ: change them together.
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
  const short = line.length > LONGEST ? line.slice(0, LONGEST).replace(/[^ ]*$/, '...') : line;

  return RULES.reduce((clean, [pattern, by]) => clean.replace(pattern, by), short);
}

/** An address on this site or another: the path is kept, the query string and the fragment are not. */
export function cleanUrl(url: string): string {
  return cleanText(url.split(/[?#]/, 1)[0]);
}
