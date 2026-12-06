import { spawn } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
const configuredPython = process.env.WEB_TEST_PYTHON || "python3";
const python = configuredPython.includes("/")
  ? resolve(configuredPython)
  : configuredPython;
const data = mkdtempSync(join(tmpdir(), "wocheneinkauf-web-test-"));
const port = process.env.WEB_TEST_PORT || "8087";
const child = spawn(
  python,
  [
    "-m",
    "uvicorn",
    "app.main:app",
    "--host",
    "127.0.0.1",
    "--port",
    port,
    "--no-access-log",
  ],
  {
    cwd: new URL("../", import.meta.url),
    stdio: "inherit",
    env: {
      ...process.env,
      WOCHENEINKAUF_PRIVACY: process.env.WEB_TEST_PRIVACY || "off",
      WOCHENEINKAUF_OPERATOR: "Test Operator",
      WOCHENEINKAUF_CONTACT: "test@example.invalid",
      WOCHENEINKAUF_DB: join(data, "test.db"),
      WOCHENEINKAUF_API_PREFIX: process.env.WEB_TEST_PREFIX || "/",
      WOCHENEINKAUF_RATE_CREATE_PER_HOUR: "0",
      WOCHENEINKAUF_RATE_CREATE_PER_DAY: "0",
      WOCHENEINKAUF_RATE_WRITES_PER_MINUTE: "0",
      WOCHENEINKAUF_RATE_PHOTOS_PER_HOUR: "0",
    },
  },
);
process.on("SIGTERM", () => child.kill("SIGTERM"));
process.on("SIGINT", () => child.kill("SIGINT"));
child.on("exit", (code) => {
  rmSync(data, { recursive: true, force: true });
  process.exit(code || 0);
});
child.on("error", (error) => {
  console.error(error);
  rmSync(data, { recursive: true, force: true });
  process.exit(1);
});
