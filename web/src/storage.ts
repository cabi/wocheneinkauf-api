import type { Membership, Preferences } from "./model";
import { cleanBase, normalizeCode } from "./links";
export const defaults = (): Preferences => ({
  version: 1,
  author: "",
  language:
    typeof navigator !== "undefined" &&
    navigator.language.toLowerCase().startsWith("de")
      ? "de"
      : "en",
  theme: "system",
  memberships: [],
  activeCode: null,
  recentEmojis: [],
  privacyHash: null,
});
export function remember(p: Preferences, m: Membership): Preferences {
  const code = normalizeCode(m.code);
  if (!code) throw Error("invalid_code");
  const entry = { code, name: m.name };
  const found = p.memberships.some((x) => x.code === code);
  return {
    ...p,
    memberships: found
      ? p.memberships.map((x) => (x.code === code ? entry : x))
      : [...p.memberships, entry],
    activeCode: code,
  };
}
export function forget(p: Preferences, code: string): Preferences {
  const memberships = p.memberships.filter((m) => m.code !== code);
  return {
    ...p,
    memberships,
    activeCode:
      p.activeCode === code ? (memberships[0]?.code ?? null) : p.activeCode,
  };
}
export class StorageStore {
  readonly key: string;
  failed = false;
  constructor(
    base: URL,
    private storage: Pick<Storage, "getItem" | "setItem"> | null,
  ) {
    this.key = "wocheneinkauf:v1:" + cleanBase(base).href;
  }
  load(): Preferences {
    const fallback = defaults();
    try {
      if (!this.storage) throw Error();
      const raw = this.storage.getItem(this.key);
      if (!raw) return fallback;
      const p = JSON.parse(raw);
      if (p.version !== 1 || !Array.isArray(p.memberships)) throw Error();
      let result = {
        ...fallback,
        author: typeof p.author === "string" ? p.author.slice(0, 40) : "",
        language: p.language === "de" ? "de" : "en",
        theme: p.theme === "light" || p.theme === "dark" ? p.theme : "system",
        privacyHash: typeof p.privacyHash === "string" ? p.privacyHash : null,
      } as Preferences;
      for (const m of p.memberships) {
        if (
          typeof m?.code === "string" &&
          typeof m.name === "string" &&
          normalizeCode(m.code)
        )
          result = remember(result, m);
      }
      result.activeCode = result.memberships.some(
        (m) => m.code === p.activeCode,
      )
        ? p.activeCode
        : (result.memberships[0]?.code ?? null);
      result.recentEmojis = Array.isArray(p.recentEmojis)
        ? p.recentEmojis
            .filter((x: unknown) => typeof x === "string")
            .slice(0, 32)
        : [];
      return result;
    } catch {
      this.failed = true;
      return fallback;
    }
  }
  save(value: Preferences): { persisted: boolean } {
    try {
      if (!this.storage) throw Error();
      this.storage.setItem(this.key, JSON.stringify(value));
      return { persisted: true };
    } catch {
      this.failed = true;
      return { persisted: false };
    }
  }
}
