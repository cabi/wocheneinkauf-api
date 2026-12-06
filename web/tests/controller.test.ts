import { it, expect, vi } from "vitest";
import { Controller } from "../src/controller";
import { ApiError } from "../src/api";
import { StorageStore, defaults, remember } from "../src/storage";
const a = "0123456789abcdefghjkmnpqrs",
  b = "1123456789abcdefghjkmnpqrs";
const data = (name: string) => ({ name, items: [], photos: [], revision: 1 });
it("ignores late results and undo after switching sessions", async () => {
  let resolve!: (x: unknown) => void;
  const slow = new Promise((r) => (resolve = r));
  const store = new StorageStore(new URL("https://x/"), null);
  const c = new Controller(new URL("https://x/"), store, ((
    _base: URL,
    code: string | null,
  ) => ({
    list: () => (code === a ? slow : Promise.resolve(data("B"))),
    events: () => new Promise(() => {}),
  })) as any);
  c.prefs = remember(remember(defaults(), { code: a, name: "A" }), {
    code: b,
    name: "B",
  });
  const first = c.activate(a);
  await c.activate(b);
  resolve(data("A"));
  await first;
  expect(c.data?.name).toBe("B");
  expect(c.prefs.activeCode).toBe(b);
  c.dispose();
});
it("does not forget membership for a missing photo", async () => {
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      list: async () => data("A"),
      events: () => new Promise(() => {}),
      removeItem: async () => {
        throw new ApiError(404, "photo not found");
      },
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  await c.activate(a);
  await c.remove({
    id: 1,
    text: "x",
    emoji: null,
    author: null,
    done: false,
    photo: null,
    created_at: 0,
  });
  await c.flush();
  expect(c.prefs.memberships).toHaveLength(1);
  expect(c.pendingCount).toBe(0);
  c.dispose();
});
it("does not save a late join after a different list was activated", async () => {
  let resolve!: (x: unknown) => void;
  const waiting = new Promise((r) => (resolve = r));
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    ((_base: URL, code: string | null) => ({
      list: () => (code === a ? waiting : Promise.resolve(data("B"))),
      events: () => new Promise(() => {}),
    })) as any,
  );
  c.prefs = remember(defaults(), { code: b, name: "B" });
  const join = c.join(a);
  await c.activate(b);
  resolve(data("A"));
  await join;
  expect(c.prefs.activeCode).toBe(b);
  expect(c.prefs.memberships).toHaveLength(1);
  c.dispose();
});
it("pauses polling without changing the session or discarding active drafts", async () => {
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      list: async () => data("A"),
      events: () => new Promise(() => {}),
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  await c.activate(a);
  const generation = c.session;
  await c.visibility(false);
  await c.visibility(true);
  expect(c.session).toBe(generation);
  expect(c.data?.name).toBe("A");
  c.dispose();
});
it("backs off when an event announces a change but the snapshot fetch fails", async () => {
  vi.useFakeTimers();
  const events = vi
    .fn()
    .mockResolvedValueOnce({ revision: 2 })
    .mockImplementation(() => new Promise(() => {}));
  let reads = 0;
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      list: async () => {
        if (reads++ === 0) return data("A");
        throw Error("offline");
      },
      events,
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  await c.activate(a);
  await vi.advanceTimersByTimeAsync(0);
  expect(events).toHaveBeenCalledTimes(1);
  c.dispose();
  vi.useRealTimers();
});

