import { ApiError } from "./api";
import type { AddResult, Item } from "./model";
import { displayText } from "./model";

/**
 * Item changes not confirmed by the server yet, in order. Every item change
 * goes through this queue, online too. Temp ids of offline adds are negative;
 * edit/done/delete carry the item's rev the user saw as `base` (the server
 * refuses the change when the item changed since: server wins).
 */
export type PendingOp =
  | { t: "add"; tempId: number; text: string; note?: string; done?: boolean }
  /** text/note missing = unchanged; note "" = remove. */
  | { t: "edit"; id: number; base: number; text?: string; note?: string }
  | { t: "done"; id: number; base: number; done: boolean }
  | { t: "delete"; id: number; base: number }
  /** after: server ids only, null = to the top. */
  | { t: "move"; id: number; after: number | null };

export function itemId(op: PendingOp): number {
  return op.t === "add" ? op.tempId : op.id;
}

function baseOf(op: PendingOp): number | undefined {
  return op.t === "edit" || op.t === "done" || op.t === "delete"
    ? op.base
    : undefined;
}

function lastIndex(queue: PendingOp[], test: (op: PendingOp) => boolean) {
  for (let i = queue.length - 1; i >= 0; i--) if (test(queue[i])) return i;
  return -1;
}

/**
 * Adds op, merged with earlier ops of the same item. locked: queue[0] is
 * being sent and stays as it is; ops for an add in flight are queued behind
 * it and applied to its created items afterwards (see flush).
 */
export function enqueue(
  queue: PendingOp[],
  op: PendingOp,
  locked = false,
): PendingOp[] {
  if (locked && queue.length) {
    const [head, ...rest] = queue;
    if (head.t === "add" && head.tempId === itemId(op))
      return op.t === "move" ? queue : [head, ...merge(rest, op)];
    return [head, ...enqueue(rest, op)];
  }
  const id = itemId(op);
  if (
    id < 0 &&
    op.t !== "add" &&
    queue.some((o) => o.t === "add" && o.tempId === id)
  )
    return intoAdd(queue, op);
  return op.t === "move" && id < 0 ? queue : merge(queue, op);
}

/** A change of a queued add changes the add itself. */
function intoAdd(queue: PendingOp[], op: PendingOp): PendingOp[] {
  const id = itemId(op);
  switch (op.t) {
    case "delete":
      return queue.filter((o) => itemId(o) !== id);
    case "edit":
      return queue.map((o) => {
        if (o.t !== "add" || o.tempId !== id) return o;
        const next = {
          ...o,
          ...(op.text === undefined ? {} : { text: op.text }),
        };
        if (op.note === undefined) return next;
        if (op.note) return { ...next, note: op.note };
        delete next.note;
        return next;
      });
    case "done":
      return queue.map((o) =>
        o.t === "add" && o.tempId === id ? { ...o, done: op.done } : o,
      );
    default:
      return queue;
  }
}

/** Consecutive done/edit ops merge; a delete replaces the item's earlier ops. */
function merge(queue: PendingOp[], op: PendingOp): PendingOp[] {
  const id = itemId(op);
  switch (op.t) {
    case "delete": {
      const earlier = queue.filter((o) => itemId(o) === id);
      const base = earlier.map(baseOf).find((b) => b !== undefined) ?? op.base;
      return [...queue.filter((o) => itemId(o) !== id), { ...op, base }];
    }
    case "done": {
      const i = lastIndex(queue, (o) => o.t === "done" && o.id === id);
      if (i < 0) return [...queue, op];
      const next = [...queue];
      next[i] = { ...(next[i] as typeof op), done: op.done };
      return next;
    }
    case "edit": {
      const i = lastIndex(queue, (o) => o.t === "edit" && o.id === id);
      if (i < 0) return [...queue, op];
      const old = queue[i] as typeof op;
      const next = [...queue];
      next[i] = {
        ...old,
        ...(op.text === undefined ? {} : { text: op.text }),
        ...(op.note === undefined ? {} : { note: op.note }),
      };
      return next;
    }
    default:
      return [...queue, op];
  }
}

/** What the list shows: the server state with the queue applied on top. */
export function replay(
  items: Item[],
  queue: PendingOp[],
  author: string,
): Item[] {
  const list = [...items];
  for (const op of queue) {
    const i = list.findIndex((x) => x.id === itemId(op));
    switch (op.t) {
      case "add":
        list.push({
          id: op.tempId,
          text: op.text,
          emoji: null,
          created_at: 0,
          author: author || null,
          done: !!op.done,
          photo: null,
          note: op.note ?? null,
          rev: 0,
        });
        break;
      case "edit":
        if (i >= 0)
          list[i] = {
            ...list[i],
            ...(op.text === undefined ? {} : { text: op.text }),
            ...(op.note === undefined ? {} : { note: op.note || null }),
          };
        break;
      case "done":
        if (i >= 0) list[i] = { ...list[i], done: op.done };
        break;
      case "delete":
        if (i >= 0) list.splice(i, 1);
        break;
      case "move":
        if (i >= 0) {
          const [moved] = list.splice(i, 1);
          if (op.after === null) list.unshift(moved);
          else {
            const at = list.findIndex((x) => x.id === op.after);
            list.splice(at >= 0 ? at + 1 : i, 0, moved);
          }
        }
        break;
    }
  }
  return list;
}

