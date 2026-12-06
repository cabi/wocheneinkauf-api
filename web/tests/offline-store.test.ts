import { expect, it } from "vitest";
import {
  OfflineStore,
  emptyCache,
  type CachedList,
} from "../src/offline-store";

function memory() {
  const map = new Map<string, string>();
  return {
    map,
    getItem: (k: string) => map.get(k) ?? null,
    setItem: (k: string, v: string) => void map.set(k, v),
    removeItem: (k: string) => void map.delete(k),
  };
}

const cached: CachedList = {
  list: {
    name: "L",
    items: [
      {
        id: 1,
        text: "Milch",
        emoji: "🥛",
        created_at: 1,
        author: null,
        done: false,
        photo: null,
        rev: 3,
      },
    ],
    photos: [],
    revision: 7,
  },
  fetchedAt: 1000,
  outbox: [
    { t: "add", tempId: -1, text: "Brot" },
    { t: "done", id: 1, base: 3, done: true },
  ],
  nextTempId: -2,
};

it("round-trips per list code", () => {
  const storage = memory();
  const store = new OfflineStore("k", storage);
  store.save("abc", cached);
  expect(new OfflineStore("k", storage).load("abc")).toEqual(cached);
  expect(store.load("other")).toEqual(emptyCache());
  expect([...storage.map.keys()]).toEqual(["k:list:abc"]);
});

it("treats broken or foreign data as empty", () => {
  const storage = memory();
  storage.setItem("k:list:abc", "{broken");
  expect(new OfflineStore("k", storage).load("abc")).toEqual(emptyCache());
  storage.setItem("k:list:abc", JSON.stringify({ version: 2, outbox: [] }));
  expect(new OfflineStore("k", storage).load("abc")).toEqual(emptyCache());
});

it("ignores storage errors and removes entries", () => {
  const failing = {
    getItem: () => {
      throw Error("blocked");
    },
    setItem: () => {
      throw Error("quota");
    },
    removeItem: () => {
      throw Error("blocked");
    },
  };
  const broken = new OfflineStore("k", failing);
  expect(() => broken.save("abc", cached)).not.toThrow();
  expect(broken.load("abc")).toEqual(emptyCache());
  expect(() => broken.remove("abc")).not.toThrow();
  const storage = memory();
  const store = new OfflineStore("k", storage);
  store.save("abc", cached);
  store.remove("abc");
  expect(store.load("abc")).toEqual(emptyCache());
  expect(new OfflineStore("k", null).load("abc")).toEqual(emptyCache());
});
