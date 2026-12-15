const MIN_LENGTH = 8;

export const PASSWORD_HINT = `Minimal ${MIN_LENGTH} karakter`;
export const PASSWORD_RULES_STRING = `minlength: ${MIN_LENGTH};`;

export function passwordMeetsRules(value: string): boolean {
  // Match Laravel's required check and count Unicode code points, including spaces.
  return value.trim() !== '' && Array.from(value).length >= MIN_LENGTH;
}
