export interface BoardHistoryMetadata {
    mapping_id: number;
    board_id: string;
    post_id: string;
    reply_count: number;
    asset_count: number;
}
export interface BoardHistoryPage {
    entries: BoardHistoryMetadata[];
    next_after: null;
}
interface OriginalEntry {
    id: string;
    body: string | null;
    creator_id: string | null;
    creator_name: string | null;
    created_at: string | null;
    updated_at: string | null;
    assets: { id: string }[];
}
interface OriginalReply extends OriginalEntry {
    parent_id: string;
}
interface OriginalPost extends OriginalEntry {
    item_id: string | null;
    replies: OriginalReply[];
}
export interface BoardHistoryEntry {
    kind: "board-thread";
    source: { board_id: string; post_id: string };
    originals: { board_id: string; post: OriginalPost };
    assets: {
        transfer_id: string;
        reply_id: string | null;
        source_index: number;
    }[];
}
function invalid(): never {
    throw new Error("Invalid protected board history.");
}
function object(input: unknown, fields: string[]) {
    if (!input || typeof input !== "object" || Array.isArray(input)) invalid();
    const data = input as Record<string, unknown>;
    if (
        Object.keys(data).length !== fields.length ||
        fields.some((key) => !Object.hasOwn(data, key))
    )
        invalid();
    return data;
}
const id = (value: unknown) =>
    typeof value === "string" && /^[1-9][0-9]{0,39}$/.test(value);
const count = (value: unknown) =>
    Number.isSafeInteger(value) && (value as number) >= 0;
const mapping = (value: unknown) =>
    Number.isSafeInteger(value) && (value as number) > 0;
const uuid = (value: unknown) =>
    typeof value === "string" &&
    /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(
        value,
    );
