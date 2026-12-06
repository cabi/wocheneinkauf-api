import { afterEach, expect, it } from "vitest";
import { Controller } from "../src/controller";
import { ApiError } from "../src/api";
import { OfflineStore } from "../src/offline-store";
import { StorageStore, defaults, remember } from "../src/storage";
import type { Item } from "../src/model";

const code = "0123456789abcdefghjkmnpqrs";

function memory() {
  const map = new Map<string, string>();
  return {
    getItem: (k: string) => map.get(k) ?? null,
    setItem: (k: string, v: string) => void map.set(k, v),
    removeItem: (k: string) => void map.delete(k),
  };
}

/** A tiny server: revisions like the real one, switchable offline. */
class FakeServer {
  online = true;
  /** Off behind a reverse proxy: every request gets the proxy's plain 404. */
  proxyOnly = false;
  revision = 1;
  nextId = 1;
  items: Item[] = [];
  calls: string[] = [];
  private check(call: string) {
    this.calls.push(call);
    if (!this.online) throw new TypeError("Failed to fetch");
    if (this.proxyOnly) throw new ApiError(404, "http_error");
  }
  seed(text: string, extra: Partial<Item> = {}) {
    const item: Item = {
      id: this.nextId++,
      text,
      emoji: null,
      created_at: 0,
      author: "A",
      done: false,
      photo: null,
      note: null,
      rev: ++this.revision,
      ...extra,
    };
    this.items.push(item);
    return item;
  }
  change(id: number, change: Partial<Item>) {
    const i = this.items.findIndex((x) => x.id === id);
    this.items[i] = { ...this.items[i], ...change, rev: ++this.revision };
  }
  client() {
    return {
      list: async () => {
        this.check("list");
        return {
          name: "L",
          items: structuredClone(this.items),
          photos: [],
          revision: this.revision,
        };
      },
      events: () => new Promise(() => {}),
      info: async () => ({
        version: "t",
        api_url: null,
        share_url: null,
        privacy: null,
        words_hash: "",
      }),
      add: async (p: { text: string; note?: string }) => {
        this.check("add " + p.text);
        if (this.items.some((i) => !i.done && i.text === p.text))
          return { created: [], skipped: 1, revision: this.revision };
        const item = this.seed(p.text, { note: p.note ?? null });
        return { created: [item], skipped: 0, revision: this.revision };
      },
      patchItem: async (
        id: number,
        p: Partial<Item>,
        _s?: AbortSignal,
        base?: number,
      ) => {
        this.check(`patch ${id}${base === undefined ? "" : "@" + base}`);
        const item = this.items.find((i) => i.id === id);
        if (!item) throw new ApiError(404, "item not found");
        if (base !== undefined && item.rev !== base)
          throw new ApiError(409, "item_changed");
        this.change(id, p);
        return this.items.find((i) => i.id === id)!;
      },
      removeItem: async (id: number, _s?: AbortSignal, base?: number) => {
        this.check(`delete ${id}@${base}`);
        const item = this.items.find((i) => i.id === id);
        if (!item) throw new ApiError(404, "item not found");
        if (base !== undefined && item.rev !== base)
          throw new ApiError(409, "item_changed");
        this.items = this.items.filter((i) => i.id !== id);
        this.revision++;
        return { ok: true };
      },
      move: async (id: number, after: number | null) => {
        this.check(`move ${id}>${after}`);
        return { ok: true };
      },
    };
  }
}

let controllers: Controller[] = [];
afterEach(() => {
  controllers.forEach((c) => c.dispose());
  controllers = [];
});

function setup(server: FakeServer, storage = memory()) {
  const base = new URL("https://x/");
  const store = new StorageStore(base, null);
  const offline = new OfflineStore("k", storage);
  const c = new Controller(
    base,
    store,
    (() => server.client()) as any,
    offline,
  );
  c.prefs = remember({ ...defaults(), author: "J" }, { code, name: "L" });
  controllers.push(c);
  return { c, offline, storage };
}

const text = (c: Controller) => c.data?.items.map((i) => i.text);

it("shows the cached list when the server is unreachable", async () => {
  const server = new FakeServer();
  server.seed("Milch");
  const { c, storage } = setup(server);
  await c.activate(code);
  server.online = false;
  const again = setup(server, storage).c;
  await again.activate(code);
  expect(text(again)).toEqual(["Milch"]);
  expect(again.offline).toBe(true);
  expect(again.cachedAt).toBeGreaterThan(0);
});

