import { it, expect } from "vitest";
import { readFileSync } from "node:fs";
import { isPublicRequest, cachePrefix } from "../src/cache-policy";
it("only permits exact shell assets and excludes private requests", () => {
  const base = new URL("https://x/a/");
  const allow = ["", "assets/main-12345678.js"];
  expect(isPublicRequest(new Request("https://x/a/"), base, allow)).toBe(true);
  for (const path of ["list", "images/photo.jpg", "events?since=1", "../b/"])
    expect(isPublicRequest(new Request(new URL(path, base)), base, allow)).toBe(
      false,
    );
  expect(
    isPublicRequest(
      new Request(base, { headers: { "X-Wocheneinkauf-List": "secret" } }),
      base,
      allow,
    ),
  ).toBe(false);
  expect(
    isPublicRequest(
      new Request(base, { method: "POST", body: "x" }),
      base,
      allow,
    ),
  ).toBe(false);
  expect(cachePrefix(base)).not.toBe(cachePrefix(new URL("https://x/b/")));
});
