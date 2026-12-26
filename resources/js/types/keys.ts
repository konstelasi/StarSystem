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
    /** How a module's tool is named, when it is still known. */
    label: string | null;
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

/** A tool of a module, as the form of a key shows it. */
export type KeyTool = {
    name: string;
    /** The fingerprint of what is shown, sent back when it is ticked. */
    mark: string;
    title: string;
    description: string;
    module: string;
    does: 'reads' | 'changes' | 'publishes';
    /** Whether this person holds the module's permission it asks for. */
    held: boolean;
    /** That permission, by its label. */
    needs: string;
    /** The key had it, and the module changed it since. */
    changed: boolean;
    ticked: boolean;
};
