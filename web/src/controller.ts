import { ApiClient, ApiError } from "./api";
import { OfflineStore } from "./offline-store";
import {
  enqueue,
  flush,
  isConnectionProblem,
  pendingIds,
  replay,
  satisfied,
  type OutboxApi,
  type PendingOp,
} from "./outbox";
import { StorageStore, remember, forget } from "./storage";
import type {
  Preferences,
  ListData,
  Info,
  Word,
  Item,
  LibraryPhoto,
  Language,
  Theme,
  BundleList,
  Membership,
} from "./model";
import { displayText } from "./model";
import {
  normalizeCode,
  makeShareLink,
  makeBundleLink,
  safeHttp,
} from "./links";

/** The note to send: undefined = unchanged, "" = remove. */
function noteChange(item: Item, note?: string): string | undefined {
  if (note === undefined) return undefined;
  const clean = note.trim();
  return clean === (item.note ?? "") ? undefined : clean;
}
type Listener = () => void;
export class Controller {
  prefs: Preferences;
  data: ListData | null = null;
  info: Info | null = null;
  private shareLinks = new Map<string, string>();
  words: Word[] = [];
  error: unknown = null;
  message = "";
  messageTarget = "";
  busy = false;
  storageFailed = false;
  undo: (() => Promise<void>) | null = null;
  private listeners = new Set<Listener>();
  private generation = 0;
  private abort = new AbortController();
  private pollAbort = new AbortController();
  private read = 0;
  private visible = true;
  private loop = 0;
  private pollingError: unknown = null;
  // Offline: last server state of the active list, its unsent item changes
  // (shown replayed on top of it) and refused changes awaiting the check
  // against the next fetch.
  private server: ListData | null = null;
  private queue: PendingOp[] = [];
  private nextTempId = -1;
  private fetchedAt = 0;
  private refused: PendingOp[] = [];
  private flushing: Promise<void> | null = null;
  /** The last request for the active list found no (usable) server. */
  offline = false;
  /** Fetch time of the shown state while offline, else null. */
  cachedAt: number | null = null;
  /** Item ids with unsent changes. */
  pending = new Set<number>();
  pendingCount = 0;
  /** Saved lists with unsent changes. */
  pendingCodes = new Set<string>();
  messageCount = 0;
  constructor(
    readonly base: URL,
    readonly store: StorageStore,
    private factory = (b: URL, c: string | null) => new ApiClient(b, c),
    readonly offlineStore = new OfflineStore(store.key, null),
  ) {
    this.prefs = store.load();
    this.storageFailed = store.failed;
    for (const m of this.prefs.memberships)
      if (offlineStore.load(m.code).outbox.length)
        this.pendingCodes.add(m.code);
  }
  /** Shown with the offline mark: changed here, not confirmed by the server. */
  isUnsynced(item: Item) {
    return this.offline && this.pending.has(item.id);
  }
  get client() {
    return this.factory(this.base, this.prefs.activeCode);
  }
  get session() {
    return this.generation;
  }
  get signal() {
    return this.abort.signal;
  }
  get needsPrivacy() {
    return (
      !!this.info?.privacy && this.info.privacy.hash !== this.prefs.privacyHash
    );
  }
  subscribe(fn: Listener) {
    this.listeners.add(fn);
    return () => this.listeners.delete(fn);
  }
  emit() {
    this.listeners.forEach((fn) => fn());
  }
  save() {
    if (!this.store.save(this.prefs).persisted) this.storageFailed = true;
    this.emit();
  }
  async initialize() {
    await this.loadMetadata();
    if (this.prefs.activeCode) await this.activate(this.prefs.activeCode);
  }
  private async loadMetadata() {
    const generation = this.generation;
    const signal = this.signal;
    try {
      const api = this.factory(this.base, null);
      const info = await api.info(signal);
      if (generation !== this.generation || signal.aborted) return;
      this.info = info;
      if (info.words_hash) {
        const cached = this.loadWords();
        if (cached?.hash === info.words_hash) this.words = cached.words;
        else {
          const result = await api.words(signal);
          if (generation !== this.generation || signal.aborted) return;
          this.words = result.words;
          try {
            localStorage.setItem(
              this.store.key + ":words",
              JSON.stringify(result),
            );
          } catch {
            /* Optional public word cache. */
          }
        }
      }
    } catch (e) {
      if (generation === this.generation && !signal.aborted) this.error = e;
    }
    this.emit();
  }
  private loadWords(): { hash: string; words: Word[] } | null {
    try {
      const x = JSON.parse(
        localStorage.getItem(this.store.key + ":words") || "null",
      );
      return Array.isArray(x?.words) ? x : null;
    } catch {
      return null;
    }
  }
  settings(author: string, language: Language, theme: Theme) {
    this.prefs = {
      ...this.prefs,
      author: author.trim().slice(0, 40),
      language,
      theme,
    };
    this.save();
  }
  acknowledgePrivacy() {
    this.prefs = {
      ...this.prefs,
      privacyHash: this.info?.privacy?.hash ?? null,
    };
    this.save();
  }
  private reset() {
    this.shareLinks.clear();
    this.pollAbort.abort();
    this.pollAbort = new AbortController();
    this.abort.abort();
    this.abort = new AbortController();
    this.generation++;
    this.loop++;
    this.read++;
    this.data = null;
    this.message = "";
    this.messageTarget = "";
    this.undo = null;
    this.busy = false;
    this.error = null;
    this.pollingError = null;
    this.server = null;
    this.queue = [];
    this.nextTempId = -1;
    this.fetchedAt = 0;
    this.refused = [];
    this.flushing = null;
    this.offline = false;
    this.cachedAt = null;
    this.pending = new Set();
    this.pendingCount = 0;
  }
  private publish() {
    this.data = this.server && {
      ...this.server,
      items: replay(this.server.items, this.queue, this.prefs.author),
    };
    this.pending = pendingIds(this.queue);
    this.pendingCount = this.queue.length;
    this.cachedAt = this.offline && this.server ? this.fetchedAt : null;
    const code = this.prefs.activeCode;
    if (code) {
      if (this.queue.length) this.pendingCodes.add(code);
      else this.pendingCodes.delete(code);
    }
    this.emit();
  }
  private persist() {
    const code = this.prefs.activeCode;
    if (code)
      this.offlineStore.save(code, {
        list: this.server,
        fetchedAt: this.fetchedAt,
        outbox: this.queue,
        nextTempId: this.nextTempId,
      });
  }
  private load(code: string) {
    const cached = this.offlineStore.load(code);
    this.server = cached.list;
    this.queue = cached.outbox;
    this.nextTempId = cached.nextTempId;
    this.fetchedAt = cached.fetchedAt;
    this.publish();
  }
  shareCandidates(): Membership[] {
    const active = this.prefs.memberships.filter(
      (m) => m.code === this.prefs.activeCode,
    );
    return [
      ...active,
      ...this.prefs.memberships.filter((m) => m.code !== this.prefs.activeCode),
    ];
  }
  private shareBase(): URL {
    return safeHttp(this.info?.share_url ?? null) ?? this.base;
  }
  async shareLink(codes: string[]): Promise<string> {
    if (codes.length === 1) return makeShareLink(this.shareBase(), codes[0]);
    const key = codes.join(",");
    const cached = this.shareLinks.get(key);
    if (cached) return cached;
    const r = await this.factory(this.base, null).createBundle(
      codes,
      this.signal,
    );
    const token = typeof r?.token === "string" ? normalizeCode(r.token) : null;
    if (!token) throw new ApiError(200, "invalid_response");
    const link = makeBundleLink(this.shareBase(), token);
    this.shareLinks.set(key, link);
    return link;
  }
  clearShareCache() {
    this.shareLinks.clear();
  }
  async bundleLists(token: string): Promise<BundleList[]> {
    const r = await this.factory(this.base, null).bundle(token, this.signal);
    const known = new Set(this.prefs.memberships.map((m) => m.code));
    return r.lists
      .map((x) => ({ code: normalizeCode(x.code) ?? "", name: x.name }))
      .filter((x) => x.code && !known.has(x.code));
  }
  async joinBundle(lists: BundleList[]): Promise<boolean> {
    if (!lists.length) return false;
    let prefs = this.prefs;
    for (const x of lists) prefs = remember(prefs, x);
    this.prefs = { ...prefs, activeCode: lists[0].code };
    this.save();
    await this.activate(lists[0].code);
    return true;
  }
  async activate(code: string) {
    if (!this.prefs.memberships.some((x) => x.code === code)) return;
    this.reset();
    this.prefs = { ...this.prefs, activeCode: code };
    this.save();
    this.load(code);
    const generation = this.generation;
    await this.refresh();
    if (generation !== this.generation) return;
    if (this.queue.length && !this.offline) await this.flush();
    if (generation === this.generation && this.visible && this.data)
      this.poll(generation, ++this.loop);
  }
  async create(name: string) {
    if (this.busy) return false;
    const generation = this.generation;
    this.busy = true;
    this.emit();
    try {
      const r = await this.factory(this.base, null).create(name, this.signal);
      if (generation !== this.generation) return false;
      this.prefs = remember(this.prefs, r);
      this.save();
      await this.activate(normalizeCode(r.code)!);
      return true;
    } catch (e) {
      if (generation === this.generation) this.error = e;
      return false;
    } finally {
      if (generation === this.generation) {
        this.busy = false;
        this.emit();
      }
    }
  }
  async join(raw: string) {
    const code = normalizeCode(raw);
    if (!code) {
      this.error = new ApiError(0, "invalid_code");
      this.emit();
      return false;
    }
    if (this.busy) return false;
    const generation = this.generation;
    this.busy = true;
    this.emit();
    try {
      const result = await this.factory(this.base, code).list(this.signal);
      if (generation !== this.generation) return false;
      this.prefs = remember(this.prefs, { code, name: result.name });
      this.save();
      await this.activate(code);
      return true;
    } catch (e) {
      if (generation === this.generation) this.error = e;
      return false;
    } finally {
      if (generation === this.generation) {
        this.busy = false;
        this.emit();
      }
    }
  }
  async leave() {
    const code = this.prefs.activeCode;
    if (!code) return;
    this.reset();
    this.offlineStore.remove(code);
    this.pendingCodes.delete(code);
    this.prefs = forget(this.prefs, code);
    this.save();
    if (this.prefs.activeCode) await this.activate(this.prefs.activeCode);
  }
  async refresh(throwOnError = false) {
    const code = this.prefs.activeCode;
    if (!code) return;
    const generation = this.generation;
    const read = ++this.read;
    try {
      const data = await this.client.list(this.signal);
      if (generation !== this.generation || read !== this.read) return;
      this.server = data;
      this.fetchedAt = Date.now();
      this.offline = false;
      this.persist();
      this.publish();
      this.error = null;
      this.prefs = {
        ...this.prefs,
        memberships: this.prefs.memberships.map((m) =>
          m.code === code ? { ...m, name: data.name } : m,
        ),
      };
      this.save();
    } catch (e) {
      if (generation !== this.generation || this.signal.aborted) return;
      if (isConnectionProblem(e)) {
        this.offline = true;
        // Never loaded in this browser: start from an empty list, changes
        // still work and sync once the server is back.
        if (!this.server) {
          this.server = {
            name:
              this.prefs.memberships.find((m) => m.code === code)?.name ?? "",
            items: [],
            photos: [],
            revision: 0,
          };
          this.fetchedAt = 0;
          this.persist();
        }
        this.publish();
      }
      if (throwOnError) throw e;
      await this.handle(e, generation);
    }
  }
  private async handle(e: unknown, generation: number) {
    if (generation !== this.generation) return;
    this.error = e;
    if ((e as ApiError)?.detail === "list_not_found") {
      await this.leave();
      this.message = "list_gone";
    }
    this.emit();
  }
  private async poll(generation: number, loop: number) {
    let failures = 0;
    while (
      this.visible &&
      generation === this.generation &&
      loop === this.loop &&
      this.data
    ) {
      try {
        const r = await this.client.events(
          this.data.revision,
          this.pollAbort.signal,
        );
        if (generation !== this.generation || loop !== this.loop) return;
        if (this.queue.length && (failures > 0 || this.offline))
          await this.flush();
        if (r.revision > this.data.revision || this.offline) {
          await this.refresh(true);
        }
        if (failures > 0 && this.info) await this.loadMetadata();
        failures = 0;
        if (this.pollingError && this.error === this.pollingError) {
          this.error = null;
          this.emit();
        }
        this.pollingError = null;
      } catch (e) {
        if (
          generation !== this.generation ||
          loop !== this.loop ||
          this.signal.aborted
        )
          return;
        failures++;
        if ((e as ApiError)?.detail === "list_not_found") {
          await this.handle(e, generation);
          return;
        }
        if (failures > 1) {
          this.error = e;
          this.pollingError = e;
          this.emit();
        }
        await this.delay(
          Math.max(
            (e as ApiError)?.retryAfterMs || 0,
            failures === 1 ? 1000 : 5000,
          ),
          this.pollAbort.signal,
        );
      }
    }
  }
  private delay(ms: number, signal: AbortSignal) {
    return new Promise<void>((resolve) => {
      const done = () => {
        clearTimeout(timer);
        signal.removeEventListener("abort", done);
        resolve();
      };
      const timer = setTimeout(done, ms);
      signal.addEventListener("abort", done, { once: true });
    });
  }
  async visibility(visible: boolean) {
    this.visible = visible;
    this.loop++;
    this.pollAbort.abort();
    this.pollAbort = new AbortController();
    if (visible) {
      const generation = this.generation;
      await this.loadMetadata();
      if (generation !== this.generation) return;
      await this.refresh();
      if (generation === this.generation && this.queue.length && !this.offline)
        await this.flush();
      if (generation === this.generation && this.data && this.visible)
        void this.poll(generation, ++this.loop);
    }
  }
  async retry() {
    this.error = null;
    this.emit();
    await this.visibility(true);
  }
  async perform(
    action: (api: ApiClient, signal: AbortSignal) => Promise<unknown>,
    message = "saved",
    undo?: (api: ApiClient, signal: AbortSignal) => Promise<unknown>,
  ): Promise<boolean> {
    if (this.busy) return false;
    const generation = this.generation;
    const api = this.client;
    const signal = this.signal;
    this.busy = true;
    this.error = null;
    this.emit();
    try {
      const r = await action(api, signal);
      if (generation !== this.generation) return false;
      this.message = (r as { skipped?: number })?.skipped
        ? "duplicates"
        : message;
      if ((r as { photo_limit_reached?: boolean })?.photo_limit_reached)
        this.message = "photo_limit";
      this.undo = undo
        ? async () => {
            if (generation !== this.generation) return;
            await this.perform(undo, "restored");
          }
        : null;
      await this.refresh();
      return generation === this.generation;
    } catch (e) {
      if (generation === this.generation && !signal.aborted)
        await this.handle(e, generation);
      return false;
    } finally {
      if (generation === this.generation) {
        this.busy = false;
        this.emit();
      }
    }
  }
  /**
   * Item changes go through the outbox, online too: applied locally at once,
   * stored, then sent in order. Offline they wait for the next connection.
   */
  private enqueue(op: PendingOp) {
    if (!this.prefs.activeCode || !this.server) return false;
    this.queue = enqueue(this.queue, op, !!this.flushing);
    this.persist();
    this.publish();
    void this.flush();
    return true;
  }
  /** Sends the outbox; resolves once it is empty or sending stopped. */
  flush(): Promise<void> {
    if (this.flushing)
      return this.flushing.then(() =>
        this.queue.length && !this.offline ? this.flush() : undefined,
      );
    if (!this.queue.length) return Promise.resolve();
    const generation = this.generation;
    const api = this.client;
    const signal = this.signal;
    const author = this.prefs.author;
    // Confirmed changes go into the server copy at once: the op leaves the
    // queue, the list must not jump back until the next fetch.
    const confirm = (change: (items: Item[]) => Item[]) => {
      if (generation !== this.generation || !this.server) return;
      this.server = { ...this.server, items: change(this.server.items) };
    };
    const put = (item: Item) =>
      confirm((items) =>
        items.some((i) => i.id === item.id)
          ? items.map((i) => (i.id === item.id ? item : i))
          : [...items, item],
      );
    const adapter: OutboxApi = {
      add: async (text, note) => {
        const r = await api.add(
          { text, author, ...(note ? { note } : {}) },
          signal,
        );
        r.created.forEach(put);
        return r;
      },
      edit: async (id, base, text, note) => {
        const item = await api.patchItem(
          id,
          {
            ...(text === undefined ? {} : { text }),
            ...(note === undefined ? {} : { note }),
          },
          signal,
          base,
        );
        put(item);
        return item;
      },
      setDone: async (id, base, done) => {
        const item = await api.patchItem(id, { done }, signal, base);
        put(item);
        return item;
      },
      remove: async (id, base) => {
        const r = await api.removeItem(id, signal, base);
        confirm((items) => items.filter((i) => i.id !== id));
        return r;
      },
      move: async (id, after) => {
        const r = await api.move(id, after, signal);
        confirm((items) => replay(items, [{ t: "move", id, after }], author));
        return r;
      },
    };
    const run = async () => {
      const r = await flush(
        {
          get: () => (generation === this.generation ? this.queue : []),
          set: (queue) => {
            if (generation !== this.generation) return;
            this.queue = queue;
            this.persist();
            this.publish();
          },
        },
        adapter,
      );
      if (generation !== this.generation || signal.aborted) return;
      this.refused.push(...r.refused);
      this.persist();
      if (r.skipped) this.message = "duplicates";
      if (r.stoppedBy) {
        if (isConnectionProblem(r.stoppedBy)) this.offline = true;
        this.publish();
        await this.handle(r.stoppedBy, generation);
        return;
      }
      await this.refresh();
      if (generation !== this.generation || this.offline) return;
      const discarded = this.refused.filter(
        (op) => !satisfied(op, this.server?.items ?? []),
      ).length;
      this.refused = [];
      if (discarded) {
        this.message = "offline_discarded";
        this.messageCount = discarded;
        this.undo = null;
        this.emit();
      }
    };
    this.flushing = run().finally(() => {
      if (generation === this.generation) this.flushing = null;
    });
    return this.flushing;
  }
  private isRemembered(item: Item) {
    return (
      !!item.photo && !!this.data?.photos.some((p) => p.id === item.photo!.id)
    );
  }
  /** note: only for a single item (the dialog disables it for bulk input). */
  async add(text: string, note?: string) {
    const clean = note?.trim();
    if (!text.trim()) return false;
    const queued = this.enqueue({
      t: "add",
      tempId: this.nextTempId--,
      text: text.trim(),
      ...(clean ? { note: clean } : {}),
    });
    if (queued) this.showMessage("added");
    return queued;
  }
  async toggle(item: Item) {
    return this.enqueue({
      t: "done",
      id: item.id,
      base: item.rev ?? 0,
      done: !item.done,
    });
  }
  async edit(item: Item, text: string, persist?: boolean, note?: string) {
    const changed = noteChange(item, note);
    if (persist === undefined || persist === this.isRemembered(item)) {
      const clean = text.trim();
      const changedText = clean !== item.text ? clean : undefined;
      if (changedText === undefined && changed === undefined) return true;
      if (changedText === "" && !item.photo) return false;
      return this.enqueue({
        t: "edit",
        id: item.id,
        base: item.rev ?? 0,
        ...(changedText === undefined ? {} : { text: changedText }),
        ...(changed === undefined ? {} : { note: changed }),
      });
    }
    return this.perform((api, s) =>
      api.patchItem(
        item.id,
        {
          text,
          ...(persist === undefined ? {} : { persist }),
          ...(changed === undefined ? {} : { note: changed }),
        },
        s,
      ),
    );
  }
  async transfer(
    item: Item,
    text: string,
    targetCode: string,
    persist?: boolean,
    note?: string,
  ) {
    const changedNote = noteChange(item, note);
    const target = this.prefs.memberships.find((m) => m.code === targetCode);
    if (!target || targetCode === this.prefs.activeCode) return false;
    const generation = this.generation;
    // getRandomValues also works on self-hosted HTTP origins where randomUUID
    // is unavailable. UUIDs make ambiguous network failures retryable.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const operation = Array.from(bytes, (b) =>
      b.toString(16).padStart(2, "0"),
    ).join("");
    const success = await this.perform(
      async (api, signal) => {
        try {
          return await api.transfer(
            item,
            targetCode,
            text,
            persist,
            operation,
            signal,
            changedNote,
          );
        } catch (error) {
          if (signal.aborted || error instanceof ApiError) throw error;
          // Retry the same operation ID once after a lost response.
          return await api.transfer(
            item,
            targetCode,
            text,
            persist,
            operation,
            signal,
            changedNote,
          );
        }
      },
      "transferred",
      (api, signal) => api.undoTransfer(item.id, targetCode, operation, signal),
    );
    if (success && generation === this.generation) {
      this.messageTarget = target.name;
      this.emit();
    }
    return success;
  }
  private showMessage(
    message: string,
    undo: (() => Promise<void>) | null = null,
  ) {
    this.message = message;
    this.undo = undo;
    this.emit();
  }
  async remove(item: Item) {
    const generation = this.generation;
    if (!this.enqueue({ t: "delete", id: item.id, base: item.rev ?? 0 }))
      return false;
    this.showMessage("removed", async () => {
      if (generation !== this.generation) return;
      this.message = "";
      this.undo = null;
      const pending = this.queue.some(
        (o) => o.t === "delete" && o.id === item.id,
      );
      if (pending) {
        // Not sent yet: just take the removal back.
        this.queue = this.queue.filter(
          (o) => !(o.t === "delete" && o.id === item.id),
        );
        this.persist();
        this.publish();
        return;
      }
      if (item.id < 0) return;
      if (!item.photo) {
        await this.add(displayText(item), item.note ?? undefined);
        const created = this.queue.at(-1);
        if (item.done && created?.t === "add")
          this.queue = enqueue(
            this.queue,
            { t: "done", id: created.tempId, base: 0, done: true },
            !!this.flushing,
          );
        this.persist();
        this.publish();
        this.showMessage("restored");
        return;
      }
      await this.perform(async (api, s) => {
        const r = await api.add(
          {
            text: displayText(item),
            author: item.author,
            ...(item.photo ? { photo_id: item.photo.id } : {}),
            ...(item.note ? { note: item.note } : {}),
          },
          s,
        );
        if (item.done && r.created[0])
          await api.patchItem(r.created[0].id, { done: true }, s);
      }, "restored");
    });
    return true;
  }
  rename(name: string) {
    return this.perform((api, s) => api.rename(name, s));
  }
  /** Removes the done items shown now (each with its base: server wins). */
  async clearDone() {
    const done = this.data?.items.filter((i) => i.done) ?? [];
    if (!done.length || !this.server) return false;
    for (const item of done)
      this.queue = enqueue(
        this.queue,
        { t: "delete", id: item.id, base: item.rev ?? 0 },
        !!this.flushing,
      );
    this.persist();
    this.publish();
    void this.flush();
    this.showMessage("cleared");
    return true;
  }
  /** after: the open item now in front (null = first); temp items stay local. */
  async move(id: number, after: number | null) {
    if (id < 0) {
      this.publish();
      return true;
    }
    const open = (this.data?.items ?? []).filter((i) => !i.done);
    let target = after;
    while (target !== null && target < 0) {
      const at = open.findIndex((i) => i.id === target);
      target = at > 0 ? open[at - 1].id : null;
    }
    return this.enqueue({ t: "move", id, after: target });
  }
  reuse(photo: LibraryPhoto) {
    return this.perform(
      (api, s) => api.add({ photo_id: photo.id, author: this.prefs.author }, s),
      "added",
    );
  }
  renamePhoto(photo: LibraryPhoto, label: string) {
    return this.perform(
      (api, s) => api.renamePhoto(photo.id, label, s),
      "saved",
      (api, s) => api.renamePhoto(photo.id, photo.label, s),
    );
  }
  forgetPhoto(photo: LibraryPhoto) {
    return this.perform(
      (api, s) => api.forgetPhoto(photo.id, s),
      "removed",
      async (api, s) => {
        const live = this.data?.items.find((i) => i.photo?.id === photo.id);
        if (live) {
          await api.patchItem(live.id, { persist: true }, s);
          await api.renamePhoto(photo.id, photo.label, s);
        } else {
          const r = await api.add(
            { photo_id: photo.id, author: this.prefs.author },
            s,
          );
          const item = r.created[0];
          await api.patchItem(item.id, { text: photo.label, persist: true }, s);
          await api.removeItem(item.id, s);
        }
      },
    );
  }
  dispose() {
    this.reset();
    this.listeners.clear();
  }
}