it("reconnects to the active list without changing the editor session", async () => {
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      list: async () => data("A"),
      events: () => new Promise(() => {}),
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  c.info = {
    version: "test",
    api_url: null,
    share_url: null,
    privacy: null,
    words_hash: "x",
  };
  await c.activate(a);
  const session = c.session;
  await c.retry();
  expect(c.session).toBe(session);
  c.dispose();
});
it("clears a connection banner when polling recovers without a list change", async () => {
  vi.useFakeTimers();
  const events = vi
    .fn()
    .mockRejectedValueOnce(Error("offline"))
    .mockRejectedValueOnce(Error("offline"))
    .mockResolvedValueOnce({ revision: 1 })
    .mockImplementation(() => new Promise(() => {}));
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({ list: async () => data("A"), events })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  await c.activate(a);
  await vi.advanceTimersByTimeAsync(1000);
  expect(c.error).not.toBeNull();
  await vi.advanceTimersByTimeAsync(5000);
  expect(c.error).toBeNull();
  c.dispose();
  vi.useRealTimers();
});
it("refreshes privacy and word metadata on foreground without switching sessions", async () => {
  let version = 0;
  const info = vi.fn(async () => ({
    version: "test",
    privacy: { hash: String(version) },
    words_hash: String(version),
    api_url: null,
    share_url: null,
  }));
  const words = vi.fn(async () => ({
    hash: String(version),
    words: [{ word: "Version " + version, emoji: "🛒" }],
  }));
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      info,
      words,
      list: async () => data("A"),
      events: () => new Promise(() => {}),
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  await c.initialize();
  c.acknowledgePrivacy();
  const session = c.session;
  version = 1;
  await c.visibility(false);
  await c.visibility(true);
  expect(c.info?.privacy?.hash).toBe("1");
  expect(c.needsPrivacy).toBe(true);
  expect(c.words[0].word).toBe("Version 1");
  expect(c.session).toBe(session);
  c.dispose();
});
it("moves without changing selection and undo uses original source and target", async () => {
  const requests: {
    source: string | null;
    target: string;
    operation: string;
    action: string;
  }[] = [];
  const item = {
    id: 1,
    text: "Milk",
    emoji: null,
    created_at: 1,
    author: "Alex",
    done: false,
    photo: null,
  };
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    ((_: URL, source: string | null) => ({
      list: async () => data("A"),
      events: () => new Promise(() => {}),
      transfer: async (
        _: unknown,
        target: string,
        text: string,
        _persist: unknown,
        operation: string,
      ) => {
        expect(text).toBe("Shirt");
        requests.push({ source, target, operation, action: "move" });
        return {};
      },
      undoTransfer: async (_: number, target: string, operation: string) => {
        requests.push({ source, target, operation, action: "undo" });
      },
    })) as any,
  );
  c.prefs = remember(remember(defaults(), { code: a, name: "Food" }), {
    code: b,
    name: "Clothes",
  });
  await c.activate(a);
  expect(await c.transfer(item, "Shirt", b)).toBe(true);
  expect(c.prefs.activeCode).toBe(a);
  expect(c.messageTarget).toBe("Clothes");
  await c.undo?.();
  expect(requests).toHaveLength(2);
  expect(requests[0]).toMatchObject({ source: a, target: b, action: "move" });
  expect(requests[1]).toEqual({ ...requests[0], action: "undo" });
  c.dispose();
});
it("failed transfer preserves memberships and leaves no new undo", async () => {
  const item = {
    id: 1,
    text: "Milk",
    emoji: null,
    created_at: 1,
    author: null,
    done: false,
    photo: null,
  };
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({
      list: async () => data("A"),
      events: () => new Promise(() => {}),
      transfer: async () => {
        throw { status: 409, detail: "transfer_duplicate" };
      },
    })) as any,
  );
  c.prefs = remember(remember(defaults(), { code: a, name: "A" }), {
    code: b,
    name: "B",
  });
  await c.activate(a);
  expect(await c.transfer(item, "Milk", b)).toBe(false);
  expect(c.prefs.activeCode).toBe(a);
  expect(c.prefs.memberships).toHaveLength(2);
  expect(c.undo).toBeNull();
  expect(c.error).toMatchObject({ detail: "transfer_duplicate" });
  c.dispose();
});
const c3 = "2123456789abcdefghjkmnpqrs";
it("lists share candidates with the active list first", () => {
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
  );
  c.prefs = remember(remember(defaults(), { code: a, name: "A" }), {
    code: b,
    name: "B",
  });
  expect(c.shareCandidates().map((m) => m.code)).toEqual([b, a]);
  c.dispose();
});
it("uses a plain link for one list and caches bundle links", async () => {
  const createBundle = vi.fn(async () => ({ token: c3 }));
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    (() => ({ createBundle })) as any,
  );
  expect(await c.shareLink([a])).toBe(
    "https://x/#0123-4567-89ab-cdef-ghjk-mnpq-rs",
  );
  expect(await c.shareLink([a, b])).toBe(`https://x/#b${c3}`);
  expect(await c.shareLink([a, b])).toBe(`https://x/#b${c3}`);
  expect(createBundle).toHaveBeenCalledTimes(1);
  c.clearShareCache();
  await c.shareLink([a, b]);
  expect(createBundle).toHaveBeenCalledTimes(2);
  c.dispose();
});
it("hides known lists and joins the selected ones, activating the first", async () => {
  const c = new Controller(
    new URL("https://x/"),
    new StorageStore(new URL("https://x/"), null),
    ((_b: URL, code: string | null) => ({
      bundle: async () => ({
        lists: [
          { code: "0123-4567-89ab-cdef-ghjk-mnpq-rs", name: "A" },
          { code: b, name: "B" },
          { code: c3, name: "C" },
        ],
      }),
      list: async () => data(code === b ? "B" : "C"),
      events: () => new Promise(() => {}),
    })) as any,
  );
  c.prefs = remember(defaults(), { code: a, name: "A" });
  const lists = await c.bundleLists(c3);
  expect(lists.map((x) => x.name)).toEqual(["B", "C"]);
  expect(await c.joinBundle([lists[1]])).toBe(true);
  expect(c.prefs.memberships.map((m) => m.code)).toEqual([a, c3]);
  expect(c.prefs.activeCode).toBe(c3);
  c.dispose();
});
it("rejects an invalid bundle token response", async () => {
  for (const token of [undefined, "bad"]) {
    const c = new Controller(
      new URL("https://x/"),
      new StorageStore(new URL("https://x/"), null),
      (() => ({ createBundle: async () => ({ token }) })) as any,
    );
    await expect(c.shareLink([a, b])).rejects.toMatchObject({
      detail: "invalid_response",
    });
    c.dispose();
  }
});
