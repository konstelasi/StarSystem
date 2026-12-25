export type ApiKeyRow = {
    id: number;
    name: string;
    status: 'active' | 'soon' | 'expired' | 'revoked';
    /** The last characters of the secret in use, to tell keys apart. */
    endsIn: string | null;
    maker: string | null;
    /** Whether the maker was removed from this site or is paused. */
    makerLeft: boolean;
    createdAt: string | null;
    lastUsedAt: string | null;
    expiresAt: string | null;
    revokedAt: string | null;
    /** The host of the AI app it was made for, when it was connected by signing in. */
    connectedFrom: string | null;
    /** The secret before this one, while both work. */
    old: { endsIn: string; until: string } | null;
};

/** One thing an AI app saved with a key. */
export type KeySave = {
    tool: string;
    /** Null for a file, and for a model that is gone. */
    model: { id: number; label: string } | null;
    entry: number | null;
    at: string;
};

/** The working keys somebody made or was shown. The list is empty for a reader who may not see keys. */
export type KnownKeys = {
    count: number;
    list: { id: number; name: string }[];
};
