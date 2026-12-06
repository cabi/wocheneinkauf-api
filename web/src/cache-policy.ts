export function cachePrefix(base: URL): string {
  return "wocheneinkauf-shell:" + base.href + ":";
}
export function isPublicRequest(
  request: Request,
  base: URL,
  allow: string[],
): boolean {
  if (request.method !== "GET" || request.headers.has("X-Wocheneinkauf-List"))
    return false;
  const url = new URL(request.url);
  return (
    !url.search &&
    url.origin === base.origin &&
    allow.some((path) => new URL(path, base).href === url.href)
  );
}
