import { expect, test } from 'vite-plus/test';
import { addressFrom } from '@/lib/address';
import cases from '../../../tests/Fixtures/addresses.json';

// AddressFillTest checks the same list in PHP.
test.each(cases)('"$text" becomes "$address"', ({ text, most, address }) => {
    expect(addressFrom(text, most)).toBe(address);
});
