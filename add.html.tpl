<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Add plugins · Tickey</title>
<style>
  :root { --bg:#f3f2ee; --card:#fff; --ink:#1c1c1e; --mute:#6b6b6f; --line:#ddd; }
  @media (prefers-color-scheme: dark) { :root { --bg:#141415; --card:#1f1f21; --ink:#f2f2f0; --mute:#9a9a9f; --line:#333; } }
  * { box-sizing: border-box }
  body { font: 15px system-ui, sans-serif; margin: 24px auto; max-width: 1100px; padding: 0 16px; background: var(--bg); color: var(--ink) }
  a { color: inherit }
  input { width: 100%; padding: 12px 14px; border: 1px solid var(--line); border-radius: 12px; font: inherit; background: var(--card); color: var(--ink) }
  .tabs { display: flex; gap: 8px; margin: 14px 0 }
  .tabs button { border: 1px solid var(--line); background: var(--card); color: var(--ink); border-radius: 999px; padding: 8px 14px; font: inherit; font-weight: 600; cursor: pointer }
  .tabs button.on { background: var(--ink); color: var(--bg) }
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 14px }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; display: flex; flex-direction: column }
  .card img, .noimg { width: 100%; aspect-ratio: 5/3; object-fit: cover; background: #e9e8e4; border-bottom: 1px solid var(--line) }
  .t { font-weight: 700; padding: 10px 12px 2px } .d { color: var(--mute); font-size: 13px; padding: 0 12px; flex: 1 }
  .a { padding: 10px 12px 12px }
  .btn { padding: 6px 16px; background: var(--ink); color: var(--bg); border: 0; border-radius: 999px; font: inherit; font-weight: 600; cursor: pointer }
  .have { color: #2e7d32; font-weight: 700 } .more { color: var(--mute); font-size: 13px; margin-left: 6px }
  .panel { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px; margin: 14px 0 }
  .panel ol { margin: 6px 0 10px; padding-left: 20px }
  .row { display: flex; gap: 8px } .row input { flex: 1 }
  #toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: var(--ink); color: var(--bg); padding: 10px 18px; border-radius: 999px; font-weight: 600; opacity: 0; transition: .2s; pointer-events: none; max-width: 90vw }
  #toast.on { opacity: 1 }
  .hide { display: none }
</style>

<p><a href="./">← Back to my screens</a></p>
<h1>Add plugins</h1>
<div class="panel" id="modeLine"></div>

<div class="panel hide" id="setup">
  <b>Turn on one-click adding</b> (one time, about a minute)
  <ol>
    <li><a id="tokenLink" target="_blank">Create a GitHub key</a> (opens GitHub, already filled in).</li>
    <li>Under <b>Repository access</b>, choose <b>Only select repositories → tickey-trmnl</b>. Check that <b>Contents</b> says <b>Read and write</b>, then click <b>Generate token</b>.</li>
    <li>Copy the key it shows and paste it here:</li>
  </ol>
  <div class="row"><input id="tok" placeholder="github_pat_…" autocomplete="off"><button class="btn" id="saveTok">Save</button></div>
  <p style="color:var(--mute);font-size:13px;margin:8px 0 0">The key stays in this browser only and can only edit your tickey-trmnl repo.</p>
</div>

<input id="q" placeholder="Search plugins…">
<div class="tabs">
  <button data-tab="official" class="on">TRMNL catalog ({{OFFICIAL_COUNT}})</button>
  <button data-tab="community">Community ({{COMMUNITY_COUNT}})</button>
</div>
<p id="note" style="color:var(--mute);font-size:13px">Not finding something? TRMNL's built-in integrations (Google Calendar, Spotify, Todoist…) only run on TRMNL's paid service, so they aren't in these catalogs.</p>
<h3 class="hdr hide" id="hOfficial"></h3>
<div class="grid" id="official">{{OFFICIAL}}</div>
<h3 class="hdr hide" id="hCommunity"></h3>
<div class="grid hide" id="community">{{COMMUNITY}}</div>
<div id="toast"></div>

<script>
const REPO = "{{REPO}}";
const API = "https://api.github.com/repos/" + REPO + "/contents/screens.yml";
const $ = (s) => document.querySelector(s);
const token = () => { try { return localStorage.getItem("tickey_gh") || ""; } catch (e) { return ""; } };

function toast(t) { const el = $("#toast"); el.textContent = t; el.classList.add("on"); setTimeout(() => el.classList.remove("on"), 3500); }

function renderMode() {
  if (token()) {
    $("#modeLine").innerHTML = "⚡ <b>One-click is on.</b> Tap <b>Add</b> and it's done. <a href='#' id='off'>Turn off</a>";
    $("#off").onclick = (e) => { e.preventDefault(); try { localStorage.removeItem("tickey_gh"); } catch (x) {} renderMode(); };
    $("#setup").classList.add("hide");
  } else {
    $("#modeLine").innerHTML = "<button class='btn' id='on'>⚡ Turn on one-click adding</button> " +
      "<span style='color:var(--mute)'>Until then, <b>Add</b> opens GitHub and you tap <b>Submit new issue</b>.</span>";
    $("#on").onclick = () => { $("#setup").classList.remove("hide"); $("#setup").scrollIntoView({ behavior: "smooth" }); };
  }
}
$("#tokenLink").href = "https://github.com/settings/personal-access-tokens/new?" + new URLSearchParams({
  name: "Tickey one-click", description: "Lets the Tickey Add page edit screens.yml", target_name: REPO.split("/")[0],
  expires_in: "none", contents: "write"
});
$("#saveTok").onclick = () => {
  const v = $("#tok").value.trim();
  if (!/^(github_pat_|ghp_)/.test(v)) { toast("That doesn't look like a GitHub key"); return; }
  try { localStorage.setItem("tickey_gh", v); } catch (e) { toast("This browser blocked saving the key"); return; }
  $("#tok").value = ""; renderMode(); toast("One-click is on");
};

// ---- screens.yml editing (same rules as the GitHub Action) ----
const entryRef = (line) => {
  let m = line.match(/^\s*-\s*trmnl:\s*(\d+)/); if (m) return "trmnl:" + m[1];
  m = line.match(/^\s*-\s*plugin:\s*(.+?)\s*$/); return m ? m[1].replace(/^["']|["']$/g, "") : null;
};
function edit(text, action, ref, name) {
  const lines = text.split("\n");
  const idx = lines.findIndex((l) => (entryRef(l) || "").toLowerCase() === ref.toLowerCase());
  if (action === "add") {
    if (idx >= 0) return null;
    while (lines.length && !lines[lines.length - 1].trim()) lines.pop();
    lines.push(ref.startsWith("trmnl:") ? `  - trmnl: ${ref.slice(6)}  # ${name.replace(/[\r\n]/g, " ")}` : `  - plugin: "${ref.replace(/"/g, "")}"`, "");
  } else {
    if (idx < 0) return null;
    const ind = lines[idx].length - lines[idx].trimStart().length;
    let j = idx + 1;
    while (j < lines.length && lines[j].trim() && lines[j].length - lines[j].trimStart().length > ind) j++;
    lines.splice(idx, j - idx);
  }
  return lines.join("\n");
}
const b64 = (s) => btoa(String.fromCharCode(...new TextEncoder().encode(s)));
const unb64 = (s) => new TextDecoder().decode(Uint8Array.from(atob(s.replace(/\n/g, "")), (c) => c.charCodeAt(0)));

async function oneClick(action, ref, name) {
  const h = { Authorization: "Bearer " + token(), Accept: "application/vnd.github+json" };
  for (let attempt = 0; attempt < 3; attempt++) {
    const g = await fetch(API + "?ref=main&t=" + Date.now(), { headers: h, cache: "no-store" });
    if (g.status === 401 || g.status === 403) throw new Error("GitHub refused the key. Make a new one (Contents: Read and write).");
    if (!g.ok) throw new Error("GitHub error " + g.status);
    const f = await g.json();
    const next = edit(unb64(f.content), action, ref, name);
    if (next === null) return action === "add" ? "already added" : "not on your Tickey";
    const p = await fetch(API, { method: "PUT", headers: h, body: JSON.stringify({
      message: (action === "add" ? "Add plugin: " : "Remove plugin: ") + ref, content: b64(next), sha: f.sha, branch: "main" }) });
    if (p.ok) return "ok";
    if (p.status !== 409) throw new Error("GitHub error " + p.status);
  }
  throw new Error("GitHub was busy. Try again.");
}

function viaIssue(action, ref) {
  const title = (action === "add" ? "Add plugin: " : "Remove plugin: ") + ref;
  const body = action === "add"
    ? "Add this plugin to my Tickey screens.\n\nJust click **Submit new issue**. It's handled automatically.\n\nIf the plugin needs settings (see its page), put them between the lines below, like `city: Seattle`:\n\n```yaml\n\n```\n"
    : "Remove this screen from my Tickey.\n\nJust click **Submit new issue**. It's handled automatically.";
  window.open("https://github.com/" + REPO + "/issues/new?" + new URLSearchParams({ title, body }), "_blank");
}

async function act(action, ref, name, btn) {
  if (!token()) { viaIssue(action, ref); return; }
  if (btn) { btn.disabled = true; btn.textContent = "…"; }
  try {
    const r = await oneClick(action, ref, name);
    if (r === "ok") toast((action === "add" ? "Added " : "Removed ") + name + ". Your Tickey updates in a few minutes.");
    else toast(name + ": " + r);
    if (btn) btn.outerHTML = action === "add" ? '<span class="have">✓ Added</span>' : "";
  } catch (e) {
    toast(e.message); if (btn) { btn.disabled = false; btn.textContent = "Add"; }
  }
}

document.addEventListener("click", (e) => {
  const b = e.target.closest("button[data-ref]");
  if (b) act("add", b.dataset.ref, b.dataset.name, b);
});
document.querySelectorAll(".tabs button").forEach((b) => b.onclick = () => {
  document.querySelectorAll(".tabs button").forEach((x) => x.classList.toggle("on", x === b));
  tab = b.dataset.tab; applySearch();
});
let tab = "official";
function applySearch() {
  const words = $("#q").value.toLowerCase().split(/\s+/).filter(Boolean);
  const searching = words.length > 0;
  for (const id of ["official", "community"]) {
    let n = 0;
    document.querySelectorAll("#" + id + " .card").forEach((c) => {
      const hit = words.every((w) => c.dataset.q.includes(w));
      c.style.display = hit ? "" : "none"; n += hit;
    });
    // While searching, show matches from both catalogs at once.
    const show = searching ? n > 0 : id === tab;
    $("#" + id).classList.toggle("hide", !show);
    const h = $(id === "official" ? "#hOfficial" : "#hCommunity");
    h.textContent = (id === "official" ? "TRMNL catalog" : "Community") + " · " + n + " match" + (n === 1 ? "" : "es");
    h.classList.toggle("hide", !searching);
  }
  document.querySelector(".tabs").classList.toggle("hide", searching);
}
$("#q").oninput = applySearch;
// Remove links from the screens page arrive as add.html#remove=<ref>
const m = location.hash.match(/^#remove=(.+)$/);
if (m) {
  const ref = decodeURIComponent(m[1]);
  history.replaceState(null, "", location.pathname);
  if (token() ? confirm("Remove " + ref + " from your Tickey?") : true) act("remove", ref, ref, null);
}
renderMode();
</script>