export function boardHistoryPage(input: unknown): BoardHistoryPage {
    const page = object(input, ["entries", "next_after"]);
    if (
        !Array.isArray(page.entries) ||
        page.entries.length > 2 ||
        page.next_after !== null
    )
        invalid();
    const seen = new Set<number>();
    const entries = page.entries.map((input) => {
        const row = object(input, [
            "mapping_id",
            "board_id",
            "post_id",
            "reply_count",
            "asset_count",
        ]);
        if (
            !mapping(row.mapping_id) ||
            !id(row.board_id) ||
            !id(row.post_id) ||
            !count(row.reply_count) ||
            !count(row.asset_count) ||
            seen.has(row.mapping_id as number)
        )
            invalid();
        seen.add(row.mapping_id as number);
        return { ...row } as unknown as BoardHistoryMetadata;
    });
    return { entries, next_after: null };
}
const originalFields = [
    "id",
    "body",
    "creator_id",
    "creator_name",
    "created_at",
    "updated_at",
    "assets",
];
function original(
    input: unknown,
    extra: string[],
): OriginalEntry & Record<string, unknown> {
    const entry = object(input, [...originalFields, ...extra]);
    if (
        !id(entry.id) ||
        (entry.body !== null && typeof entry.body !== "string") ||
        !(
            entry.creator_id === null ||
            (typeof entry.creator_id === "string" &&
                entry.creator_id.length > 0 &&
                entry.creator_id.length <= 200 &&
                !/[\u0000-\u001f\u007f]/.test(entry.creator_id))
        )
    )
        invalid();
    for (const key of ["creator_name", "created_at", "updated_at"])
        if (entry[key] !== null && typeof entry[key] !== "string") invalid();
    if (!Array.isArray(entry.assets) || entry.assets.length > 100) invalid();
    const seen = new Set<string>();
    const assets = entry.assets.map((input) => {
        const row = object(input, ["id"]);
        if (!id(row.id) || seen.has(row.id as string)) invalid();
        seen.add(row.id as string);
        return { id: row.id as string };
    });
    return { ...entry, assets } as unknown as OriginalEntry &
        Record<string, unknown>;
}
export function boardHistoryEntry(
    input: unknown,
    expected: BoardHistoryMetadata,
): BoardHistoryEntry {
    const entry = object(input, ["kind", "source", "originals", "assets"]);
    const source = object(entry.source, ["board_id", "post_id"]);
    const originals = object(entry.originals, ["board_id", "post"]);
    const post = original(originals.post, ["item_id", "replies"]);
    if (
        entry.kind !== "board-thread" ||
        source.board_id !== expected.board_id ||
        source.post_id !== expected.post_id ||
        originals.board_id !== expected.board_id ||
        post.id !== expected.post_id ||
        !(post.item_id === null || post.item_id === expected.board_id) ||
        !Array.isArray(post.replies) ||
        post.replies.length > 500 ||
        post.replies.length !== expected.reply_count
    )
        invalid();
    const seen = new Set<string>([post.id as string]);
    const replies = post.replies.map((input) => {
        const reply = original(input, ["parent_id"]);
        if (reply.parent_id !== post.id || seen.has(reply.id as string))
            invalid();
        seen.add(reply.id as string);
        return reply as unknown as OriginalReply;
    });
    if (
        !Array.isArray(entry.assets) ||
        entry.assets.length > expected.asset_count
    )
        invalid();
    const transfers = new Set<string>();
    const assets = entry.assets.map((input) => {
        const asset = object(input, [
            "transfer_id",
            "reply_id",
            "source_index",
        ]);
        const owner =
            asset.reply_id === null
                ? post
                : replies.find((reply) => reply.id === asset.reply_id);
        if (
            !uuid(asset.transfer_id) ||
            transfers.has(asset.transfer_id as string) ||
            !count(asset.source_index) ||
            !owner ||
            (asset.source_index as number) >= owner.assets.length
        )
            invalid();
        transfers.add(asset.transfer_id as string);
        return { ...asset } as unknown as BoardHistoryEntry["assets"][number];
    });
    return {
        kind: "board-thread",
        source: {
            board_id: source.board_id as string,
            post_id: source.post_id as string,
        },
        originals: {
            board_id: originals.board_id as string,
            post: { ...post, replies } as unknown as OriginalPost,
        },
        assets,
    };
}
export interface BoardHistoryView {
    page: BoardHistoryPage | null;
    selected: BoardHistoryMetadata | null;
    entry: BoardHistoryEntry | null;
    busy: boolean;
    message: string;
}
interface Dependencies {
    list: () => Promise<unknown>;
    entry: (mappingId: number) => Promise<unknown>;
    download: (
        mappingId: number,
        transferId: string | null,
        valid: () => boolean,
    ) => Promise<void>;
    cancelDownloads: () => void;
    generation: () => number;
    current: (generation: number) => boolean;
    window: () => string | null;
    changed: (view: BoardHistoryView) => void;
}
/** Reveals are fresh explicit POSTs; protected originals are held only in this view's memory. */
export function createBoardHistoryController(deps: Dependencies) {
    const state: BoardHistoryView = {
        page: null,
        selected: null,
        entry: null,
        busy: false,
        message: "",
    };
    let operation = 0;
    let disposed = false;
    const publish = () => {
        if (!disposed) deps.changed({ ...state });
    };
    function clear() {
        operation++;
        deps.cancelDownloads();
        state.page = null;
        state.selected = null;
        state.entry = null;
        state.busy = false;
        state.message = "";
        publish();
    }
    function hide() {
        operation++;
        deps.cancelDownloads();
        state.selected = null;
        state.entry = null;
        state.busy = false;
        state.message = "";
        publish();
    }
    function dispose() {
        clear();
        disposed = true;
    }
    async function perform(
        action: "list" | "entry" | "download",
        item?: BoardHistoryMetadata,
        transferId: string | null = null,
    ) {
        if (disposed || state.busy || !deps.current(deps.generation())) return;
        // All identifiers must originate in the currently authorized metadata/reveal.
        if (
            action !== "list" &&
            (!item ||
                !state.page?.entries.some(
                    (row) =>
                        row.mapping_id === item.mapping_id &&
                        row.board_id === item.board_id &&
                        row.post_id === item.post_id,
                ))
        )
            return;
        if (
            transferId !== null &&
            (!state.entry ||
                state.selected?.mapping_id !== item?.mapping_id ||
                !state.entry.assets.some(
                    (asset) => asset.transfer_id === transferId,
                ))
        )
            return;
        const generation = deps.generation();
        const window = deps.window();
        const started = ++operation;
        const valid = () =>
            !disposed &&
            started === operation &&
            window !== null &&
            deps.window() === window &&
            deps.current(generation);
        state.busy = true;
        state.message = "";
        if (action !== "download") {
            state.selected = item ?? null;
            state.entry = null;
        }
        publish();
        try {
            if (action === "list") {
                const page = boardHistoryPage(await deps.list());
                if (valid()) state.page = page;
            } else if (action === "entry") {
                const entry = boardHistoryEntry(
                    await deps.entry(item!.mapping_id),
                    item!,
                );
                if (valid()) state.entry = entry;
            } else await deps.download(item!.mapping_id, transferId, valid);
        } catch {
            if (valid()) {
                if (action === "list") state.page = null;
                state.message = "Protected board history is unavailable.";
            }
        } finally {
            if (started === operation) {
                state.busy = false;
                publish();
            }
        }
    }
    return {
        clear,
        hide,
        dispose,
        load: () => perform("list"),
        show: (item: BoardHistoryMetadata) => perform("entry", item),
        download: (
            item: BoardHistoryMetadata,
            transferId: string | null = null,
        ) => perform("download", item, transferId),
    };
}