/** Items showing local changes (removed ones are not shown at all). */
export function pendingIds(queue: PendingOp[]): Set<number> {
  return new Set(queue.filter((o) => o.t !== "delete").map(itemId));
}

/** After the server confirmed a change of id: later ops build on rev. */
export function rebase(
  queue: PendingOp[],
  id: number,
  rev: number,
): PendingOp[] {
  return queue.map((o) =>
    (o.t === "edit" || o.t === "done" || o.t === "delete") && o.id === id
      ? { ...o, base: rev }
      : o,
  );
}

/** A refused op whose goal the server state already shows (no message needed). */
export function satisfied(op: PendingOp, items: Item[]): boolean {
  const item = items.find((x) => x.id === itemId(op));
  switch (op.t) {
    case "delete":
      return !item;
    case "done":
      return !!item && item.done === op.done;
    case "edit":
      return (
        !!item &&
        (op.text === undefined ||
          op.text.trim() === item.text ||
          op.text.trim() === displayText(item)) &&
        (op.note === undefined ||
          (op.note.trim() || null) === (item.note ?? null))
      );
    default:
      return true;
  }
}

/**
 * No answer or no usable answer: keep the change and retry later. Every API
 * error carries a JSON detail; "http_error" means a proxy answered for a
 * missing server, whatever the status (413 keeps its meaning).
 */
export function isConnectionProblem(e: unknown): boolean {
  if (!(e instanceof ApiError)) return true;
  return (
    e.status === 0 ||
    e.status === 429 ||
    e.status >= 500 ||
    e.detail === "invalid_response" ||
    (e.detail === "http_error" && e.status !== 413)
  );
}

/** The server refused the op for good: drop it (server wins). */
export function isRefusal(e: unknown): boolean {
  return (
    e instanceof ApiError &&
    !isConnectionProblem(e) &&
    e.status >= 400 &&
    e.status < 500 &&
    e.detail !== "list_not_found"
  );
}

export interface OutboxApi {
  add(text: string, note?: string): Promise<AddResult>;
  edit(id: number, base: number, text?: string, note?: string): Promise<Item>;
  setDone(id: number, base: number, done: boolean): Promise<Item>;
  remove(id: number, base: number): Promise<unknown>;
  move(id: number, after: number | null): Promise<unknown>;
}

/** The live queue: changes may be appended while an op is being sent. */
export interface QueueAccess {
  get(): PendingOp[];
  set(queue: PendingOp[]): void;
}

export interface FlushResult {
  /** Refused ops; count the ones not satisfied() after the next fetch. */
  refused: PendingOp[];
  skipped: number;
  /** null = queue sent; else the error that stopped sending (op stays queued). */
  stoppedBy: unknown;
}

/** Ops queued for a temp id while its add was sent now apply to the created items. */
function mapCreated(
  queue: PendingOp[],
  tempId: number,
  created: Item[],
): PendingOp[] {
  return queue.flatMap((o): PendingOp[] => {
    if (itemId(o) !== tempId || o.t === "add") return [o];
    switch (o.t) {
      case "edit":
      case "done":
      case "delete":
        return created.map((c) => ({ ...o, id: c.id, base: c.rev ?? 0 }));
      default:
        return [];
    }
  });
}

/**
 * Sends the queue in order, always its first op. Stops at the first error
 * that is no refusal (connection, 5xx, 429, list gone): that op and the rest
 * stay queued. Callers enqueue with locked=true meanwhile, so the op being
 * sent is never changed.
 */
export async function flush(
  access: QueueAccess,
  api: OutboxApi,
): Promise<FlushResult> {
  const refused: PendingOp[] = [];
  let skipped = 0;
  for (let op = access.get()[0]; op; op = access.get()[0]) {
    try {
      switch (op.t) {
        case "add": {
          const r = await api.add(op.text, op.note);
          skipped += r.skipped;
          const follow: PendingOp[] = op.done
            ? r.created.map((c) => ({
                t: "done",
                id: c.id,
                base: c.rev ?? 0,
                done: true,
              }))
            : [];
          access.set([
            ...follow,
            ...mapCreated(access.get().slice(1), op.tempId, r.created),
          ]);
          continue;
        }
        case "edit": {
          const r = await api.edit(op.id, op.base, op.text, op.note);
          access.set(rebase(access.get().slice(1), op.id, r.rev ?? 0));
          continue;
        }
        case "done": {
          const r = await api.setDone(op.id, op.base, op.done);
          access.set(rebase(access.get().slice(1), op.id, r.rev ?? 0));
          continue;
        }
        case "delete":
          await api.remove(op.id, op.base);
          break;
        case "move":
          await api.move(op.id, op.after);
          break;
      }
    } catch (e) {
      if (!isRefusal(e)) return { refused, skipped, stoppedBy: e };
      refused.push(op);
      // Follow-ups of a refused add have no item to apply to.
      if (op.t === "add") {
        const tempId = op.tempId;
        access.set(
          access.get().filter((o, i) => i === 0 || itemId(o) !== tempId),
        );
      }
    }
    access.set(access.get().slice(1));
  }
  return { refused, skipped, stoppedBy: null };
}