it("queues offline changes, marks them and syncs them in order", async () => {
  const server = new FakeServer();
  const milch = server.seed("Milch");
  server.seed("Brot");
  const { c, offline } = setup(server);
  await c.activate(code);
  server.online = false;
  await c.refresh();
  await c.toggle(c.data!.items[0]);
  await c.add("Käse");
  await c.remove(c.data!.items.find((i) => i.text === "Brot")!);
  await c.flush();
  expect(text(c)).toEqual(["Milch", "Käse"]);
  expect(c.data!.items[0].done).toBe(true);
  expect(c.isUnsynced(c.data!.items[0])).toBe(true);
  expect(c.isUnsynced(c.data!.items[1])).toBe(true);
  expect(offline.load(code).outbox).toHaveLength(3);
  server.online = true;
  server.calls = [];
  await c.retry();
  await c.flush();
  expect(server.calls).toEqual([
    "list",
    `patch ${milch.id}@${milch.rev}`,
    "add Käse",
    "delete 2@3",
    "list",
  ]);
  expect(c.pendingCount).toBe(0);
  expect(c.offline).toBe(false);
  expect(server.items.map((i) => [i.text, i.done])).toEqual([
    ["Milch", true],
    ["Käse", false],
  ]);
  expect(offline.load(code).outbox).toEqual([]);
});

it("server wins: a changed item discards the offline change with a message", async () => {
  const server = new FakeServer();
  const milch = server.seed("Milch");
  const { c } = setup(server);
  await c.activate(code);
  server.online = false;
  await c.refresh();
  await c.toggle(c.data!.items[0]);
  server.online = true;
  server.change(milch.id, { text: "Hafermilch" });
  await c.retry();
  await c.flush();
  expect(text(c)).toEqual(["Hafermilch"]);
  expect(c.data!.items[0].done).toBe(false);
  expect(c.message).toBe("offline_discarded");
  expect(c.messageCount).toBe(1);
});

it("no message when the server already shows the same result", async () => {
  const server = new FakeServer();
  const milch = server.seed("Milch");
  const { c } = setup(server);
  await c.activate(code);
  server.online = false;
  await c.refresh();
  await c.toggle(c.data!.items[0]);
  server.online = true;
  server.change(milch.id, { done: true });
  await c.retry();
  await c.flush();
  expect(c.data!.items[0].done).toBe(true);
  expect(c.message).not.toBe("offline_discarded");
});

it("offline adds get temp ids and are sent once", async () => {
  const server = new FakeServer();
  const { c } = setup(server);
  await c.activate(code);
  server.online = false;
  await c.refresh();
  await c.add("Milch");
  await c.flush();
  expect(c.data!.items.map((i) => i.id)).toEqual([-1]);
  server.online = true;
  await c.retry();
  await c.flush();
  expect(server.calls.filter((x) => x.startsWith("add"))).toEqual([
    "add Milch",
    "add Milch",
  ]);
  expect(server.items).toHaveLength(1);
  expect(c.data!.items.map((i) => i.id)).toEqual([server.items[0].id]);
});

it("undo of an unsent removal takes it back without a request", async () => {
  const server = new FakeServer();
  server.seed("Milch");
  const { c } = setup(server);
  await c.activate(code);
  server.online = false;
  await c.refresh();
  await c.remove(c.data!.items[0]);
  await c.flush();
  expect(text(c)).toEqual([]);
  server.calls = [];
  await c.undo!();
  expect(text(c)).toEqual(["Milch"]);
  expect(c.pendingCount).toBe(0);
  expect(server.calls).toEqual([]);
});

it("leaving forgets the cached list", async () => {
  const server = new FakeServer();
  server.seed("Milch");
  const { c, offline } = setup(server);
  await c.activate(code);
  expect(offline.load(code).list).not.toBeNull();
  await c.leave();
  expect(offline.load(code).list).toBeNull();
});

it("a proxy answering for the missing server means offline", async () => {
  const server = new FakeServer();
  server.seed("Milch");
  const { c } = setup(server);
  await c.activate(code);
  server.proxyOnly = true;
  await c.refresh();
  expect(c.offline).toBe(true);
  await c.add("Käse");
  await c.flush();
  expect(text(c)).toEqual(["Milch", "Käse"]);
  expect(c.isUnsynced(c.data!.items[1])).toBe(true);
  expect(c.pendingCount).toBe(1);
  server.proxyOnly = false;
  await c.retry();
  await c.flush();
  expect(c.pendingCount).toBe(0);
  expect(server.items.map((i) => i.text)).toEqual(["Milch", "Käse"]);
});

it("a list opened offline without cache still takes changes", async () => {
  const server = new FakeServer();
  server.seed("Milch");
  server.proxyOnly = true;
  const { c } = setup(server);
  await c.activate(code);
  expect(c.offline).toBe(true);
  expect(c.cachedAt).toBe(0);
  await c.add("Käse");
  await c.flush();
  expect(text(c)).toEqual(["Käse"]);
  expect(c.isUnsynced(c.data!.items[0])).toBe(true);
  server.proxyOnly = false;
  await c.retry();
  await c.flush();
  expect(text(c)).toEqual(["Milch", "Käse"]);
  expect(c.pendingCount).toBe(0);
});
