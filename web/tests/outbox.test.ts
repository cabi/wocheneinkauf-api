import { describe, expect, it } from "vitest";
import {
  enqueue,
  replay,
  pendingIds,
  rebase,
  satisfied,
  flush,
  isConnectionProblem,
  type PendingOp,
  type OutboxApi,
} from "../src/outbox";
import { ApiError } from "../src/api";
import type { Item } from "../src/model";

const item = (id: number, text: string, extra: Partial<Item> = {}): Item => ({
  id,
  text,
  emoji: null,
  created_at: 0,
  author: null,
  done: false,
  photo: null,
  rev: 1,
  ...extra,
});

describe("enqueue", () => {
  it("edits a pending add", () => {
    expect(
      enqueue([{ t: "add", tempId: -1, text: "Milch" }], {
        t: "edit",
        id: -1,
        base: 0,
        text: "Hafermilch",
        note: "1 l",
      }),
    ).toEqual([{ t: "add", tempId: -1, text: "Hafermilch", note: "1 l" }]);
  });
  it("removes the note of a pending add", () => {
    expect(
      enqueue([{ t: "add", tempId: -1, text: "Milch", note: "x" }], {
        t: "edit",
        id: -1,
        base: 0,
        note: "",
      }),
    ).toEqual([{ t: "add", tempId: -1, text: "Milch" }]);
  });
  it("checks off a pending add", () => {
    expect(
      enqueue([{ t: "add", tempId: -1, text: "Milch" }], {
        t: "done",
        id: -1,
        base: 0,
        done: true,
      }),
    ).toEqual([{ t: "add", tempId: -1, text: "Milch", done: true }]);
  });
  it("drops a removed pending add", () => {
    expect(
      enqueue(
        [
          { t: "add", tempId: -1, text: "a" },
          { t: "add", tempId: -2, text: "b" },
        ],
        { t: "delete", id: -1, base: 0 },
      ),
    ).toEqual([{ t: "add", tempId: -2, text: "b" }]);
  });
  it("drops moves of pending adds", () => {
    expect(
      enqueue([{ t: "add", tempId: -1, text: "a" }], {
        t: "move",
        id: -1,
        after: null,
      }),
    ).toEqual([{ t: "add", tempId: -1, text: "a" }]);
  });
  it("merges done keeping the oldest base", () => {
    expect(
      enqueue([{ t: "done", id: 5, base: 3, done: true }], {
        t: "done",
        id: 5,
        base: 4,
        done: false,
      }),
    ).toEqual([{ t: "done", id: 5, base: 3, done: false }]);
  });
  it("merges edits fieldwise", () => {
    expect(
      enqueue([{ t: "edit", id: 5, base: 3, text: "A" }], {
        t: "edit",
        id: 5,
        base: 3,
        note: "n",
      }),
    ).toEqual([{ t: "edit", id: 5, base: 3, text: "A", note: "n" }]);
  });
  it("replaces earlier ops by a delete with the oldest base", () => {
    const q: PendingOp[] = [
      { t: "done", id: 5, base: 3, done: true },
      { t: "move", id: 5, after: null },
      { t: "edit", id: 6, base: 1, text: "x" },
    ];
    expect(enqueue(q, { t: "delete", id: 5, base: 4 })).toEqual([
      { t: "edit", id: 6, base: 1, text: "x" },
      { t: "delete", id: 5, base: 3 },
    ]);
  });
});

describe("replay", () => {
  it("applies ops in order", () => {
    const shown = replay(
      [item(1, "Milch"), item(2, "Brot"), item(3, "Käse")],
      [
        { t: "done", id: 1, base: 1, done: true },
        { t: "delete", id: 2, base: 1 },
        { t: "edit", id: 3, base: 1, note: "alt" },
        { t: "add", tempId: -1, text: "Tomaten, Gurke" },
        { t: "move", id: 3, after: null },
      ],
      "J",
    );
    expect(shown.map((i) => i.id)).toEqual([3, 1, -1]);
    expect(shown[1].done).toBe(true);
    expect(shown[0].note).toBe("alt");
    expect(shown[2]).toMatchObject({
      text: "Tomaten, Gurke",
      author: "J",
      emoji: null,
    });
  });
  it("moves after another item", () => {
    const shown = replay(
      [item(1, "a"), item(2, "b"), item(3, "c")],
      [{ t: "move", id: 1, after: 2 }],
      "J",
    );
    expect(shown.map((i) => i.id)).toEqual([2, 1, 3]);
  });
  it("removes a note with an empty string", () => {
    expect(
      replay(
        [item(1, "a", { note: "x" })],
        [{ t: "edit", id: 1, base: 1, note: "" }],
        "J",
      )[0].note,
    ).toBeNull();
  });
  it("skips ops for items gone on the server", () => {
    expect(
      replay([], [{ t: "done", id: 9, base: 1, done: true }], "J"),
    ).toEqual([]);
  });
});

