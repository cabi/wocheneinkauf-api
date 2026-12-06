import { describe, it, expect } from "vitest";
import {
  normalizeCode,
  formatCode,
  parseJoin,
  makeShareLink,
  normalizeBundle,
  makeBundleLink,
  makeAndroidBundleLink,
} from "../src/links";
import { StorageStore, defaults, remember, forget } from "../src/storage";
import { suggestWords, searchEmoji, recentEmoji } from "../src/suggestions";
const code = "0123456789abcdefghjkmnpqrs";
describe("codes and links", () => {
  it("normalizes and validates Crockford codes", () => {
    expect(normalizeCode("O123-4567-89AB-CDEF-GHJK-MNPQ-RS")).toBe(code);
    expect(normalizeCode("bad")).toBeNull();
    expect(formatCode(code)).toBe("0123-4567-89ab-cdef-ghjk-mnpq-rs");
  });
  it("separates foreign instances and aliases", () => {
    const b = new URL("https://x/a/");
    expect(parseJoin(`Join https://x/a/#${code}`, b, null)).toEqual({
      kind: "local",
      code,
    });
    expect(parseJoin(`https://x/b/#${code}`, b, null).kind).toBe("external");
    expect(parseJoin(`https://s/#${code}`, b, new URL("https://s/"))).toEqual({
      kind: "local",
      code,
    });
    expect(parseJoin(`javascript:evil#${code}`, b, null).kind).toBe("invalid");
    expect(new URL(makeShareLink(b, code)).search).toBe("");
  });
  it("decodes fragments and strips messenger punctuation", () => {
    expect(
      parseJoin(
        `Link: https://x/#${encodeURIComponent(formatCode(code))}).`,
        new URL("https://x/"),
        null,
      ),
    ).toEqual({ kind: "local", code });
  });
});
describe("storage", () => {
  it("isolates paths, preserves selections, handles corruption", () => {
    const m = new Map<string, string>();
    const s = {
      getItem: (k: string) => m.get(k) || null,
      setItem: (k: string, v: string) => m.set(k, v),
    };
    const a = new StorageStore(new URL("https://x/a/"), s);
    const b = new StorageStore(new URL("https://x/b/"), s);
    let p = remember(defaults(), { code, name: "A" });
    p = remember(p, { code, name: "Renamed" });
    expect(p.memberships).toHaveLength(1);
    a.save(p);
    expect(a.load().activeCode).toBe(code);
    expect(b.load().memberships).toEqual([]);
    expect(forget(p, code).activeCode).toBeNull();
    s.setItem(a.key, "{");
    expect(a.load().memberships).toEqual([]);
  });
  it("keeps a chosen theme and falls back to system", () => {
    const m = new Map<string, string>();
    const store = new StorageStore(new URL("https://x/"), {
      getItem: (k: string) => m.get(k) || null,
      setItem: (k: string, v: string) => m.set(k, v),
    });
    expect(store.load().theme).toBe("system");
    store.save({ ...defaults(), theme: "dark" });
    expect(store.load().theme).toBe("dark");
    m.set(store.key, JSON.stringify({ ...defaults(), theme: "sepia" }));
    expect(store.load().theme).toBe("system");
  });
  it("reports storage failure without changing caller data", () => {
    const s = new StorageStore(new URL("https://x/"), {
      getItem: () => {
        throw Error();
      },
      setItem: () => {
        throw Error();
      },
    });
    const p = remember(defaults(), { code, name: "A" });
    expect(s.save(p).persisted).toBe(false);
    expect(p.memberships).toHaveLength(1);
  });
});
describe("suggestions", () => {
  const words = [
    { word: "Käse", emoji: "🧀" },
    { word: "Rote Paprika", emoji: "🫑" },
    { word: "Milch", emoji: "🥛" },
  ];
  it("matches folded prefixes of every word and bulk tail", () => {
    expect(suggestWords("Tomaten, ka", words)[0].word).toBe("Käse");
    expect(suggestWords("ro pa", words)[0].word).toBe("Rote Paprika");
    expect(suggestWords("k", words)).toEqual([]);
    expect(
      suggestWords(
        "aa",
        Array.from({ length: 12 }, (_, i) => ({ word: "aa" + i, emoji: "" })),
      ),
    ).toHaveLength(8);
  });
  it("bounds unique recent emojis", () => {
    expect(
      recentEmoji(
        "x",
        Array.from({ length: 40 }, (_, i) => "" + i),
      ),
    ).toHaveLength(32);
    expect(recentEmoji("x", ["x", "y"])).toEqual(["x", "y"]);
  });
});
describe("bundle links", () => {
  const token = "0123456789abcdefghjkmnpqrs";
  it("parses #b<token> as bundle, distinct from codes", () => {
    const b = new URL("https://x/a/");
    expect(parseJoin(`https://x/a/#b${token}`, b, null)).toEqual({
      kind: "bundle",
      token,
    });
    expect(parseJoin(`https://x/a/#B${token.toUpperCase()}`, b, null)).toEqual({
      kind: "bundle",
      token,
    });
    expect(parseJoin(`https://y/#b${token}`, b, null)).toEqual({
      kind: "external",
      url: `https://y/#b${token}`,
    });
    expect(normalizeBundle(token)).toBeNull();
    expect(normalizeCode(`b${token}`)).toBeNull();
  });
  it("builds bundle and Android links", () => {
    expect(makeBundleLink(new URL("https://x/a"), token)).toBe(
      `https://x/a/#b${token}`,
    );
    expect(makeAndroidBundleLink(new URL("https://x/a/"), token)).toBe(
      `wocheneinkauf://join?api=${encodeURIComponent("https://x/a")}#b${token}`,
    );
  });
});
