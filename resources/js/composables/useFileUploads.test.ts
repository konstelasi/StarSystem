import { beforeEach, expect, test, vi } from 'vite-plus/test';
import { ref } from 'vue';
import { useFileUploads } from '@/composables/useFileUploads';
import { HeicError } from '@/lib/shrinkPhoto';
import type { StoredFile } from '@/types/files';

const shrink = vi.hoisted(() => vi.fn());
const send = vi.hoisted(() => vi.fn());

vi.mock('@/lib/shrinkPhoto', async (original) => ({
    ...(await original<typeof import('@/lib/shrinkPhoto')>()),
    readyToSend: shrink,
}));
vi.mock('@/lib/files', async (original) => ({
    ...(await original<typeof import('@/lib/files')>()),
    uploadFile: send,
}));

const MB = 1024 * 1024;
const original = new File(['a long photo'], 'oven.jpg');
const smaller = new File(['small'], 'oven.jpg');

const stored = (more: Partial<StoredFile> = {}) => ({
    promise: Promise.resolve({ uuid: 'a', ...more } as StoredFile),
    abort: () => {},
});

const idle = (busy: { value: boolean }) =>
    vi.waitFor(() => expect(busy.value).toBe(false));

beforeEach(() => {
    shrink.mockReset();
    send.mockReset();
});

test('the smaller photo is sent, and the list says so', async () => {
    shrink.mockResolvedValue({ file: smaller, from: 6 * MB });
    send.mockReturnValue(stored());
    const done = vi.fn();
    const { items, busy, add } = useFileUploads(
        ref({ maxFileBytes: 8 * MB } as never),
        done,
    );

    add([original], 'Shop');
    await idle(busy);

    expect(shrink).toHaveBeenCalledWith(original, { maxBytes: 8 * MB });
    expect(send.mock.calls[0].slice(0, 2)).toEqual([smaller, 'Shop']);
    expect(items.value[0].size).toBe(smaller.size);
    expect(items.value[0].notice).toBe(
        'Made smaller for the web, from 6 MB to 5 bytes.',
    );
    expect(done).toHaveBeenCalled();
});

test('a file already there is named after what was done to it', async () => {
    shrink.mockResolvedValue({ file: smaller, from: 6 * MB });
    send.mockReturnValue(
        stored({ sameAs: { original_name: 'bread.jpg', folder: '' } }),
    );
    const { items, busy, add } = useFileUploads(ref(null), () => {});

    add([original], '');
    await idle(busy);

    expect(shrink).toHaveBeenCalledWith(original, { maxBytes: Infinity });
    expect(items.value[0].notice).toBe(
        'Made smaller for the web, from 6 MB to 5 bytes. The same file is already there as "bread.jpg".',
    );
});

test('a photo cancelled while it is made smaller is not sent', async () => {
    let finish = () => {};
    shrink.mockReturnValue(
        new Promise((resolve) => {
            finish = () => resolve({ file: smaller, from: null });
        }),
    );
    const { items, busy, add, cancel } = useFileUploads(ref(null), () => {});

    add([original], '');
    cancel(items.value[0]);
    finish();
    await idle(busy);

    expect(send).not.toHaveBeenCalled();
    expect(items.value[0].error).toBe('The upload was cancelled.');
});

test('a photo that cannot be opened says why on its own line', async () => {
    shrink.mockRejectedValueOnce(new HeicError());
    shrink.mockResolvedValue({ file: smaller, from: null });
    send.mockReturnValue(stored());
    const { items, busy, add } = useFileUploads(ref(null), () => {});

    add([original, original], '');
    await idle(busy);

    expect(items.value[0].error).toBe(new HeicError().message);
    expect(items.value[1].status).toBe('done');
    expect(items.value[1].notice).toBeNull();
});
