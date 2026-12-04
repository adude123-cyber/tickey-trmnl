<script>
// "Show now": publish a screen as the current one (one click with the key from the Add page).
(() => {
  const REPO = "{{REPO}}";
  const WORKER = "{{WORKER}}";
  const API = "https://api.github.com/repos/" + REPO + "/contents/now.json";
  const toast = (t) => { const el = document.getElementById("toast"); el.textContent = t; el.classList.add("on"); setTimeout(() => el.classList.remove("on"), 5000); };
  const token = () => { try { return localStorage.getItem("tickey_gh") || ""; } catch (e) { return ""; } };
  const b64 = (s) => btoa(String.fromCharCode(...new TextEncoder().encode(s)));
  async function showNow(name, btn) {
    if (!token()) {
      const q = new URLSearchParams({ title: "Show now: " + name, body: "Show this screen on my Tickey now.\n\nJust click **Submit new issue**. It's handled automatically." });
      window.open("https://github.com/" + REPO + "/issues/new?" + q, "_blank");
      return;
    }
    btn.disabled = true; btn.textContent = "…";
    // Fast path: tell the Cloudflare Worker directly (instant).
    if (WORKER) {
      try {
        const r = await fetch(WORKER + "/api/show", { method: "POST",
          headers: { Authorization: "Bearer " + token(), "Content-Type": "application/json" }, body: JSON.stringify({ name }) });
        if (r.ok) {
          toast(name + " is up next. It appears within a minute, or press the X4's button to see it now.");
          btn.textContent = "✓ Showing"; return;
        }
        if (r.status === 403) throw new Error("GitHub refused the key — set it up again on the Add page.");
      } catch (e) { if (String(e.message).includes("refused")) { toast(e.message); btn.disabled = false; btn.textContent = "Show now"; return; } }
    }
    const h = { Authorization: "Bearer " + token(), Accept: "application/vnd.github+json" };
    try {
      const g = await fetch(API + "?ref=main&t=" + Date.now(), { headers: h, cache: "no-store" });
      const sha = g.ok ? (await g.json()).sha : undefined;
      if (g.status === 401 || g.status === 403) throw new Error("GitHub refused the key — set it up again on the Add page.");
      const body = { message: "Show now: " + name, content: b64(JSON.stringify({ name, at: Date.now() }) + "\n"), branch: "main" };
      if (sha) body.sha = sha;
      const p = await fetch(API, { method: "PUT", headers: h, body: JSON.stringify(body) });
      if (!p.ok) throw new Error("GitHub error " + p.status);
      toast("Switching to " + name + " — ready in about a minute. Press the X4's button to refresh.");
      btn.textContent = "✓ Coming up";
    } catch (e) { toast(e.message); btn.disabled = false; btn.textContent = "Show now"; }
  }
  document.addEventListener("click", (e) => { const b = e.target.closest("button[data-show]"); if (b) showNow(b.dataset.show, b); });
})();
</script>
