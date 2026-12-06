export type JoinTarget =
  | { kind: "local"; code: string }
  | { kind: "bundle"; token: string }
  | { kind: "external"; url: string }
  | { kind: "invalid" };
export function normalizeCode(raw: string): string | null {
  const s = raw
    .toLowerCase()
    .replace(/[\s-]/g, "")
    .replace(/o/g, "0")
    .replace(/[il]/g, "1");
  return /^[0123456789abcdefghjkmnpqrstvwxyz]{26}$/.test(s) ? s : null;
}
export function normalizeBundle(raw: string): string | null {
  const s = raw.toLowerCase().replace(/[\s-]/g, "");
  return s.startsWith("b") ? normalizeCode(s.slice(1)) : null;
}
export function formatCode(code: string): string {
  return code.match(/.{1,4}/g)!.join("-");
}
export function cleanBase(url: URL): URL {
  const u = new URL(url);
  u.hash = "";
  u.search = "";
  u.pathname = u.pathname.replace(/\/+$/, "") + "/";
  return u;
}
export function safeHttp(raw: string | null): URL | null {
  try {
    if (!raw) return null;
    const u = new URL(raw);
    return /^https?:$/.test(u.protocol) && !u.username && !u.password
      ? cleanBase(u)
      : null;
  } catch {
    return null;
  }
}
export function makeShareLink(base: URL, code: string): string {
  const u = cleanBase(base);
  u.hash = formatCode(code);
  return u.href;
}
export function makeBundleLink(base: URL, token: string): string {
  const u = cleanBase(base);
  u.hash = "b" + token;
  return u.href;
}
export function makeAndroidBundleLink(api: URL, token: string): string {
  return (
    "wocheneinkauf://join?api=" +
    encodeURIComponent(cleanBase(api).href.replace(/\/$/, "")) +
    "#b" +
    token
  );
}
export function makeAndroidLink(api: URL, code: string): string {
  return (
    "wocheneinkauf://join?api=" +
    encodeURIComponent(cleanBase(api).href.replace(/\/$/, "")) +
    "#" +
    formatCode(code)
  );
}
export function parseJoin(
  input: string,
  base: URL,
  shareBase: URL | null,
): JoinTarget {
  const direct = normalizeCode(input.trim());
  if (direct) return { kind: "local", code: direct };
  const candidates = input.match(/https?:\/\/[^\s<>]+/gi) || [];
  for (const raw of candidates) {
    try {
      const u = new URL(raw.replace(/[.,;:!?\)"'”“»«]+$/, ""));
      const fragment = decodeURIComponent(u.hash.slice(1));
      const code = normalizeCode(fragment);
      const token = code ? null : normalizeBundle(fragment);
      if (!code && !token) continue;
      const target = cleanBase(u);
      const local = [base, shareBase]
        .filter(Boolean)
        .some((b) => cleanBase(b!).href === target.href);
      if (!local)
        return {
          kind: "external",
          url: code
            ? makeShareLink(target, code)
            : makeBundleLink(target, token!),
        };
      return code ? { kind: "local", code } : { kind: "bundle", token: token! };
    } catch {
      /* Try the next pasted link. */
    }
  }
  return { kind: "invalid" };
}
