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
  return { screens: Array.isArray(screens) ? screens : [], minutes, pin: now };
}

function pick({ screens, minutes, pin }, nowMs) {
  const period = minutes * 60 * 1000;
  // "Show now" wins for one turn.
  if (pin && pin.name && nowMs - (pin.at || 0) < period) {
    const hit = screens.find((s) => s.name === pin.name);
    if (hit) return { screen: hit, until: (pin.at || nowMs) + period };
  }
  const slot = Math.floor(nowMs / period);
  return { screen: screens[slot % screens.length], until: (slot + 1) * period };
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const path = url.pathname.replace(/\/+$/, "");

    if (path === "/api/log") return new Response(null, { status: 204 });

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
