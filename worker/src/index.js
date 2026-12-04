// Tickey TRMNL server on Cloudflare Workers (free plan).
// GitHub Actions draws the screens and publishes them on GitHub Pages; this Worker answers the
// X4 (TRMNL firmware) and decides which screen is on, so rotation is on time, down to 1 minute.
//   GET  /api/setup    pairing reply
//   GET  /api/display  current screen (rotation by minutes_per_screen, or a "Show now" pin)
//   POST /api/log      accepted and ignored

const json = (obj, status = 200) =>
  new Response(JSON.stringify(obj), { status, headers: { "content-type": "application/json", "cache-control": "no-store" } });

async function fetchCached(url, ttl) {
  const r = await fetch(url, { cf: { cacheTtl: ttl, cacheEverything: true } });
  if (!r.ok) throw new Error(`${url}: ${r.status}`);
  return r;
}

async function state(env) {
  const [screens, yml, now] = await Promise.all([
    fetchCached(`${env.SITE}/screens.json`, 60).then((r) => r.json()),
    fetchCached(`${env.RAW}/screens.yml`, 30).then((r) => r.text()).catch(() => ""),
    fetchCached(`${env.RAW}/now.json`, 15).then((r) => r.json()).catch(() => null),
  ]);
  const m = yml.match(/^minutes_per_screen:\s*(\d+)/m);
  const minutes = Math.max(1, m ? parseInt(m[1], 10) : 30);
  // "Show now" pins: instant ones from the button (KV), else the slower now.json in the repo.
  let pin = null;
  try { pin = env.PIN ? await env.PIN.get("pin", "json") : null; } catch (e) {}
  if (!pin && now && now.name) {
    // now.json reaches us through GitHub's ~5 min cache, so give it a longer window.
    pin = { name: now.name, at: now.at || 0, until: (now.at || 0) + Math.max(minutes * 60000, 10 * 60000) };
  }
  return { screens: Array.isArray(screens) ? screens : [], minutes, pin };
}

function pick({ screens, minutes, pin }, nowMs) {
  const period = minutes * 60 * 1000;
  // "Show now" wins for one turn.
  if (pin && pin.name && nowMs < (pin.until || 0)) {
    const hit = screens.find((s) => s.name === pin.name);
    if (hit) return { screen: hit, until: pin.until };
  }
  const slot = Math.floor(nowMs / period);
  return { screen: screens[slot % screens.length], until: (slot + 1) * period };
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const path = url.pathname.replace(/\/+$/, "");

    if (path === "/api/log") return new Response(null, { status: 204 });

    // "Show now" button on the screens page. Only someone holding a GitHub key that can
    // push to the repo (i.e. you) may switch the screen.
    if (path === "/api/show") {
      const cors = { "access-control-allow-origin": "*", "access-control-allow-methods": "POST, OPTIONS",
        "access-control-allow-headers": "authorization, content-type" };
      if (request.method === "OPTIONS") return new Response(null, { status: 204, headers: cors });
      if (request.method !== "POST") return new Response("POST only", { status: 405, headers: cors });
      const auth = request.headers.get("authorization") || "";
      const repo = env.RAW.split("/").slice(3, 5).join("/");
      const gh = await fetch(`https://api.github.com/repos/${repo}`, {
        headers: { authorization: auth, "user-agent": "tickey-worker", accept: "application/vnd.github+json" } });
      const info = gh.ok ? await gh.json() : null;
      if (!info || !info.permissions || !info.permissions.push) {
        return new Response(JSON.stringify({ error: "GitHub key not accepted" }), { status: 403, headers: { ...cors, "content-type": "application/json" } });
      }
      let body = {};
      try { body = await request.json(); } catch (e) {}
      const st = await state(env);
      const hit = st.screens.find((s) => s.name === body.name);
      if (!hit) return new Response(JSON.stringify({ error: "no such screen" }), { status: 404, headers: { ...cors, "content-type": "application/json" } });
      // Long enough that the X4's next check-in (at most a minute away) catches it.
      const at = Date.now();
      const pin = { name: hit.name, at, until: at + Math.max(st.minutes * 60000, 3 * 60000) };
      await env.PIN.put("pin", JSON.stringify(pin), { expirationTtl: 86400 });
      return new Response(JSON.stringify({ ok: true, until: pin.until }), { headers: { ...cors, "content-type": "application/json" } });
    }

    if (path === "/api/setup") {
      let img = `${env.SITE}/`;
      try { const st = await state(env); if (st.screens.length) img = `${env.SITE}/screens/${pick(st, Date.now()).screen.file}`; } catch (e) {}
      return json({ status: 200, api_key: "tickey-public", friendly_id: "TICKEY", image_url: img, message: "Tickey cloud screens" });
    }

    if (path === "/api/display" || path === "/api/display.json") {
      let st;
      try { st = await state(env); } catch (e) { return json({ status: 500, error: String(e) }, 502); }
      if (!st.screens.length) return json({ status: 202, error: "no screens yet" });
      const nowMs = Date.now();
      const { screen, until } = pick(st, nowMs);
      // Wake right at the next change (at least 60 s later).
      const refresh = Math.max(60, Math.ceil((until - nowMs) / 1000) + 2);
      return json({
        status: 0,
        image_url: `${env.SITE}/screens/${screen.file}`,
        filename: screen.file.replace(/\.png$/, ""),
        refresh_rate: refresh,
        reset_firmware: false,
        update_firmware: false,
        firmware_url: null,
        special_function: "sleep",
      });
    }

    // Anything else: the screens page.
    return Response.redirect(`${env.SITE}/`, 302);
  },
};
