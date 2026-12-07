import { readFile, writeFile, readdir, mkdir } from "node:fs/promises";
import { createHash } from "node:crypto";
import { Resvg } from "@resvg/resvg-js";
import { transformWithEsbuild } from "vite";
const out = new URL("../app/web/", import.meta.url);
// Not "icons/": the Apache of Debian and Ubuntu ships a global `Alias /icons/`
// that takes /icons/* away from the application, and a .htaccess cannot undo it.
await mkdir(new URL("app-icons/", out), { recursive: true });
const logo = await readFile(new URL("logo.svg", out));
for (const size of [192, 512])
  await writeFile(
    new URL(`app-icons/icon-${size}.png`, out),
    new Resvg(logo, { fitTo: { mode: "width", value: size } }).render().asPng(),
  );
await writeFile(
  new URL("manifest.webmanifest", out),
  JSON.stringify({
    id: "./",
    name: "Wocheneinkauf",
    short_name: "Wocheneinkauf",
    start_url: "./",
    scope: "./",
    display: "standalone",
    background_color: "#f3f7f3",
    theme_color: "#147d47",
    icons: [192, 512].map((size) => ({
      src: `app-icons/icon-${size}.png`,
      sizes: `${size}x${size}`,
      type: "image/png",
      purpose: "any",
    })),
  }),
);
async function files(directory, prefix = "") {
  const found = [];
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const name = prefix + entry.name;
    if (entry.isDirectory())
      found.push(
        ...(await files(new URL(entry.name + "/", directory), name + "/")),
      );
    else if (entry.name !== "sw.js") found.push(name);
  }
  return found.sort();
}
const paths = await files(out);
const hash = createHash("sha256");
for (const path of paths) hash.update(await readFile(new URL(path, out)));
const policyText = await readFile(
  new URL("src/cache-policy.ts", import.meta.url),
  "utf8",
);
hash.update(policyText);
const policy = (
  await transformWithEsbuild(policyText, "cache-policy.ts", {
    loader: "ts",
    format: "iife",
    globalName: "CachePolicy",
  })
).code;
const version = hash.digest("hex").slice(0, 16);
const allow = ["", ...paths.filter((p) => p !== "index.html")];
const source = `${policy}
const ALLOW=${JSON.stringify(allow)};const VERSION=${JSON.stringify(version)};
const BASE=new URL(self.registration.scope);const PREFIX=CachePolicy.cachePrefix(BASE);const CACHE=PREFIX+VERSION;
self.addEventListener('install',event=>event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(ALLOW.map(path=>new URL(path,BASE).href)))));
self.addEventListener('message',event=>{if(event.data?.type==='ACTIVATE')self.skipWaiting()});
self.addEventListener('activate',event=>event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(key=>key.startsWith(PREFIX)&&key!==CACHE).map(key=>caches.delete(key)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',event=>{const request=event.request;const url=new URL(request.url);
if(!CachePolicy.isPublicRequest(request,BASE,ALLOW))return;
// Only the versioned shell allowlist is read from cache. API requests never enter here.
if(url.href===BASE.href){event.respondWith(fetch(request).catch(()=>caches.open(CACHE).then(cache=>cache.match(BASE.href)).then(response=>response||Response.error())));return;}
event.respondWith(caches.open(CACHE).then(cache=>cache.match(request)).then(response=>response||fetch(request)));
});`;
await writeFile(new URL("sw.js", out), source);
