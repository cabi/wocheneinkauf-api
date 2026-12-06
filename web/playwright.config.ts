import { defineConfig } from "@playwright/test";
export default defineConfig({
  workers: 1,
  testDir: "./e2e",
  timeout: 30000,
  use: {
    baseURL: "http://127.0.0.1:8087",
    locale: "de-DE",
    serviceWorkers: "block",
  },
  projects: [
    { name: "chromium", use: { browserName: "chromium" } },
    {
      name: "webkit",
      use: {
        browserName: "webkit",
        launchOptions: process.env.WEB_TEST_WEBKIT
          ? { executablePath: process.env.WEB_TEST_WEBKIT }
          : {},
      },
    },
  ],
  webServer: [
    {
      command: "node test-server.mjs",
      url: "http://127.0.0.1:8087/healthz",
      reuseExistingServer: false,
    },
    {
      command: "node test-server.mjs",
      url: "http://127.0.0.1:8088/einkauf/healthz",
      env: { WEB_TEST_PORT: "8088", WEB_TEST_PREFIX: "/einkauf" },
      reuseExistingServer: false,
    },
    {
      command: "node test-server.mjs",
      url: "http://127.0.0.1:8089/healthz",
      env: { WEB_TEST_PORT: "8089", WEB_TEST_PRIVACY: "on" },
      reuseExistingServer: false,
    },
  ],
});
