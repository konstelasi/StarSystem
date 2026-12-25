/**
 * Makes a large photo smaller before it is sent. The browser does the work,
 * since a shared host has little memory to shrink a picture with and may
 * refuse a large upload outright.
 */

/** Wider than most screens a visitor has. */
const LONGEST_SIDE = 2560;

const JPEG_QUALITY = 0.85;

export type ReadyFile = {
    file: File;
    /** The size it had before it was made smaller, or null. */
    from: number | null;
};

/**
 * A JPEG that is wider than a screen needs or larger than the host takes is
 * drawn again, and so is a PNG the host would refuse. Anything else is sent
 * as it is.
 */
export async function readyToSend(
    file: File,
    { maxBytes }: { maxBytes: number },
): Promise<ReadyFile> {
    const asIs = { file, from: null };
    const tooLarge = file.size > maxBytes;

    if (
        file.type !== 'image/jpeg' &&
        !(file.type === 'image/png' && tooLarge)
    ) {
        return asIs;
    }

    const blob = await redraw(file, file.type, tooLarge);

    if (!blob || blob.size >= file.size) {
        return asIs;
    }

    // The server wants the ending to match the contents.
    const name =
        file.type === 'image/jpeg' && !/\.jpe?g$/i.test(file.name)
            ? `${file.name.replace(/\.[^.]*$/, '')}.jpg`
            : file.name;

    return {
        file: new File([blob], name, {
            type: file.type,
            lastModified: file.lastModified,
        }),
        from: file.size,
    };
}

/**
 * The picture, upright and no longer than the longest side. Null when it is
 * small enough already and `always` is off, or when this browser can't open
 * or draw it.
 */
async function redraw(
    file: File,
    type: string,
    always: boolean,
): Promise<Blob | null> {
    let bitmap: ImageBitmap;

    try {
        bitmap = await createImageBitmap(file, {
            imageOrientation: 'from-image',
        });
    } catch {
        return null;
    }

    const canvas = document.createElement('canvas');

    try {
        const longest = Math.max(bitmap.width, bitmap.height);

        if (!always && longest <= LONGEST_SIDE) {
            return null;
        }

        const scale = Math.min(1, LONGEST_SIDE / longest);
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));

        const context = canvas.getContext('2d');

        if (!context) {
            return null;
        }

        context.imageSmoothingQuality = 'high';
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

        return await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, type, JPEG_QUALITY),
        );
    } finally {
        // Phones run short of memory when these are left to the collector.
        bitmap.close();
        canvas.width = 0;
        canvas.height = 0;
    }
}
