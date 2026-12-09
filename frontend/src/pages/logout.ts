import type { APIRoute } from "astro";

/** Log out on the server, then go home. Works without JavaScript (a plain form post). */
export const POST: APIRoute = async ({ request, redirect }) => {
  const base = (process.env.API_INTERNAL_URL || "http://127.0.0.1:8000").replace(/\/$/, "");
  const site = (process.env.PUBLIC_SITE_URL || "http://localhost:4321").replace(/\/$/, "");
  const cookie = request.headers.get("cookie") ?? "";
  const xsrf = decodeURIComponent((cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? "");
  const res = await fetch(`${base}/api/auth/logout`, {
    method: "POST",
    headers: { Accept: "application/json", Cookie: cookie, Referer: `${site}/`, Origin: site, "X-XSRF-TOKEN": xsrf },
  }).catch(() => null);
  const out = redirect("/", 303);
  for (const c of res?.headers.getSetCookie?.() ?? []) out.headers.append("Set-Cookie", c);
  // Refused (an old security token, a tab left open overnight) or no answer: this browser still forgets the session,
  // so "Log Out" on a shared computer always works. (The session itself then simply expires on the server.)
  if (!res?.ok) {
    for (const name of [...cookie.matchAll(/(?:^|;\s*)([A-Za-z0-9_.-]+)=/g)].map((m) => m[1])) {
      if (name.endsWith("_session") || name === "XSRF-TOKEN" || name.startsWith("remember_web_")) {
        out.headers.append("Set-Cookie", `${name}=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax${site.startsWith("https://") ? "; Secure" : ""}`);
      }
    }
  }
  return out;
};