it("pendingIds excludes deletes", () => {
  expect(
    pendingIds([
      { t: "done", id: 1, base: 1, done: true },
      { t: "delete", id: 2, base: 1 },
      { t: "add", tempId: -1, text: "x" },
    ]),
  ).toEqual(new Set([1, -1]));
});

it("rebase", () => {
  expect(rebase([{ t: "edit", id: 1, base: 3, text: "b" }], 1, 8)).toEqual([
    { t: "edit", id: 1, base: 8, text: "b" },
  ]);
});

it("satisfied", () => {
  const items = [item(1, "Milch", { done: true, note: "1 l", emoji: "🥛" })];
  expect(satisfied({ t: "done", id: 1, base: 0, done: true }, items)).toBe(
    true,
  );
  expect(satisfied({ t: "done", id: 1, base: 0, done: false }, items)).toBe(
    false,
  );
  expect(satisfied({ t: "delete", id: 2, base: 0 }, items)).toBe(true);
  expect(satisfied({ t: "delete", id: 1, base: 0 }, items)).toBe(false);
  expect(
    satisfied(
      { t: "edit", id: 1, base: 0, text: "🥛 Milch", note: "1 l" },
      items,
    ),
  ).toBe(true);
  expect(
    satisfied({ t: "edit", id: 1, base: 0, text: "Hafermilch" }, items),
  ).toBe(false);
  expect(satisfied({ t: "done", id: 9, base: 0, done: true }, items)).toBe(
    false,
  );
});

it("classifies connection problems", () => {
  expect(isConnectionProblem(new TypeError("Failed to fetch"))).toBe(true);
  expect(isConnectionProblem(new ApiError(502, "http_error"))).toBe(true);
  expect(isConnectionProblem(new ApiError(429, "rate"))).toBe(true);
  expect(isConnectionProblem(new ApiError(200, "invalid_response"))).toBe(true);
  expect(isConnectionProblem(new ApiError(409, "item_changed"))).toBe(false);
  expect(isConnectionProblem(new ApiError(404, "list_not_found"))).toBe(false);
  // Not the API's JSON: a proxy answered for a missing server.
  expect(isConnectionProblem(new ApiError(404, "http_error"))).toBe(true);
  expect(isConnectionProblem(new ApiError(413, "http_error"))).toBe(false);
});

async function run(
  queue: PendingOp[],
  api: OutboxApi,
  saved: PendingOp[][] = [],
  during?: (q: PendingOp[]) => PendingOp[],
) {
  let live = queue;
  let first = true;
  const r = await flush(
    {
      get: () => live,
      set: (q) => {
        live = q;
        saved.push(q);
      },
    },
    {
      ...api,
      add: async (text, note) => {
        if (during && first) {
          first = false;
          live = during(live);
        }
        return api.add(text, note);
      },
    },
  );
  return { ...r, queue: live };
}

describe("enqueue while sending", () => {
  it("never changes the op in flight", () => {
    const q: PendingOp[] = [{ t: "done", id: 5, base: 3, done: true }];
    expect(
      enqueue(q, { t: "done", id: 5, base: 3, done: false }, true),
    ).toEqual([
      { t: "done", id: 5, base: 3, done: true },
      { t: "done", id: 5, base: 3, done: false },
    ]);
    expect(enqueue(q, { t: "delete", id: 5, base: 3 }, true)).toEqual([
      { t: "done", id: 5, base: 3, done: true },
      { t: "delete", id: 5, base: 3 },
    ]);
  });
  it("queues changes of an add in flight behind it", () => {
    const q: PendingOp[] = [{ t: "add", tempId: -1, text: "Milch" }];
    const edited = enqueue(
      q,
      { t: "edit", id: -1, base: 0, text: "Hafer" },
      true,
    );
    expect(edited).toEqual([
      ...q,
      { t: "edit", id: -1, base: 0, text: "Hafer" },
    ]);
    expect(enqueue(edited, { t: "move", id: -1, after: null }, true)).toEqual(
      edited,
    );
  });
  it("still merges into later queued adds", () => {
    const q: PendingOp[] = [
      { t: "done", id: 5, base: 3, done: true },
      { t: "add", tempId: -1, text: "Milch" },
    ];
    expect(enqueue(q, { t: "delete", id: -1, base: 0 }, true)).toEqual([q[0]]);
  });
});

