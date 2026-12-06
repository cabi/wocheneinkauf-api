import { defineConfig } from "vitest/config";
export default defineConfig({
  base: "./",
  build: { outDir: "../app/web", emptyOutDir: true, target: "safari16" },
  test: { include: ["tests/**/*.test.ts"] },
});
