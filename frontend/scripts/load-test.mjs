#!/usr/bin/env node
// Terms clause 9.2: a load test for peak traffic at draw close, run against the private preview before delivery,
// with a written summary for the Client. It plays the busiest minutes before a draw closes: many visitors opening
// the home page, the competition page and its entry list, and pricing baskets, all at once.
//
//   node scripts/load-test.mjs --site https://preview.example.co.uk [--api https://…] --slug some-competition \
//        --users 300 --seconds 120 --out /tmp/load-test.md
//
// Read-only: it never signs in, pays or enters. Use the preview site, never the live one during a draw.
import { writeFileSync } from "node:fs";

const arg = (name, dflt) => {
  const i = process.argv.indexOf(`--${name}`);
  return i > -1 ? process.argv[i + 1] : dflt;
};
const site = String(arg("site", "http://localhost:4321")).replace(/\/$/, "");
// Where /api answers: the same address in production (the web server sends /api to Laravel); give it on a laptop.
const api = String(arg("api", site)).replace(/\/$/, "");
const users = Number(arg("users", 100));
const seconds = Number(arg("seconds", 60));
const out = arg("out", null);
let slug = arg("slug", null);

if (!slug) {
  const list = await fetch(`${api}/api/competitions`).then((r) => r.json()).catch(() => null);
  slug = list?.data?.[0]?.slug ?? null;
  if (!slug) { console.error("No --slug given and none found at /api/competitions."); process.exit(1); }
}
const comp = await fetch(`${api}/api/competitions/${slug}`).then((r) => r.json());

// Each visitor gets Laravel's CSRF cookie once, like a browser, so POSTs are accepted as they would be on the site.
async function csrf() {
  const res = await fetch(`${api}/sanctum/csrf-cookie`, { headers: { referer: `${site}/` } }).catch(() => null);
  const cookies = res?.headers.getSetCookie?.() ?? [];
  const jar = cookies.map((c) => c.split(";")[0]).join("; ");
  const xsrf = cookies.map((c) => c.split(";")[0]).find((c) => c.startsWith("XSRF-TOKEN="))?.slice(11) ?? "";
  return { cookie: jar, token: decodeURIComponent(xsrf) };
}

// What one visitor does at draw close, in order, with a short pause between steps.
const journey = (auth) => [
  ["GET /", () => fetch(`${site}/`)],
  [`GET /competitions/${slug}`, () => fetch(`${site}/competitions/${slug}`)],
  ["GET /api/competitions", () => fetch(`${api}/api/competitions`)],
  [`GET /entry-lists/${slug}`, () => fetch(`${site}/entry-lists/${slug}`)],
  ["POST /api/basket/price", () => fetch(`${api}/api/basket/price`, {
    method: "POST", headers: { "content-type": "application/json", accept: "application/json", cookie: auth.cookie, "x-xsrf-token": auth.token, referer: `${site}/` },
    body: JSON.stringify({ lines: [{ competitionId: comp.id, quantity: 5 }] }),
  })],
];

const stats = new Map(journey({}).map(([name]) => [name, { ms: [], errors: 0, codes: {} }]));
const end = Date.now() + seconds * 1000;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function visitor() {
  const steps = journey(await csrf());
  while (Date.now() < end) {
    for (const [name, go] of steps) {
      if (Date.now() >= end) return;
      const s = stats.get(name);
      const t = performance.now();
      try {
        const res = await go();
        await res.arrayBuffer();
        s.codes[res.status] = (s.codes[res.status] ?? 0) + 1;
        if (res.status >= 400) s.errors++;
      } catch {
        s.errors++;
        s.codes.network = (s.codes.network ?? 0) + 1;
      }
      s.ms.push(performance.now() - t);
      await sleep(200 + Math.random() * 800);
    }
  }
}

const started = new Date();
console.log(`Load test: ${users} visitors for ${seconds}s against ${site} (${slug})`);
await Promise.all(Array.from({ length: users }, visitor));

const pct = (a, p) => (a.length ? a.slice().sort((x, y) => x - y)[Math.min(a.length - 1, Math.floor(a.length * p))] : 0);
const rows = [...stats].map(([name, s]) => ({
  name, requests: s.ms.length, perSecond: (s.ms.length / seconds).toFixed(1),
  p50: Math.round(pct(s.ms, 0.5)), p95: Math.round(pct(s.ms, 0.95)), max: Math.round(Math.max(0, ...s.ms)),
  errors: s.errors, codes: JSON.stringify(s.codes),
}));
const total = rows.reduce((n, r) => n + r.requests, 0);
const errors = rows.reduce((n, r) => n + r.errors, 0);
const md = [
  "# Load Test Summary (Terms clause 9.2)",
  "",
  `- Site: ${site}`,
  `- Competition: ${slug}`,
  `- Started: ${started.toISOString()}`,
  `- Simulated visitors at once: ${users}, for ${seconds} seconds`,
  `- Requests: ${total} (${(total / seconds).toFixed(1)} a second), errors: ${errors} (${total ? ((errors * 100) / total).toFixed(2) : 0}%)`,
  "",
  "| Step | Requests | Per second | Median ms | 95th percentile ms | Slowest ms | Errors | Status codes |",
  "|---|---|---|---|---|---|---|---|",
  ...rows.map((r) => `| ${r.name} | ${r.requests} | ${r.perSecond} | ${r.p50} | ${r.p95} | ${r.max} | ${r.errors} | ${r.codes} |`),
  "",
  "Errors are any 4xx or 5xx answer (including rate limits) and network failures. Pages are read-only: no one signs in, pays or enters.",
].join("\n");
console.log(md);
if (out) writeFileSync(out, md + "\n");
process.exit(errors > total * 0.01 ? 1 : 0);
