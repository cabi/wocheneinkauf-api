import type { ListData } from "./model";
import type { PendingOp } from "./outbox";

/** Last server state of a list plus its unsent changes. */
export interface CachedList {
  list: ListData | null;
  /** Unix millis of the fetch list comes from. */
  fetchedAt: number;
  outbox: PendingOp[];
  /** Next temp id (negative, counts down). */
  nextTempId: number;
}

export const emptyCache = (): CachedList => ({
  list: null,
  fetchedAt: 0,
  outbox: [],
  nextTempId: -1,
});

/** Per-list snapshot in this browser only; storage errors mean no cache. */
export class OfflineStore {
  constructor(
    private storeKey: string,
    private storage: Pick<Storage, "getItem" | "setItem" | "removeItem"> | null,
  ) {}
  private key(code: string) {
    return this.storeKey + ":list:" + code;
  }
  load(code: string): CachedList {
    try {
      const raw = this.storage?.getItem(this.key(code));
      if (!raw) return emptyCache();
      const p = JSON.parse(raw);
      if (p?.version !== 1 || !Array.isArray(p.outbox)) return emptyCache();
      const list = p.list;
      return {
        list:
          list && Array.isArray(list.items) && Array.isArray(list.photos)
            ? list
            : null,
        fetchedAt: Number(p.fetchedAt) || 0,
        outbox: p.outbox,
        nextTempId: Number(p.nextTempId) < 0 ? Number(p.nextTempId) : -1,
      };
    } catch {
      return emptyCache();
    }
  }
  save(code: string, cached: CachedList) {
    try {
      this.storage?.setItem(
        this.key(code),
        JSON.stringify({ version: 1, ...cached }),
      );
    } catch {
      /* Quota or blocked storage: no cache then. */
    }
  }
  remove(code: string) {
    try {
      this.storage?.removeItem(this.key(code));
    } catch {
      /* Nothing stored. */
    }
  }
}
