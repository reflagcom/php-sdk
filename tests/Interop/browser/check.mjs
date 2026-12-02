// Feeds PHP SDK bootstrap payloads (generate.php) into @reflag/browser-sdk v2 under jsdom and compares values.
// Usage: node check.mjs <payloads.json>
import { readFileSync } from "node:fs";
import { isDeepStrictEqual } from "node:util";
import { JSDOM } from "jsdom";

const dom = new JSDOM("<!doctype html><html><body></body></html>", { url: "http://localhost:8000/", runScripts: "outside-only" });
for (const k of ["window", "document", "navigator", "localStorage", "sessionStorage", "HTMLElement", "Node", "CustomEvent", "Event", "MutationObserver", "getComputedStyle"]) {
  globalThis[k] ??= dom.window[k];
}
const network = [];
globalThis.fetch = dom.window.fetch = async (url, init) => {
  network.push(`${init?.method ?? "GET"} ${String(url)}`);
  return new Response(JSON.stringify({ success: false }), { status: 503, headers: { "content-type": "application/json" } });
};
globalThis.EventSource = dom.window.EventSource = class { constructor(url) { network.push(`SSE ${url}`); } close() {} addEventListener() {} };

const { ReflagClient } = await import("@reflag/browser-sdk");
const payloads = JSON.parse(readFileSync(process.argv[2] ?? new URL("./payloads.json", import.meta.url), "utf8"));
let failures = 0;
const fail = (msg) => { failures++; console.log(`    FAIL ${msg}`); };

for (const [name, { json, html, phpValues }] of Object.entries(payloads)) {
  console.log(`== ${name}`);
  network.length = 0;
  const expected = JSON.parse(json);

  // 1. The HTML-safe JSON, embedded in a <script> element, evaluates to the same object and cannot break out.
  const page = new JSDOM(`<script>window.alerted = false; window.alert = () => { window.alerted = true; };</script><script>window.reflagBootstrap = ${html};</script>`, { runScripts: "dangerously" });
  const embedded = JSON.parse(JSON.stringify(page.window.reflagBootstrap ?? null));
  if (!isDeepStrictEqual(embedded, expected)) fail("HTML-safe JSON evaluated to a different object");
  if (page.window.alerted || page.window.document.scripts.length !== 2) fail("context broke out of the <script> element");

  // 2. The browser SDK accepts the snapshot.
  const logs = [];
  const logger = Object.fromEntries(["debug", "info", "warn", "error"].map((level) => [level, (...args) => logs.push([level, args.map(String).join(" ")])]));
  let client;
  try {
    client = new ReflagClient({ publishableKey: "pub_interop", bootstrappedState: embedded, enableTracking: false, enableLiveFlagUpdates: false, toolbar: { show: false }, feedback: { enableAutoFeedback: false }, logger });
    await client.initialize();
  } catch (error) {
    fail(`rejected the bootstrap: ${error.message}`);
    continue;
  }

  // 3. Every flag reads the same value as in PHP.
  const keys = Object.keys(phpValues);
  for (const key of keys) {
    const browser = client.getFlag(key, null);
    // PHP arrays cannot distinguish {} from []: compare the browser with the JSON payload, and PHP modulo that.
    if (!isDeepStrictEqual(browser, embedded.flags[key].value ?? null)) fail();
    const php = phpValues[key];
    if (!isDeepStrictEqual(browser, php) && !(isDeepStrictEqual(php, []) && isDeepStrictEqual(browser, {}))) fail(`${key}: browser ${JSON.stringify(browser)} != php ${JSON.stringify(phpValues[key])}`);
  }
  const all = client.getFlags();
  if (!isDeepStrictEqual(Object.keys(all).sort(), keys.sort())) fail(`getFlags keys differ: ${Object.keys(all)}`);
  for (const key of keys.filter((k) => typeof phpValues[k] === "boolean")) {
    if (client.getFlag(key) !== phpValues[key]) fail(`${key}: boolean read differs`);
  }

  // 4. Round-trip through the browser's own bootstrap export.
  const again = client.getFlagsForBootstrap();
  // The browser adds empty context parts (other: {}); compare non-empty parts.
  const parts = (c) => Object.fromEntries(Object.entries(c).filter(([, v]) => Object.keys(v).length > 0));
  if (again.protocolVersion !== 2 || !isDeepStrictEqual(parts(again.context), parts(expected.context))) fail("browser getFlagsForBootstrap context differs");
  // The browser keeps only the fields it knows; PHP (like .NET) also sends flagKey.
  const known = (flags) => Object.fromEntries(Object.entries(flags).map(([k, { flagKey, ...rest }]) => [k, JSON.parse(JSON.stringify(rest))]));
  const diff = Object.keys(embedded.flags).filter((k) => !isDeepStrictEqual(known(again.flags)[k], known(embedded.flags)[k]));
  if (diff.length) fail(`browser re-export differs beyond flagKey for: ${diff.join(", ")}: ${JSON.stringify([known(again.flags)[diff[0]], known(embedded.flags)[diff[0]]])}`.slice(0, 600));
  if (expected.flagStateVersion !== again.flagStateVersion) fail(`flagStateVersion ${again.flagStateVersion} != ${expected.flagStateVersion}`);
  const flagNetwork = network.filter((n) => /\/features|\/flags/.test(n));
  if (flagNetwork.length) fail(`fetched flags despite bootstrap: ${flagNetwork.join(", ")}`);

  const noisy = logs.filter(([level]) => level === "warn" || level === "error");
  console.log(`   ${keys.length} flags compared; network: ${network.length ? network.join(", ") : "none"}; warn/error logs: ${noisy.length ? JSON.stringify(noisy) : "none"}`);
  if (name === "overridden") console.log(`   overridden entries: ${JSON.stringify(Object.fromEntries(["string", "bool-off", "object"].map((k) => [k, embedded.flags[k]])))}`.slice(0, 900));
  if (name === "synthetic") console.log(`   sample: ${JSON.stringify(Object.fromEntries(["object", "empty-object", "empty-list", "null-value", "zero-float", "split", "needs-email", "unicode"].map((k) => [k, all[k]])))}`);
  await client.stop?.();
}
console.log(failures ? `\n${failures} FAILURE(S)` : "\nALL INTEROP CHECKS PASSED");
process.exit(failures ? 1 : 0);
