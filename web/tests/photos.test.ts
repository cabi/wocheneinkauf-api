import { it, expect } from "vitest";
import { fit } from "../src/photos";
it("fits image bounds without upscaling", () => {
  expect(fit(4000, 2000, 1600)).toEqual({ width: 1600, height: 800 });
  expect(fit(2000, 4000, 256)).toEqual({ width: 128, height: 256 });
  expect(fit(12, 20, 256)).toEqual({ width: 12, height: 20 });
});
