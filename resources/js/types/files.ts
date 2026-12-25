export type FileKind = 'image' | 'video' | 'audio' | 'document' | 'archive';

/** A file as the admin JSON API returns it (App\Files\Http\FileResource). */
export type StoredFile = {
    uuid: string;
    name: string;
    folder: string;
    mime: string;
    kind: FileKind;
    extension: string;
    size: number;
    width: number | null;
    height: number | null;
    alt: string | null;
    sha256: string;
    url: string;
    /** A small copy of a picture, null for other files. */
    thumbnail: string | null;
    uploadedBy: string | null;
    createdAt: string;
    updatedAt: string;
    deletedAt: string | null;
    /** Only in the answer to an upload, when these bytes were there already. */
    sameAs?: { original_name: string; folder: string } | null;
};

/** App\Files\UploadLimits::toArray(). */
export type UploadLimits = {
    maxFileBytes: number;
    maxFileSize: string;
    bindingSetting: 'files.max_size' | 'upload_max_filesize' | 'post_max_size';
    configured: number;
    uploadMaxFilesize: number;
    postMaxSize: number;
    canDetectTypes: boolean;
};

export type FileListResponse = {
    data: StoredFile[];
    nextCursor: string | null;
    /** Every folder path in use; only on the first page. */
    folders: string[] | null;
    /** Only on the first page. */
    limits: UploadLimits | null;
    /** How long the trash keeps a file, when it is the trash that is listed. */
    trashDays: number | null;
};

export type FileListQuery = {
    /** Omit to search every folder; '' is the root. */
    folder?: string;
    q?: string;
    kinds?: FileKind[];
    uuids?: string[];
    cursor?: string | null;
    perPage?: number;
    trashed?: boolean;
};

/** The entries that use a file (App\Files\FileUses). */
export type FileUses = {
    total: number;
    /** Those this person may see, up to 20. */
    entries: { title: string; model: string; url: string }[];
    /** The site's settings hold the file, as they do for a logo. */
    settings: boolean;
    trashDays: number;
};

export type FileChanges = {
    name?: string;
    alt?: string | null;
    folder?: string;
};
