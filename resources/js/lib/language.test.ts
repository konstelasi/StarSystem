import { describe, expect, it } from 'vite-plus/test';
import { pickLanguage } from './language';

const codes = ['en', 'id', 'pt', 'pt-BR'];

describe('pickLanguage', () => {
    it('matches the whole code before the part before the hyphen', () => {
        expect(pickLanguage(['id-ID', 'en-US'], codes)).toBe('id');
        expect(pickLanguage(['pt-BR'], codes)).toBe('pt-BR');
        expect(pickLanguage(['pt-PT'], codes)).toBe('pt');
    });

    it('takes the first one it has, or English', () => {
        expect(pickLanguage(['xx', 'id'], codes)).toBe('id');
        expect(pickLanguage(['xx'], codes)).toBe('en');
        expect(pickLanguage([], codes)).toBe('en');
    });
});
