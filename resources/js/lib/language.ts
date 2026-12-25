/**
 * The first of the browser's languages that the list has, by its whole code
 * or by the part before the hyphen, and English when it has none.
 */
export function pickLanguage(
    preferred: readonly string[],
    codes: readonly string[],
): string {
    for (const language of preferred) {
        const match =
            codes.find((code) => code === language) ??
            codes.find((code) => code === language.split('-')[0]);

        if (match) {
            return match;
        }
    }

    return 'en';
}