describe("flush", () => {
  function fake(fail: (call: string) => unknown = () => null) {
    const calls: string[] = [];
    const call = (c: string) => {
      calls.push(c);
      const e = fail(c);
      if (e) throw e;
    };
    const api: OutboxApi = {
      async add(text) {
        call("add " + text);
        return {
          created: [item(40, text, { rev: 9 })],
          skipped: 0,
          revision: 9,
        };
      },
      async edit(id, base, text) {
        call(`edit ${id}@${base}`);
        return item(id, text ?? "", { rev: base + 1 });
      },
      async setDone(id, base, done) {
        call(`done ${id}@${base}=${done}`);
        return item(id, "", { done, rev: base + 1 });
      },
      async remove(id, base) {
        call(`delete ${id}@${base}`);
      },
      async move(id, after) {
        call(`move ${id}>${after}`);
      },
    };
    return { calls, api };
  }
  it("sends in order and rebases", async () => {
    const { calls, api } = fake();
    const saved: PendingOp[][] = [];
    const r = await run(
      [
        { t: "edit", id: 1, base: 3, text: "a" },
        { t: "done", id: 1, base: 3, done: true },
      ],
      api,
      saved,
    );
    expect(calls).toEqual(["edit 1@3", "done 1@4=true"]);
    expect(r.queue).toEqual([]);
    expect(r.stoppedBy).toBeNull();
    expect(saved[0]).toEqual([{ t: "done", id: 1, base: 4, done: true }]);
  });
  it("checks off a done add after creating it", async () => {
    const { calls, api } = fake();
    await run([{ t: "add", tempId: -1, text: "Milch", done: true }], api);
    expect(calls).toEqual(["add Milch", "done 40@9=true"]);
  });
  it("keeps the follow-up check when the connection drops after the add", async () => {
    const { api } = fake((c) =>
      c.startsWith("done") ? new TypeError("Failed to fetch") : null,
    );
    const r = await run(
      [{ t: "add", tempId: -1, text: "Milch", done: true }],
      api,
    );
    expect(r.queue).toEqual([{ t: "done", id: 40, base: 9, done: true }]);
  });
  it("stops on connection errors", async () => {
    const { api } = fake((c) =>
      c.startsWith("done") ? new TypeError("Failed to fetch") : null,
    );
    const r = await run(
      [
        { t: "edit", id: 1, base: 3, text: "a" },
        { t: "done", id: 2, base: 1, done: true },
      ],
      api,
    );
    expect(r.queue).toEqual([{ t: "done", id: 2, base: 1, done: true }]);
    expect(r.stoppedBy).toBeInstanceOf(TypeError);
  });
  it("drops refused ops and continues", async () => {
    const { calls, api } = fake((c) =>
      c.startsWith("edit") ? new ApiError(409, "item_changed") : null,
    );
    const r = await run(
      [
        { t: "edit", id: 1, base: 3, text: "a" },
        { t: "delete", id: 2, base: 1 },
      ],
      api,
    );
    expect(r.refused).toEqual([{ t: "edit", id: 1, base: 3, text: "a" }]);
    expect(r.queue).toEqual([]);
    expect(calls.at(-1)).toBe("delete 2@1");
  });
  it("applies changes made while an add was sent to the created item", async () => {
    const { calls, api } = fake();
    const r = await run(
      [{ t: "add", tempId: -1, text: "Milch" }],
      api,
      [],
      (q) => enqueue(q, { t: "done", id: -1, base: 0, done: true }, true),
    );
    expect(calls).toEqual(["add Milch", "done 40@9=true"]);
    expect(r.queue).toEqual([]);
  });
  it("drops follow-ups of a refused add", async () => {
    const { api } = fake((c) =>
      c.startsWith("add") ? new ApiError(400, "empty text") : null,
    );
    const r = await run(
      [
        { t: "add", tempId: -1, text: "x" },
        { t: "done", id: -1, base: 0, done: true },
        { t: "delete", id: 7, base: 1 },
      ],
      api,
    );
    expect(r.refused).toHaveLength(1);
    expect(r.queue).toEqual([]);
  });
  it("counts skipped duplicates", async () => {
    const { api } = fake();
    api.add = async () => ({ created: [], skipped: 1, revision: 1 });
    const r = await run([{ t: "add", tempId: -1, text: "Milch" }], api);
    expect(r.skipped).toBe(1);
  });
  it("stops on list_not_found", async () => {
    const { api } = fake(() => new ApiError(404, "list_not_found"));
    const r = await run([{ t: "delete", id: 2, base: 1 }], api);
    expect(r.queue).toHaveLength(1);
    expect(r.stoppedBy).toMatchObject({ detail: "list_not_found" });
  });
});
