// Randomized differential cases for the PHP evaluator: random collections (references, segments,
// groups, negations, rollouts, distributions, every operator) and contexts (unicode, JS-hostile
// numbers, arrays, composite elements), evaluated by the published reference evaluator.
// Usage: node generate.mjs <collections> <seed> <output.json>. compare.php checks PHP against it.
// Date inputs stay ISO or clearly invalid: V8's lenient date parsing is a documented exception.
// CI runs this on PHP 8.3+: PHP 8.2's mb_strtolower lacks the Greek final-sigma rule, an accepted gap.
import { newEvaluator } from "@reflag/flag-evaluation";
import { writeFileSync } from "node:fs";
let seed = Number(process.argv[3] ?? 1);
const rnd = () => { seed |= 0; seed = (seed + 0x6d2b79f5) | 0; let t = Math.imul(seed ^ (seed >>> 15), 1 | seed); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
const pick = (a) => a[Math.floor(rnd() * a.length)];
const int = (n) => Math.floor(rnd() * n);
const strings = ["Acme", "acme", "ACME inc", "", " ", " 12 ", "12", "012", "1.", ".5", "-0", "+7", "1e3", "1E-2", "1e", "0x1F", "0b101", "0o17",
  "-0x10", "Infinity", "-Infinity", "NaN", "1_000", "  5", " 5", "　5", " 5", "﻿5", "\t9\n", "ΣΑΣ", "σας", "İstanbul", "ß", "STRASSE", "ǅ",
  "true", "false", "TRUE", "null", "undefined", "[object Object]", '{"a":1}', "a,b", "x y", "é", "é", "😀", "١٢",
  "9007199254740993", "1e21", "1e+21", "0.1", "100000000000000000000", "1.0", "2020-01-01", "2099-12-31T23:59:59Z", "2001-02-03"];
const numbers = [0, -0, 1, -3, 42, 1.5, 0.1, 1e21, 1e-7, 123456789012345680000, 9007199254740993, 2.5e-10, 1e300, 100, 7.0];
const scalar = () => { const r = rnd(); return r < 0.55 ? pick(strings) : r < 0.8 ? pick(numbers) : r < 0.9 ? rnd() < 0.5 : null; };
const composite = () => pick([{ a: 1 }, { b: "x y" }, { 2: 1, 1: 2, z: 0 }, [], [1, [2]], {}, { n: null, t: true, f: 1.5 }, { e: "é\"\\/" }]);
const value = (depth = 0) => {
  const r = rnd();
  if (r < 0.6 || depth > 1) return scalar();
  if (r < 0.8) return Array.from({ length: int(4) }, () => (rnd() < 0.7 ? scalar() : composite()));
  if (r < 0.85) return {};
  return Object.fromEntries(Array.from({ length: 1 + int(2) }, () => [pick(["deep", "x", "1"]), value(depth + 1)]));
};
const fields = ["id", "name", "plan", "tags", "count", "flag", "nested", "empty"];
const context = () => {
  const c = {};
  for (const entity of ["user", "company", "other"]) {
    if (rnd() < 0.15) continue;
    c[entity] = {};
    for (const f of fields) if (rnd() < 0.6) c[entity][f] = value();
    if (rnd() < 0.5) c[entity].joined = pick(["2001-02-03", "2099-12-31T23:59:59Z", "2001-02-03T04:05:06.789+02:00", "not a date", ""]);
  }
  return c;
};
const nonDateOps = ["IS", "IS_NOT", "ANY_OF", "NOT_ANY_OF", "CONTAINS", "NOT_CONTAINS", "GT", "LT", "SET", "NOT_SET", "IS_TRUE", "IS_FALSE"];
const fieldPaths = () => `${pick(["user", "company", "other"])}.${pick([...fields, "nested.deep", "nested.x", "nested.1", "missing"])}`;
const values = () => { const r = rnd(); return r < 0.08 ? undefined : r < 0.14 ? [] : Array.from({ length: 1 + int(3) }, () => String(pick([...strings, ...numbers.map(String)]))); };
function filter(flagsSoFar, segs, depth) {
  const r = rnd();
  if (depth < 3 && r < 0.15) return { type: "group", operator: pick(["and", "or"]), filters: Array.from({ length: int(4) }, () => filter(flagsSoFar, segs, depth + 1)) };
  if (depth < 3 && r < 0.22) return { type: "negation", filter: filter(flagsSoFar, segs, depth + 1) };
  if (r < 0.27) return { type: "constant", value: rnd() < 0.5 };
  if (r < 0.34 && flagsSoFar.length) { const f = pick(flagsSoFar); return { type: "flag", key: f.key, variantKey: pick(Object.keys(f.variants)) }; }
  if (r < 0.40 && segs.length) return { type: "segment", key: pick(segs).key };
  if (r < 0.46) return { type: "rolloutPercentage", key: "r" + int(5), partialRolloutAttribute: fieldPaths(), partialRolloutThreshold: int(100001) };
  if (r < 0.54) {
    const op = pick(["AFTER", "BEFORE", "DATE_AFTER", "DATE_BEFORE"]);
    const v = op.startsWith("DATE") ? pick(["2010-01-01", "2010-01-01T00:00:00Z", "nope", "", "2050-06-01T12:00:00+05:30"]) : pick(["1", "30", "-5", "1.5", "abc", "", "36500"]);
    return { type: "context", field: `${pick(["user", "company"])}.${pick(["joined", "joined", "missing"])}`, operator: op, ...(rnd() < 0.9 ? { values: [v] } : {}) };
  }
  const f = { type: "context", field: fieldPaths(), operator: pick(nonDateOps) };
  const v = values(); if (v) f.values = v;
  return f;
}
function variants() { const pool = { on: true, off: false, a: "A", b: 2, c: { k: [1, "x"] }, d: null, e: [], f: {} }; const keys = Object.keys(pool).sort(() => rnd() - 0.5).slice(0, 2 + int(3)); return Object.fromEntries(keys.map((k) => [k, pool[k]])); }
function result(vars) {
  const keys = Object.keys(vars);
  if (rnd() < 0.2) {
    const n = 1 + int(3); let left = 100; const allocations = [];
    for (let i = 0; i < n; i++) { const p = i === n - 1 ? left : int(left + 1); left -= p; allocations.push({ percentage: p, destination: rnd() < 0.2 ? { type: "nextRule" } : { type: "variant", variantKey: pick(keys) } }); }
    if (rnd() < 0.1) allocations[0].percentage += pick([0.5, -1, 0.0005, 1]);
    return { type: "percentageDistribution", key: "d" + int(4), attribute: fieldPaths(), allocations };
  }
  return { type: "variant", variantKey: rnd() < 0.03 ? "ghost" : pick(keys) };
}
const cases = [];
for (let n = 0; n < Number(process.argv[2] ?? 500); n++) {
  const segments = [], flags = [];
  for (let i = 0; i < int(3); i++) segments.push({ key: `s${i}`, filter: filter([], segments, 0) });
  for (let i = 0; i < 1 + int(5); i++) {
    const vars = variants();
    const rules = Array.from({ length: int(4) }, (_, j) => ({ id: `r${j}`, filter: filter(flags, segments, 0), result: result(vars) }));
    rules.push({ id: "default", filter: { type: "constant", value: true }, result: { type: "variant", variantKey: pick(Object.keys(vars)) } });
    flags.push({ key: `f${i}`, sourceVersionId: `v${i}`, variants: vars, rules });
  }
  const collection = { flags, segments };
  const evaluator = newEvaluator(collection);
  const contexts = Array.from({ length: 4 }, context);
  cases.push({ collection, runs: contexts.map((ctx) => { const out = evaluator.evaluateAll(ctx); return { context: ctx, flat: out.context, flags: out.flags }; }) });
}
writeFileSync(process.argv[4] ?? "cases.json", JSON.stringify(cases));
console.log(`${cases.length} collections`);
