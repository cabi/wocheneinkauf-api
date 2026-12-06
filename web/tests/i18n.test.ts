import { describe, it, expect } from "vitest";
import { ApiError } from "../src/api";
import { shareErrorText, errorText } from "../src/i18n";

describe("shareErrorText", () => {
  it("names a missing list among several", () => {
    const e = new ApiError(404, "list_not_found");
    expect(shareErrorText("de", e)).toBe(
      "Eine der Listen existiert nicht mehr.",
    );
    expect(shareErrorText("en", e)).toBe("One of the lists no longer exists.");
  });
  it("keeps the general error text for other failures", () => {
    for (const e of [
      new ApiError(429, "rate_limited"),
      new ApiError(500, "boom"),
      new TypeError("offline"),
    ])
      expect(shareErrorText("de", e)).toBe(errorText("de", e));
  });
});
