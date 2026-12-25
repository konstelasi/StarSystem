/** The longest address made, as in AddressFill in PHP. */
export const ADDRESS_MAX_LENGTH = 120;

/** Letters that aren't a plain letter with a mark on it. */
const LETTERS: Record<string, string> = {
    ß: 'ss',
    æ: 'ae',
    œ: 'oe',
    þ: 'th',
    ø: 'o',
    đ: 'd',
    ð: 'd',
    ł: 'l',
    ħ: 'h',
    ı: 'i',
    "'": '',
    '’': '',
    ʼ: '',
};

/**
 * A text in the form of an address: "Crème brûlée!" becomes "creme-brulee".
 * AddressFill makes the same one on the server, so change both together.
 */
export function addressFrom(text: string, most = ADDRESS_MAX_LENGTH): string {
    const address = text
        .normalize('NFKD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replace(/[ßæœþøđðłħı'’ʼ]/g, (letter) => LETTERS[letter])
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');

    if (address.length <= most) {
        return address;
    }

    let cut = address.slice(0, most);

    // Back to the end of the last whole word, unless it is all one word.
    if (address[most] !== '-' && cut.includes('-')) {
        cut = cut.slice(0, cut.lastIndexOf('-'));
    }

    return cut.replace(/-+$/, '');
}
