import { defineMiddleware } from "astro:middleware";
import { serverApi, ApiFailure, latestSetCookies } from "./lib/api";
import type { Me, SiteInfo } from "./lib/types";

const FALLBACK_SITE: SiteInfo = {
  salesOpen: false,
  vaultCase: null,
  referrals: null,
  loyalty: false,
  google: null,
  translation: null,
  announcement: null,
  season: null,
  memberships: false,
  minDepositPence: 500,
  minCardPence: 100,
  minWithdrawalPence: 2000,
  maxTopUpPence: 50000,
  featuredSlug: null,
  socials: { instagram: null, facebook: null, whatsapp: null, tiktok: null },
  supportEmail: null,
  metaPixelId: null,
};

let siteCache: { at: number; value: SiteInfo } | null = null;

/**
 * What a page may load: the site itself (pictures may also be data:/blob: for the games), plus Meta's Pixel
 * and Google's tags, which load only after the visitor accepts cookies (consent.ts, google.ts), and Weglot,
 * which loads only when the visitor asks for a translation (Layout.astro). Add any other address here only
 * alongside a check like theirs.
 * Inline scripts stay allowed because Astro's island loader is inline; the gain is that no outside script,
 * frame, plugin, <base> or form target can be injected. Not sent by the dev server (Vite needs websockets).
 */
const CSP = [
  "default-src 'self'",
  // Meta Pixel and Google tags (consent.ts / google.ts, after "Accept" only) and the Weglot language switcher (SOW 2.17).
  "script-src 'self' 'unsafe-inline' https://connect.facebook.net https://www.googletagmanager.com https://cdn.weglot.com",
  "style-src 'self' 'unsafe-inline' https://cdn.weglot.com",
  "img-src 'self' data: blob: https://www.facebook.com https://www.googletagmanager.com https://*.google-analytics.com https://www.google.com https://*.g.doubleclick.net https://cdn.weglot.com",
  "font-src 'self' data:",
  "media-src 'self' data: blob:",
  "connect-src 'self' https://www.facebook.com https://connect.facebook.net https://www.googletagmanager.com https://*.google-analytics.com https://*.analytics.google.com https://*.g.doubleclick.net https://www.google.com https://api.weglot.com https://cdn-api-weglot.com",
  // SOW 2.4: the draw's live stream player, loaded only when the visitor presses play (the same list as the backend's
  // CompetitionPresenter::STREAM_PLAYERS).
  "frame-src 'self' https://player.restream.io https://www.youtube-nocookie.com https://www.youtube.com https://www.facebook.com",
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  "frame-ancestors 'none'",
].join("; ");

/** Pages that need a signed-in player. Anyone else is sent to log in and brought back. */
const MEMBERS_ONLY = [/^\/account(\/|$)/, /^\/checkout$/, /^\/order\//, /^\/payment\/(failed|cancelled)$/];

export const onRequest = defineMiddleware(async (context, next) => {
  const setCookies: string[] = [];
  const api = serverApi(context.request, setCookies);
  context.locals.api = api;

  const now = Date.now();
  if (!siteCache || now - siteCache.at > 30_000) {
    try {
      siteCache = { at: now, value: await api.get<SiteInfo>("/api/site") };
    } catch {
      siteCache = siteCache ?? { at: now - 25_000, value: FALLBACK_SITE };
    }
  }
  context.locals.site = siteCache.value;

  context.locals.me = null;
  if ((context.request.headers.get("cookie") ?? "").includes("_session")) {
    try {
      context.locals.me = await api.maybe<Me>("/api/me");
    } catch (e) {
      if (!(e instanceof ApiFailure)) context.locals.me = null;
    }
  }

  const path = context.url.pathname;
  if (!context.locals.me && MEMBERS_ONLY.some((r) => r.test(path))) {
    const back = encodeURIComponent(path + context.url.search);
    return context.redirect(`/login?next=${back}`, 302);
  }

  let res: Response;
  try {
    res = await next();
  } catch (e) {
    // The API didn't answer properly while building the page: the "back soon" page with 503, so browsers, search
    // engines and uptime checks know it's temporary (src/pages/500.astro).
    if (!(e instanceof ApiFailure)) throw e;
    // Signed out while the page was being built (the session expired): log in and come back.
    if (e.status === 401) return context.redirect(`/login?next=${encodeURIComponent(path + context.url.search)}`, 302);
    // Something the page asked for has gone (a feature switched off a moment ago, say): the usual not-found page.
    if (e.status === 404) {
      const gone = await context.rewrite("/404");
      return new Response(gone.body, { status: 404, headers: gone.headers });
    }
    if (e.status < 500 && e.status !== 429) throw e;
    const page = await context.rewrite("/500");
    res = new Response(page.body, { status: 503, headers: page.headers });
    res.headers.set("Retry-After", "30");
  }
  // Keep the visitor's session alive: pass on cookies Laravel set while rendering.
  // One line per cookie: each API call during the page view refreshes them, and only the newest counts.
  // Not on /logout: it sets (or clears) the session cookies itself, and the ones from this page view's earlier calls
  // would put the old session back in the browser.
  if (path !== "/logout") for (const c of latestSetCookies(setCookies)) res.headers.append("Set-Cookie", c);
  res.headers.set("X-Content-Type-Options", "nosniff");
  res.headers.set("Referrer-Policy", "strict-origin-when-cross-origin");
  // Game demos may be framed by this site only (the admin's game previewer); every other page never.
  const framable = path.startsWith("/demo/");
  res.headers.set("X-Frame-Options", framable ? "SAMEORIGIN" : "DENY");
  res.headers.set("Permissions-Policy", "camera=(), microphone=(), geolocation=()");
  if (import.meta.env.PROD) res.headers.set("Content-Security-Policy", framable ? CSP.replace("frame-ancestors 'none'", "frame-ancestors 'self'") : CSP);
  // Browsers only ever use https for the site once they've seen this over https (a year; subdomains not included).
  if (context.url.protocol === "https:" || context.request.headers.get("x-forwarded-proto") === "https") {
    res.headers.set("Strict-Transport-Security", "max-age=31536000");
  }
  if (context.locals.me || MEMBERS_ONLY.some((r) => r.test(path))) res.headers.set("Cache-Control", "private, no-store");
  return res;
});
