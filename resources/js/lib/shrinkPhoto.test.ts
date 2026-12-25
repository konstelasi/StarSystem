import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import { readyToSend } from '@/lib/shrinkPhoto';

const MB = 1024 * 1024;

const bitmap = { width: 4000, height: 3000, close: vi.fn() };
const open = vi.fn(async () => bitmap);
const drawn: {
    width: number;
    height: number;
    type: string;
    quality: number;
}[] = [];
let output = MB;

const canvas = {
    width: 0,
    height: 0,
    getContext: () => ({ drawImage: () => {} }),
    toBlob(done: (blob: Blob) => void, type: string, quality: number) {
        drawn.push({
            width: this.width,
            height: this.height,
            type,
            quality,
        });
        done(new Blob([new Uint8Array(output)], { type }));
    },
};

const photo = (name: string, type: string, size: number) =>
    new File([new Uint8Array(size)], name, { type, lastModified: 5 });

beforeEach(() => {
    bitmap.width = 4000;
    bitmap.height = 3000;
    output = MB;
    drawn.length = 0;
    open.mockClear();
    bitmap.close.mockClear();
    vi.stubGlobal('createImageBitmap', open);
    vi.stubGlobal('document', { createElement: () => canvas });
});

afterEach(() => vi.unstubAllGlobals());

test('a wide JPEG is drawn upright and smaller', async () => {
    const file = photo('oven.jpg', 'image/jpeg', 3 * MB);
    const ready = await readyToSend(file, { maxBytes: 64 * MB });

    expect(open).toHaveBeenCalledWith(file, { imageOrientation: 'from-image' });
    expect(drawn).toEqual([
        { width: 2560, height: 1920, type: 'image/jpeg', quality: 0.85 },
    ]);
    expect(ready.from).toBe(3 * MB);
    expect(ready.file.size).toBe(MB);
    expect(ready.file.name).toBe('oven.jpg');
    expect(ready.file.lastModified).toBe(5);
    expect(bitmap.close).toHaveBeenCalled();
    expect([canvas.width, canvas.height]).toEqual([0, 0]);
});

test('a JPEG small enough for both the screen and the host is left', async () => {
    bitmap.width = 2560;
    bitmap.height = 1440;
    const file = photo('oven.jpg', 'image/jpeg', 3 * MB);

    expect(await readyToSend(file, { maxBytes: 64 * MB })).toEqual({
        file,
        from: null,
    });
    expect(drawn).toEqual([]);
    expect(bitmap.close).toHaveBeenCalled();
});

test('a JPEG the host would refuse is drawn again at its own size', async () => {
    bitmap.width = 2000;
    bitmap.height = 1500;
    const ready = await readyToSend(photo('oven.jpg', 'image/jpeg', 3 * MB), {
        maxBytes: 2 * MB,
    });

    expect(drawn).toEqual([
        { width: 2000, height: 1500, type: 'image/jpeg', quality: 0.85 },
    ]);
    expect(ready.file.size).toBe(MB);
});

test('a picture that would not get smaller is left', async () => {
    output = 4 * MB;
    const file = photo('oven.jpg', 'image/jpeg', 3 * MB);

    expect(await readyToSend(file, { maxBytes: 64 * MB })).toEqual({
        file,
        from: null,
    });
});

test('a JPEG this browser cannot open is left', async () => {
    open.mockRejectedValueOnce(new Error('broken'));
    const file = photo('oven.jpg', 'image/jpeg', 3 * MB);

    expect(await readyToSend(file, { maxBytes: 2 * MB })).toEqual({
        file,
        from: null,
    });
});

test('a PNG is touched only when the host would refuse it', async () => {
    const file = photo('plan.png', 'image/png', 3 * MB);

    expect(await readyToSend(file, { maxBytes: 64 * MB })).toEqual({
        file,
        from: null,
    });
    expect(open).not.toHaveBeenCalled();

    const ready = await readyToSend(file, { maxBytes: 2 * MB });

    expect(drawn[0]).toMatchObject({ width: 2560, type: 'image/png' });
    expect(ready.file.type).toBe('image/png');
    expect(ready.file.name).toBe('plan.png');
});

test('other kinds of file pass through', async () => {
    for (const [name, type] of [
        ['a.gif', 'image/gif'],
        ['a.webp', 'image/webp'],
        ['a.avif', 'image/avif'],
        ['a.pdf', 'application/pdf'],
    ]) {
        const file = photo(name, type, 3 * MB);

        expect(await readyToSend(file, { maxBytes: 2 * MB })).toEqual({
            file,
            from: null,
        });
    }

    expect(open).not.toHaveBeenCalled();
});
