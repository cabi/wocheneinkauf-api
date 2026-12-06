import { it, expect, vi } from "vitest";
import { SessionImages } from "../src/image-cache";
it("releases full-size viewer URLs when closed and reloads them on next open", async () => {
  const image = vi.fn(async () => new Blob(["image"]));
  const create = vi.spyOn(URL, "createObjectURL").mockReturnValue("blob:test");
  const revoke = vi.spyOn(URL, "revokeObjectURL").mockImplementation(() => {});
  const cache = new SessionImages({ image } as any);
  await cache.get("test.jpg", "full");
  cache.release("test.jpg", "full");
  await Promise.resolve();
  expect(revoke).toHaveBeenCalledWith("blob:test");
  await cache.get("test.jpg", "full");
  expect(image).toHaveBeenCalledTimes(2);
  cache.dispose();
  create.mockRestore();
  revoke.mockRestore();
});
