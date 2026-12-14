// Signal Desk (PHP) - small vanilla JS for actions without page reloads.
// All text goes in via textContent (never innerHTML), so sheet content can't inject markup.
(function () {
  "use strict";

  var body = document.body;
  var page = body.getAttribute("data-page");
  var CSRF = body.getAttribute("data-csrf") || "";
  var app = document.getElementById("app");
  if (!app || !page) return;

  // ---------------------------------------------------------------- helpers
  function h(tag, attrs) {
    var el = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) return;
        if (k === "class") el.className = v;
        else if (k === "text") el.textContent = v;
        else if (k === "width") el.style.width = v; // CSSOM, allowed by the CSP (style-src 'self' blocks style="")
        else if (k.slice(0, 2) === "on") el.addEventListener(k.slice(2), v);
        else if (v === true) el.setAttribute(k, "");
        else el.setAttribute(k, v);
      });
    }
    for (var i = 2; i < arguments.length; i++) {
      var c = arguments[i];
      if (c === null || c === undefined || c === false) continue;
      if (Array.isArray(c)) c.forEach(function (x) { if (x) el.appendChild(typeof x === "string" ? document.createTextNode(x) : x); });
      else el.appendChild(typeof c === "string" ? document.createTextNode(c) : c);
    }
    return el;
  }
  function clear(el) { while (el.firstChild) el.removeChild(el.firstChild); }
  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  function safeHref(v) {
    if (!v) return null;
    var s = String(v).trim();
    if (!/^https?:\/\//i.test(s)) return null;
    try { var u = new URL(s); return (u.protocol === "https:" || u.protocol === "http:") ? u.toString() : null; } catch (e) { return null; }
  }

  // Same rules as the server (the server is the authority).
  function normaliseLinkedIn(input) {
    var s = String(input || "").trim();
    if (!s) return { ok: false, error: "Empty link" };
    if (s.length > 500) return { ok: false, error: "Link is too long" };
    if (/\s/.test(s)) return { ok: false, error: "Link must not contain spaces" };
    if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(s)) s = "https://" + s;
    var u;
    try { u = new URL(s); } catch (e) { return { ok: false, error: "Not a valid link" }; }
    if (u.protocol !== "https:" && u.protocol !== "http:") return { ok: false, error: "Not a valid link" };
    if (u.username || u.password || u.port) return { ok: false, error: "Not a valid link" };
    if (!/^(?:www\.|[a-z]{2}\.)?linkedin\.com$/.test(u.hostname.toLowerCase())) return { ok: false, error: "Must be a linkedin.com link" };
    var m = /^\/(in|sales)\/[^/]+/.exec(u.pathname);
    if (!m) return { ok: false, error: "Use a linkedin.com/in/… or linkedin.com/sales/… link" };
    var path = u.pathname.replace(/\/+$/, "");
    return { ok: true, url: "https://www.linkedin.com" + path + (m[1] === "sales" ? u.search : "") };
  }
  function validateLinks(inputs) {
    var links = [], errors = inputs.map(function () { return null; });
    inputs.forEach(function (raw, i) {
      if (!String(raw || "").trim()) return;
      var r = normaliseLinkedIn(raw);
      if (!r.ok) errors[i] = r.error; else if (links.indexOf(r.url) < 0) links.push(r.url);
    });
    return { links: links, errors: errors, tooMany: links.length > 10 };
  }

  // Busy workbook (nightly job saving): the server answers SHEET_BUSY; we wait and retry, and say so.
  function api(path, opts) {
    opts = opts || {};
    var attempt = 0;
    function go() {
      var init = { method: opts.method || "GET", credentials: "same-origin", cache: "no-store", headers: {} };
      if (opts.body !== undefined) {
        init.headers["Content-Type"] = "application/json";
        init.headers["X-CSRF-Token"] = CSRF;
        init.body = JSON.stringify(opts.body);
      }
      return fetch(path, init).then(function (res) {
        if (res.status === 401) { window.location.href = "/login"; throw new Error("Please sign in again."); }
        return res.json().catch(function () { return {}; }).then(function (data) {
          if (res.status === 503 && data.code === "SHEET_BUSY" && attempt < 5) {
            attempt++;
            if (opts.onBusy) opts.onBusy(attempt);
            return sleep(1500 * attempt).then(go);
          }
          if (opts.onBusy) opts.onBusy(0);
          if (!res.ok) {
            var err = new Error(res.status === 503 && data.code === "SHEET_BUSY"
              ? "The sheet is still busy (probably the nightly update). Nothing was lost. Please try again in a minute."
              : (data.error || ("Request failed (" + res.status + ")")));
            err.code = data.code;
            throw err;
          }
          return data;
        });
      }, function () {
        if (opts.onBusy) opts.onBusy(0);
        throw new Error("Network error. Check your connection and try again.");
      });
    }
    return go();
  }

  var fieldClass = "w-full rounded-xl border border-line bg-black/40 px-3 py-2.5 text-base text-white placeholder:text-white/40 focus:border-pink focus:outline-none sm:text-sm";

  function notice(kind, text, onClose) {
    var styles = {
      ok: "border-ok/50 bg-ok/10 text-ok", warn: "border-warn/50 bg-warn/10 text-warn",
      error: "border-bad/50 bg-bad/10 text-bad", busy: "border-pink/50 bg-pink/10 text-pink-soft"
    }[kind];
    return h("div", { role: kind === "error" ? "alert" : "status", class: "flex items-start gap-2 rounded-xl border px-3 py-2 text-sm " + styles },
      kind === "busy" ? h("span", { class: "sd-spinner mt-0.5 shrink-0", "aria-hidden": "true" }) : null,
      h("div", { class: "min-w-0 flex-1 whitespace-pre-line", text: text }),
      onClose ? h("button", { type: "button", class: "shrink-0 px-1 text-white/60 hover:text-white", "aria-label": "Dismiss", onclick: onClose, text: "×" }) : null);
  }
  function chip(text, tone) {
    return h("span", { class: "inline-flex items-center rounded-full border px-2 py-0.5 text-xs " + (tone === "pink" ? "border-pink/60 text-pink-soft" : tone === "ok" ? "border-ok/60 text-ok" : "border-line text-white/75"), text: text });
  }
  function details(items) {
    var shown = items.filter(function (it) { return String(it[1] || "").trim(); });
    var box = h("div", { class: "mt-2 rounded-xl border border-line/60 bg-black/20 p-3" },
      shown.length ? h("dl", { class: "space-y-2 text-sm" }, shown.map(function (it) {
        return h("div", null, h("dt", { class: "text-xs uppercase tracking-wide text-white/50", text: it[0] }),
          h("dd", { class: "whitespace-pre-line break-words text-white/85", text: it[1] }));
      })) : h("p", { class: "text-sm text-white/50", text: "No extra details." }));
    return h("details", { class: "group mt-2" },
      h("summary", { class: "text-sm text-white/60 hover:text-white" },
        h("span", { class: "group-open:hidden", text: "▸ More details" }), h("span", { class: "hidden group-open:inline", text: "▾ Fewer details" })),
      box);
  }
  function busyText(n) { return n > 0 ? "Sheet busy, retrying… (attempt " + n + ")" : null; }
  function uniqSorted(arr) { var s = {}; arr.forEach(function (x) { if (x) s[x] = 1; }); return Object.keys(s).sort(); }

  // ---------------------------------------------------------------- Atlas badges ("N matching titles in <pool> (M in pool)")
  // Counts load lazily, in batches of 10, one request at a time, and are remembered for this page.
  var atlasOn = body.getAttribute("data-atlas") === "on";
  function fmt(n) { return Number(n || 0).toLocaleString("en-GB"); }
  var atlasCache = {}, atlasQueue = [], atlasTimer = null, atlasBusy = false;
  function atlasKey(t, s, g) { return [t || "", s || "", g || ""].join("\u0001"); }
  // "Find candidates" on a signal: a new Candidate Sourcing search for that job ad
  function candidatesHref(title, sub, group, jobUrl) {
    return "/sourcing/new" + (jobUrl ? "?jobUrl=" + encodeURIComponent(jobUrl) : "");
  }
  function matchLink(title, sub, group, jobUrl) {
    if (!jobUrl || !(title || sub)) return null;
    return h("a", { class: "sd-match-link", href: candidatesHref(title, sub, group, jobUrl), text: "Find candidates", title: "Start a Candidate Sourcing search for this job ad" });
  }
  function poolText(r) {
    var pools = (r.pools || []).join(" + ");
    if (r.n === null || r.n === undefined) return fmt(r.m) + " in " + pools + (r.index === "building" ? " · title index building…" : " · title index not built yet");
    return fmt(r.n) + " matching title" + (r.n === 1 ? "" : "s") + " in " + pools + " (" + fmt(r.m) + " in pool)";
  }
  function fillAtlas(el, r) {
    el.classList.remove("sd-atlas-none");
    if (r.none) { el.textContent = "No matching list"; el.classList.add("sd-atlas-none"); el.title = "No Atlas candidate list matches this role (see storage/atlas-list-map.json)"; }
    else if (r.error) { el.textContent = r.error === "rate" ? "Atlas: busy, try later" : "Atlas: unavailable"; }
    else { el.textContent = "Atlas: " + poolText(r); el.title = "Matched via " + r.reason + ". Click to see the candidates."; }
  }
  function atlasBadge(title, sub, group) {
    if (!atlasOn || !(title || sub)) return null;
    var a = h("a", { class: "sd-atlas-badge", href: candidatesHref(title, sub, group), text: "Atlas: …" });
    var key = atlasKey(title, sub, group);
    if (atlasCache[key]) fillAtlas(a, atlasCache[key]);
    else { atlasQueue.push({ key: key, el: a, item: { title: title || "", sub: sub || "", group: group || "" } }); if (!atlasTimer) atlasTimer = setTimeout(runAtlas, 60); }
    return a;
  }
  function runAtlas() {
    atlasTimer = null;
    if (atlasBusy) return;
    atlasQueue = atlasQueue.filter(function (q) {
      if (atlasCache[q.key]) { fillAtlas(q.el, atlasCache[q.key]); return false; }
      return document.body.contains(q.el); // cards re-rendered since: drop their stale badges
    });
    var seen = {}, batch = [];
    atlasQueue.forEach(function (q) { if (!seen[q.key] && batch.length < 10) { seen[q.key] = 1; batch.push(q); } });
    if (!batch.length) return;
    atlasBusy = true;
    var done = function (key, r) {
      atlasQueue = atlasQueue.filter(function (q) { if (q.key !== key) return true; fillAtlas(q.el, r); return false; });
    };
    api("/api/atlas/counts", { method: "POST", body: { items: batch.map(function (q) { return q.item; }) } })
      .then(function (res) {
        batch.forEach(function (q, i) { var r = (res.items || [])[i] || { error: "x" }; if (!r.error) atlasCache[q.key] = r; done(q.key, r); });
      }, function () { batch.forEach(function (q) { done(q.key, { error: "x" }); }); })
      .then(function () { atlasBusy = false; if (atlasQueue.length) setTimeout(runAtlas, 250); });
  }

  // ================================================================ Signals page
  function signalsPage() {
    var st = { view: null, loading: true, error: null, busy: null, notice: null, pending: {},
      roleGroup: "", companyType: "", search: "", hideTicked: false, showRejected: false, date: null };

    var header = h("section", { class: "space-y-3 rounded-2xl border border-line bg-card/80 p-3" });
    var msgs = h("div", { class: "space-y-2" });
    var list = h("ul", { class: "space-y-3" });
    clear(app);
    app.appendChild(h("div", { class: "space-y-4" }, header, msgs, list));

    function load() {
      st.loading = true; st.error = null; render();
      var qs = [];
      if (st.date) qs.push("date=" + encodeURIComponent(st.date));
      if (st.showRejected) qs.push("rejected=1");
      return api("/api/signals" + (qs.length ? "?" + qs.join("&") : ""), { onBusy: function (n) { st.busy = busyText(n); renderMsgs(); } })
        .then(function (v) { st.view = v; st.date = v.selectedDate; }, function (e) { st.error = e.message; })
        .then(function () { st.loading = false; render(); });
    }

    function patchRows(fn) { if (st.view) st.view.rows = st.view.rows.map(fn); }

    function act(row, action) {
      if (!row.key || st.pending[row.key]) return;
      st.notice = null;
      if (action === "untick") {
        if (row.untickLocked) {
          st.notice = { kind: "warn", text: row.company + ": Has decision makers, edit in Excel" + (row.verifyRows > 1 ? " (" + row.verifyRows + " rows in the verify tab)." : " (verify tab row " + row.verifyRow + ").") };
          return render();
        }
        if (!window.confirm('Remove "' + row.company + " – " + row.jobTitle + '" from "Signals to verify decision make"?\n\nThis deletes row ' + (row.verifyRow || "?") + " of that tab (rows below move up).")) return render();
      }
      if (action === "reject" && !window.confirm('Reject "' + row.company + " – " + row.jobTitle + '"?\n\nIt is hidden from your list (not written to the workbook). You can undo this with "Show rejected".')) return;
      st.pending[row.key] = true; render();
      api("/api/" + action, { method: "POST", body: { jobUrl: row.jobUrl }, onBusy: function (n) { st.busy = busyText(n); renderMsgs(); } })
        .then(function (res) {
          if (action === "tick") {
            patchRows(function (r) { return r.key === row.key ? Object.assign({}, r, { ticked: true, verifyRow: res.row, hasDecisionMaker: res.hasDecisionMaker, untickLocked: res.hasDecisionMaker, rejected: null }) : r; });
            st.notice = { kind: "ok", text: res.status === "already" ? row.company + " was already in the verify tab (row " + res.row + ")." : "Verified: added " + row.company + " to the verify tab (row " + res.row + ")." };
          } else if (action === "untick") {
            var removed = res.row;
            patchRows(function (r) {
              if (r.key === row.key) return Object.assign({}, r, { ticked: false, verifyRow: null, hasDecisionMaker: false, untickLocked: false });
              if (removed && r.verifyRow && r.verifyRow > removed) return Object.assign({}, r, { verifyRow: r.verifyRow - 1 });
              return r;
            });
            st.notice = { kind: "ok", text: res.status === "removed" ? "Removed " + row.company + " from the verify tab." : row.company + " was not in the verify tab." };
          } else if (action === "reject") {
            patchRows(function (r) { return r.key === row.key ? Object.assign({}, r, { rejected: res.rejected }) : r; });
            if (!st.showRejected) st.view.rows = st.view.rows.filter(function (r) { return r.key !== row.key; });
            st.view.counts.rejected++; st.view.counts.signals--;
            st.notice = { kind: "ok", text: "Rejected " + row.company + ". Turn on \"Show rejected\" to undo." };
          } else if (action === "unreject") {
            patchRows(function (r) { return r.key === row.key ? Object.assign({}, r, { rejected: null }) : r; });
            st.view.counts.rejected--; st.view.counts.signals++;
            st.notice = { kind: "ok", text: "Restored " + row.company + "." };
          }
        }, function (e) {
          if (e.code === "HAS_DECISION_MAKER") patchRows(function (r) { return r.key === row.key ? Object.assign({}, r, { untickLocked: true }) : r; });
          st.notice = { kind: "error", text: e.message };
        })
        .then(function () { delete st.pending[row.key]; render(); });
    }

    // "Rebuild index": starts a build (at most hourly) and keeps it going in ~20 s steps while this page is open.
    function rebuild(action) {
      st.indexing = true; st.notice = null; render();
      api("/api/atlas/index", { method: "POST", body: { action: action } })
        .then(function (r) {
          if (st.view) st.view.index = r;
          if (r.result === "done") { st.notice = { kind: "ok", text: "Title index built: " + fmt(r.entries) + " people." }; st.indexing = false; render(); return; }
          if (r.state === "running") { render(); setTimeout(function () { rebuild("continue"); }, r.result === "paused" ? 20000 : 300); return; }
          st.indexing = false; render();
        }, function (e) { st.notice = { kind: e.code === "REBUILD_TOO_SOON" ? "warn" : "error", text: e.message }; st.indexing = false; render(); });
    }
    function indexLine(ix) {
      if (!ix) return null;
      var text = ix.state === "running"
        ? "Title index: building… " + (ix.phase === "members" ? "reading pool members (" + ix.poolsScanned + " of " + ix.pools + " pools)" : fmt(ix.done) + " of " + fmt(ix.total) + " people")
        : st.indexing ? "Title index: starting… (reading the pools takes a moment)"
        : ix.builtAt ? "Title index: " + fmt(ix.entries) + " people · built " + when(ix.builtAt) : "Title index: not built yet";
      return h("div", { class: "flex flex-wrap items-center gap-2 text-sm text-white/70" },
        st.indexing ? h("span", { class: "sd-spinner" }) : null, h("span", { text: text }),
        h("button", { type: "button", class: "sd-btn-secondary", disabled: st.indexing, onclick: function () { rebuild(ix.state === "running" ? "continue" : "start"); },
          text: ix.state === "running" ? (st.indexing ? "Building…" : "Continue building") : "Rebuild index" }));
    }

    function renderHeader() {
      clear(header);
      var v = st.view;
      var isLatest = v && v.selectedDate && v.selectedDate === v.latestDate;
      var rows = v ? v.rows : [];
      var ticked = rows.filter(function (r) { return r.ticked && !r.rejected; }).length;
      var counter = v ? [h("strong", { class: "text-white", text: String(v.counts.signals) }), " signals " + (isLatest ? "today" : "on " + (v.selectedDate || "—")) + " · ",
        h("strong", { class: "text-pink-soft", text: String(ticked) }), " verified · ",
        h("strong", { class: "text-white/80", text: String(v.counts.rejected) }), " rejected"] : ["Loading…"];
      var dateSel = h("select", { class: fieldClass + " w-auto", disabled: !v || st.loading, "aria-label": "Block date",
        onchange: function (e) { st.date = e.target.value || null; load(); } },
        (v ? v.dates : []).map(function (d) { return h("option", { value: d, selected: d === v.selectedDate, text: d + (d === v.latestDate ? " (latest)" : "") }); }));
      var groups = uniqSorted(rows.map(function (r) { return r.roleGroup; }));
      var types = uniqSorted(rows.map(function (r) { return r.companyType; }));
      var search = h("input", { class: fieldClass + " col-span-2", type: "search", placeholder: "Search company, title, location…", value: st.search,
        oninput: function (e) { st.search = e.target.value; renderList(); } });
      var gSel = h("select", { class: fieldClass, "aria-label": "Role group", onchange: function (e) { st.roleGroup = e.target.value; renderList(); } },
        h("option", { value: "", text: "All role groups" }), groups.map(function (g) { return h("option", { value: g, selected: g === st.roleGroup, text: g }); }));
      var tSel = h("select", { class: fieldClass, "aria-label": "Company type", onchange: function (e) { st.companyType = e.target.value; renderList(); } },
        h("option", { value: "", text: "All company types" }), types.map(function (t) { return h("option", { value: t, selected: t === st.companyType, text: t }); }));
      header.appendChild(h("div", { class: "flex flex-wrap items-end justify-between gap-2" },
        h("div", null, h("h1", { class: "text-lg font-semibold", text: isLatest ? "Today's signals" : "Signals" }),
          h("p", { class: "text-sm text-white/70", "aria-live": "polite" }, counter)),
        h("label", { class: "text-sm" }, h("span", { class: "mb-1 block text-xs text-white/60", text: "Block date" }), dateSel)));
      header.appendChild(h("div", { class: "grid grid-cols-2 gap-2 sm:grid-cols-4" }, search, gSel, tSel));
      header.appendChild(h("div", { class: "flex flex-wrap gap-x-5 gap-y-2" },
        h("label", { class: "flex items-center gap-2 text-sm text-white/80" },
          h("input", { type: "checkbox", class: "h-5 w-5", checked: st.hideTicked, onchange: function (e) { st.hideTicked = e.target.checked; renderList(); } }), "Hide already verified"),
        h("label", { class: "flex items-center gap-2 text-sm text-white/80" },
          h("input", { type: "checkbox", class: "h-5 w-5", checked: st.showRejected, onchange: function (e) { st.showRejected = e.target.checked; load(); } }), "Show rejected")));
    }

    function renderMsgs() {
      clear(msgs);
      if (st.busy) msgs.appendChild(notice("busy", st.busy));
      if (st.notice) msgs.appendChild(notice(st.notice.kind, st.notice.text, function () { st.notice = null; renderMsgs(); }));
      if (st.error) msgs.appendChild(h("div", null, notice("error", st.error), h("button", { type: "button", class: "mt-1 text-sm underline", onclick: load, text: "Retry" })));
      if (st.loading && !st.view) msgs.appendChild(h("p", { class: "flex items-center gap-2 text-sm text-white/70" }, h("span", { class: "sd-spinner" }), " Reading the master sheet…"));
    }

    function card(row) {
      var href = safeHref(row.jobUrl);
      var pending = !!st.pending[row.key];
      var rejected = !!row.rejected;
      var tickbox = h("label", { class: "flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center rounded-xl border border-line bg-black/30", title: row.key ? "Verify" : "This row has no Job URL" },
        pending ? h("span", { class: "sd-spinner", "aria-label": "Saving" }) :
          h("input", { type: "checkbox", class: "h-6 w-6 cursor-pointer", checked: row.ticked, disabled: !row.key || rejected,
            "aria-label": (row.ticked ? "Untick " : "Verify ") + row.company + " – " + row.jobTitle,
            onchange: function () { act(row, row.ticked ? "untick" : "tick"); } }));
      var actions = h("div", { class: "mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" },
        href ? h("a", { href: href, target: "_blank", rel: "noopener noreferrer", class: "font-medium text-pink-soft underline-offset-2 hover:underline", text: "Open job ↗" })
          : h("span", { class: "text-white/50", text: row.jobUrl ? "Job URL: " + row.jobUrl : "No Job URL" }),
        row.ticked ? h("span", { class: "text-xs text-white/60", text: "In verify tab" + (row.verifyRows > 1 ? " · " + row.verifyRows + " decision makers" : row.verifyRow ? " · row " + row.verifyRow : "") + (row.verifyRows <= 1 && row.hasDecisionMaker ? " · decision maker filled" : "") }) : null,
        row.ticked && row.untickLocked ? h("span", { class: "text-xs text-warn", text: "Has decision makers, edit in Excel" }) : null,
        (!row.ticked && !rejected && row.key) ? h("button", { type: "button", class: "sd-btn-reject", disabled: pending, onclick: function () { act(row, "reject"); }, text: "Reject" }) : null,
        rejected ? h("span", { class: "text-xs text-white/60", text: "Rejected " + String(row.rejected.date).slice(0, 10) + " by " + row.rejected.user }) : null,
        rejected ? h("button", { type: "button", class: "sd-btn-secondary", disabled: pending, onclick: function () { act(row, "unreject"); }, text: "Undo reject" }) : null);
      return h("li", { class: "rounded-2xl border p-3 transition-colors " + (row.ticked ? "border-pink/70 bg-card-2" : "border-line bg-card") + (rejected ? " sd-rejected" : "") },
        h("div", { class: "flex gap-3" }, tickbox,
          h("div", { class: "min-w-0 flex-1" },
            h("h2", { class: "font-semibold leading-snug", text: row.company || "(no company)" }),
            h("p", { class: "text-sm text-white/85", text: row.jobTitle }),
            h("div", { class: "mt-1.5 flex flex-wrap gap-1.5" },
              row.roleGroup ? chip(row.roleGroup, "pink") : null, row.roleSubGroup ? chip(row.roleSubGroup, "pink") : null,
              row.companyType ? chip(row.companyType) : null, row.location ? chip(row.location) : null,
              atlasBadge(row.jobTitle, row.roleSubGroup, row.roleGroup), matchLink(row.jobTitle, row.roleSubGroup, row.roleGroup, row.jobUrl)),
            actions,
            details([["Notes", row.notes], ["Lemlist / Prior Outreach", row.priorOutreach], ["Verified Evidence", row.verifiedEvidence],
              ["Matched keyword", row.matchedKeyword], ["Source", row.source], ["Status", row.status], ["Domain", row.domain], ["My comments", row.myComments]]))));
    }

    function renderList() {
      clear(list);
      var v = st.view;
      if (!v) return;
      list.className = "space-y-3" + (st.loading ? " opacity-60" : "");
      var q = st.search.trim().toLowerCase();
      var rows = v.rows.filter(function (r) {
        if (st.roleGroup && r.roleGroup !== st.roleGroup) return false;
        if (st.companyType && r.companyType !== st.companyType) return false;
        if (st.hideTicked && r.ticked) return false;
        if (q && [r.company, r.jobTitle, r.location, r.matchedKeyword, r.domain, r.notes, r.roleSubGroup].join(" ").toLowerCase().indexOf(q) < 0) return false;
        return true;
      });
      if (!st.loading && v.rows.length === 0) list.appendChild(h("p", { class: "text-sm text-white/60", text: "No signals in this block." }));
      else if (v.rows.length && !rows.length) list.appendChild(h("p", { class: "text-sm text-white/60", text: "No signals match these filters." }));
      rows.forEach(function (r) { list.appendChild(card(r)); });
    }

    function render() { renderHeader(); renderMsgs(); renderList(); }
    load().then(function () { if (st.view && st.view.index && st.view.index.state === "running" && !st.indexing) rebuild("continue"); });
  }

  // ================================================================ Verified page
  // One card per verify-tab row (a job can have several decision makers), grouped under the job.
  // Every write sends the card's row number + Job URL; the server refuses if that row moved.
  // Two tracks with the same workflow: verify tab -> Decision Makers, and Hr signals -> HR Decision Makers.
  var VERIFIED_CFG = { view: "/api/verified", api: "/api/", title: "Signals to verify", rowWord: "verify", tabName: "verify tab", dm: "Decision Makers" };
  var HR_CFG = { view: "/api/hr", api: "/api/hr/", title: "HR signals", rowWord: "HR", tabName: "HR signals tab", dm: "HR Decision Makers" };
  function verifiedPage(cfg) {
    cfg = cfg || VERIFIED_CFG;
    var st = { jobs: null, warnings: [], loading: true, error: null, busy: null, notice: null, filter: "waiting", search: "", sticky: {} };
    var header = h("section", { class: "space-y-3 rounded-2xl border border-line bg-card/80 p-3" });
    var msgs = h("div", { class: "space-y-2" });
    var list = h("div", { class: "space-y-4" });
    clear(app);
    app.appendChild(h("div", { class: "space-y-4" }, header, msgs, list));

    function cardId(c) { return c.row + "|" + c.jobUrl; }
    function load() {
      st.loading = true; st.error = null; render();
      return api(cfg.view, { onBusy: function (n) { st.busy = busyText(n); renderMsgs(); } })
        .then(function (v) { st.jobs = v.jobs; st.warnings = v.warnings || []; }, function (e) { st.error = e.message; })
        .then(function () { st.loading = false; render(); });
    }
    function counts() {
      var c = { waiting: 0, ready: 0, sent: 0, all: 0 };
      (st.jobs || []).forEach(function (j) { j.cards.forEach(function (k) { c[k.status]++; c.all++; }); });
      return c;
    }
    function setFilter(f) { st.filter = f; st.sticky = {}; render(); }
    function updateCard(row, patch) {
      st.jobs.forEach(function (j) {
        j.cards = j.cards.map(function (c) { return c.row === row ? Object.assign({}, c, patch) : c; });
        j.sent = j.cards.filter(function (c) { return c.status === "sent"; }).length;
      });
    }
    function changedError(e, box) {
      clear(box);
      box.appendChild(notice("error", e.message));
      if (e.code === "ROW_CHANGED") box.appendChild(h("button", { type: "button", class: "sd-btn-secondary mt-1", onclick: load, text: "Refresh" }));
    }

    function renderHeader() {
      clear(header);
      var c = counts();
      var tab = function (f, label, n) {
        return h("button", { type: "button", "aria-pressed": st.filter === f ? "true" : "false", onclick: function () { setFilter(f); },
          class: "rounded-full border px-3 py-1.5 text-sm " + (st.filter === f ? "border-pink bg-pink/20 text-white" : "border-line text-white/70 hover:text-white") },
          label + " ", h("span", { class: "text-white/60", text: String(n) }));
      };
      header.appendChild(h("div", null, h("h1", { class: "text-lg font-semibold", text: cfg.title }),
        h("p", { class: "text-sm text-white/70" }, st.jobs ? [h("strong", { class: "text-pink-soft", text: String(c.waiting) }), " waiting · ",
          h("strong", { class: "text-white", text: String(c.ready) }), " ready to review · ", h("strong", { class: "text-ok", text: String(c.sent) }), " sent (decision makers)"] : ["Loading…"])));
      header.appendChild(h("div", { class: "flex flex-wrap gap-2" },
        tab("waiting", "Waiting for decision maker", c.waiting), tab("ready", "Ready to review", c.ready), tab("sent", "Sent", c.sent), tab("all", "All", c.all)));
      header.appendChild(h("input", { class: fieldClass, type: "search", placeholder: "Search company, title, person…", value: st.search,
        oninput: function (e) { st.search = e.target.value; renderList(); } }));
    }
    function renderMsgs() {
      clear(msgs);
      if (st.busy) msgs.appendChild(notice("busy", st.busy));
      if (st.notice) msgs.appendChild(notice(st.notice.kind, st.notice.text, function () { st.notice = null; renderMsgs(); }));
      st.warnings.forEach(function (w) { msgs.appendChild(notice("warn", w)); });
      if (st.error) msgs.appendChild(h("div", null, notice("error", st.error), h("button", { type: "button", class: "mt-1 text-sm underline", onclick: load, text: "Retry" })));
      if (st.loading && !st.jobs) msgs.appendChild(h("p", { class: "flex items-center gap-2 text-sm text-white/70" }, h("span", { class: "sd-spinner" }), " Reading the master sheet…"));
    }

    // ---------------------------------------------------------- one decision maker (one verify row)
    function dmCard(job, card, index) {
      var editable = !!job.key;
      var links = card.decisionMakers.length ? card.decisionMakers.slice() : [""];
      var errs = [];
      var msg = h("div", { class: "space-y-2" });
      var inputsBox = h("div", { class: "space-y-2" });
      var approveBox = h("div", { class: "mt-3" });
      var saveBtn;
      var body = { row: card.row, jobUrl: card.jobUrl };

      function dirty() { return JSON.stringify(links.map(function (s) { return s.trim(); }).filter(Boolean)) !== JSON.stringify(card.decisionMakers); }
      function drawInputs() {
        clear(inputsBox);
        links.forEach(function (l, i) {
          var input = h("input", { class: fieldClass + (errs[i] ? " border-bad" : ""), type: "url", inputmode: "url", autocapitalize: "off", spellcheck: "false",
            placeholder: "https://www.linkedin.com/in/…", value: l, "aria-label": "LinkedIn link " + (i + 1) + " (row " + card.row + ")",
            oninput: function (e) { links[i] = e.target.value; errs[i] = null; saveBtn.disabled = !dirty(); } });
          inputsBox.appendChild(h("div", null, h("div", { class: "flex gap-2" }, input,
            links.length > 1 ? h("button", { type: "button", class: "shrink-0 rounded-xl border border-line px-3 text-white/60 hover:text-white", "aria-label": "Remove link " + (i + 1),
              onclick: function () { links.splice(i, 1); errs.splice(i, 1); drawInputs(); saveBtn.disabled = !dirty(); }, text: "×" }) : null),
            errs[i] ? h("p", { class: "mt-1 text-xs text-bad", text: errs[i] }) : null));
        });
      }
      function save() {
        var v = validateLinks(links);
        if (v.errors.some(Boolean)) { errs = v.errors; drawInputs(); return; }
        if (v.tooMany) { clear(msg); msg.appendChild(notice("error", "At most 10 links per row.")); return; }
        if (!v.links.length && card.decisionMakers.length && !window.confirm("Clear the LinkedIn cell (column M) on " + cfg.rowWord + " row " + card.row + "?")) return;
        saveBtn.disabled = true; saveBtn.textContent = "Saving…"; clear(msg);
        api(cfg.api + "linkedin", { method: "POST", body: Object.assign({ links: v.links }, body), onBusy: function (n) { clear(msg); if (n) msg.appendChild(notice("busy", busyText(n))); } })
          .then(function (res) {
            st.sticky[cardId(card)] = true;
            updateCard(card.row, { decisionMakers: res.links, status: res.links.length ? "ready" : "waiting", canUndo: false, savedRow: res.row, sentDate: null });
            renderList();
          }, function (e) { saveBtn.disabled = false; saveBtn.textContent = "Save"; changedError(e, msg); });
      }
      function approve() {
        if (!window.confirm("Approve " + (card.dmName || "this decision maker") + " for " + job.company + " and add them to the \"" + cfg.dm + "\" tab?")) return;
        clear(approveBox); approveBox.appendChild(h("p", { class: "flex items-center gap-2 text-sm text-white/70" }, h("span", { class: "sd-spinner" }), " Adding to " + cfg.dm + "…"));
        api(cfg.api + "approve", { method: "POST", body: body, onBusy: function (n) { clear(msg); if (n) msg.appendChild(notice("busy", busyText(n))); } })
          .then(function (res) {
            st.sticky[cardId(card)] = true;
            st.jobs.forEach(function (j) { j.cards.forEach(function (c) { c.canUndo = false; }); });
            updateCard(card.row, { status: "sent", sentDate: res.sentDate, canUndo: res.status === "appended", approvedNote: res.status === "already" ? "already" : "new", approveError: null });
            renderList();
          }, function (e) { st.sticky[cardId(card)] = true; updateCard(card.row, { approveError: e.message, approveCode: e.code }); renderList(); });
      }
      function undo() {
        if (!window.confirm("Undo: remove the row just added to \"" + cfg.dm + "\" for " + (card.dmName || job.company) + "?")) return;
        api(cfg.api + "undo-approve", { method: "POST", body: body, onBusy: function (n) { clear(msg); if (n) msg.appendChild(notice("busy", busyText(n))); } })
          .then(function () { st.sticky[cardId(card)] = true; updateCard(card.row, { status: "ready", sentDate: null, canUndo: false, approvedNote: "undone", approveError: null }); renderList(); },
            function (e) { st.sticky[cardId(card)] = true; updateCard(card.row, { approveError: e.message, approveCode: e.code, canUndo: false }); renderList(); });
      }

      var dmInfo = [["Name (T)", card.dmName], ["Title (U)", card.dmTitle], ["Note (S)", card.dmNote]].filter(function (x) { return x[1]; });
      var dmBox = h("div", { class: "mt-2 rounded-xl border border-line/60 bg-black/20 p-3" },
        card.decisionMakers.length ? h("ul", { class: "space-y-1 text-sm" }, card.decisionMakers.map(function (l) {
          var hr = safeHref(l);
          return h("li", { class: "break-all" }, hr ? h("a", { href: hr, target: "_blank", rel: "noopener noreferrer", class: "text-pink-soft hover:underline", text: l }) : l);
        })) : h("p", { class: "text-sm text-white/50", text: "No LinkedIn yet (column M)." }),
        dmInfo.length ? h("dl", { class: "mt-2 space-y-1 text-sm" }, dmInfo.map(function (x) {
          return h("div", null, h("dt", { class: "inline text-white/50", text: x[0] + ": " }), h("dd", { class: "inline whitespace-pre-line text-white/85", text: x[1] }));
        })) : null);

      saveBtn = h("button", { type: "button", class: "rounded-xl bg-pink px-4 py-2 text-sm font-semibold text-white hover:brightness-110 disabled:opacity-50", disabled: true, onclick: save, text: "Save" });
      drawInputs();
      var editor = editable ? h("details", { class: "group mt-2" },
        h("summary", { class: "text-sm text-white/60 hover:text-white" },
          h("span", { class: "group-open:hidden", text: "▸ Edit LinkedIn (column M)" }), h("span", { class: "hidden group-open:inline", text: "▾ Edit LinkedIn (column M)" })),
        h("div", { class: "mt-2 space-y-2" }, inputsBox,
          h("div", { class: "flex flex-wrap items-center gap-2" },
            h("button", { type: "button", class: "rounded-xl border border-line px-3 py-2 text-sm text-white/80 hover:border-pink disabled:opacity-40",
              onclick: function () { if (links.length < 10) { links.push(""); drawInputs(); } }, text: "+ Add link" }),
            saveBtn))) : h("p", { class: "mt-2 text-sm text-warn", text: "This row has no Job URL, so it can't be edited safely here." });
      if (card.decisionMakers.length === 0 && editable) editor.setAttribute("open", "");

      if (card.status === "sent") {
        approveBox.appendChild(h("div", { class: "flex flex-wrap items-center gap-3" },
          h("span", { class: "sd-sent", text: "Sent ✓ " + (card.sentDate || "") }),
          card.approvedNote === "already" ? h("span", { class: "text-xs text-white/60", text: "(already in " + cfg.dm + ", nothing added)" }) : null,
          card.canUndo ? h("button", { type: "button", class: "sd-btn-secondary", onclick: undo, text: "Undo" }) : null));
      } else if (card.status === "ready" && editable) {
        approveBox.appendChild(h("button", { type: "button", class: "sd-btn-approve", onclick: approve, text: "✓ Approve → " + cfg.dm }));
      }
      if (card.approvedNote === "undone") approveBox.appendChild(h("p", { class: "mt-2 text-sm text-ok", text: "Undone: the row was removed from " + cfg.dm + "." }));
      if (card.approveError) changedError({ message: card.approveError, code: card.approveCode }, approveBox.appendChild(h("div", { class: "mt-2" })));

      var badge = card.status === "sent" ? chip("✓ Sent", "ok") : card.status === "ready" ? chip("Ready to review", "pink") : chip("Waiting for decision maker");
      return h("li", { class: "sd-dm-card " + (card.status === "sent" ? "border-ok/40" : card.status === "ready" ? "border-pink/50" : "border-line") },
        h("div", { class: "flex items-start justify-between gap-2" },
          h("div", { class: "min-w-0" },
            h("h4", { class: "font-semibold leading-snug", text: card.dmName || ("Decision maker " + (index + 1)) }),
            h("p", { class: "text-xs text-white/50", text: (card.dmTitle ? card.dmTitle + " · " : "") + cfg.rowWord + " row " + card.row })),
          badge),
        dmBox, editor,
        card.savedRow ? h("p", { class: "mt-2 text-sm font-medium text-ok", role: "status" }, "✓ Saved to master sheet ", h("span", { class: "text-white/40", text: "(row " + card.savedRow + ")" })) : null,
        msg, approveBox);
    }

    // ---------------------------------------------------------- one job (one or more decision makers)
    function jobGroup(job, cards) {
      var href = safeHref(job.jobUrl);
      var addMsg = h("div", { class: "space-y-2" });
      var addInput = h("input", { class: fieldClass, type: "url", inputmode: "url", autocapitalize: "off", spellcheck: "false",
        placeholder: "https://www.linkedin.com/in/…", "aria-label": "New decision maker LinkedIn for " + job.company });
      var addBtn = h("button", { type: "button", class: "sd-btn-secondary shrink-0", text: "Add" });
      addBtn.addEventListener("click", function () {
        var r = normaliseLinkedIn(addInput.value);
        clear(addMsg);
        if (!r.ok) { addMsg.appendChild(notice("error", r.error)); return; }
        addBtn.disabled = true; addBtn.textContent = "Adding…";
        api(cfg.api + "add-decision-maker", { method: "POST", body: { row: job.firstRow, jobUrl: job.jobUrl, link: r.url }, onBusy: function (n) { clear(addMsg); if (n) addMsg.appendChild(notice("busy", busyText(n))); } })
          .then(function (res) {
            st.sticky[res.row + "|" + job.jobUrl] = true;
            st.notice = { kind: "ok", text: "Added a decision maker for " + job.company + " (" + cfg.rowWord + " row " + res.row + ")." };
            return load();
          }, function (e) { addBtn.disabled = false; addBtn.textContent = "Add"; changedError(e, addMsg); });
      });
      var addForm = job.key ? h("details", { class: "group mt-3" },
        h("summary", { class: "text-sm font-medium text-pink-soft hover:text-white", text: "+ Add another decision maker" }),
        h("div", { class: "mt-2 space-y-2" }, h("div", { class: "flex gap-2" }, addInput, addBtn),
          h("p", { class: "text-xs text-white/50", text: "Adds a new row to the " + cfg.tabName + " for this job, with this LinkedIn in column M. Name, title and note (S/T/U) are filled in Excel." }),
          addMsg)) : null;

      var total = job.total;
      return h("li", { class: "rounded-2xl border border-line bg-card p-3" },
        h("div", { class: "flex items-start justify-between gap-2" },
          h("div", { class: "min-w-0" },
            h("h3", { class: "font-semibold leading-snug", text: job.company || "(no company)" }),
            h("p", { class: "text-sm text-white/85", text: job.jobTitle + " · " + total + " decision maker" + (total === 1 ? "" : "s") })),
          chip(job.sent + " of " + total + " sent", job.sent === total ? "ok" : job.sent ? "pink" : null)),
        h("div", { class: "mt-1.5 flex flex-wrap items-center gap-1.5 text-sm" },
          job.roleGroup ? chip(job.roleGroup, "pink") : null, job.roleSubGroup ? chip(job.roleSubGroup, "pink") : null,
          job.companyType ? chip(job.companyType) : null, job.location ? chip(job.location) : null,
          atlasBadge(job.jobTitle, job.roleSubGroup, job.roleGroup), matchLink(job.jobTitle, job.roleSubGroup, job.roleGroup, job.jobUrl),
          href ? h("a", { href: href, target: "_blank", rel: "noopener noreferrer", class: "ml-1 font-medium text-pink-soft hover:underline", text: "Open job ↗" }) : null),
        details([["Notes", job.notes], ["Lemlist / Prior Outreach", job.priorOutreach], ["Verified Evidence", job.verifiedEvidence], ["My comments", job.myComments]]),
        h("ul", { class: "mt-3 space-y-2" }, cards.map(function (c) { return dmCard(job, c, job.cards.indexOf(c)); })),
        addForm);
    }

    function renderList() {
      clear(list);
      if (!st.jobs) return;
      var q = st.search.trim().toLowerCase();
      var shownJobs = [];
      st.jobs.forEach(function (j) {
        var jobText = [j.company, j.jobTitle, j.location, j.roleGroup, j.roleSubGroup].join(" ").toLowerCase();
        var cards = j.cards.filter(function (c) {
          if (!st.sticky[cardId(c)] && st.filter !== "all" && c.status !== st.filter) return false;
          if (q && (jobText + " " + [c.dmName, c.dmTitle].join(" ").toLowerCase()).indexOf(q) < 0) return false;
          return true;
        });
        if (cards.length) shownJobs.push([j, cards]);
      });
      if (!shownJobs.length) { list.appendChild(h("p", { class: "text-sm text-white/60", text: "Nothing to show for this filter." })); return; }
      var groups = {}, order = [];
      shownJobs.forEach(function (x) { var k = x[0].dateFound || "No date"; if (!groups[k]) { groups[k] = []; order.push(k); } groups[k].push(x); });
      order.forEach(function (d) {
        list.appendChild(h("section", { class: "space-y-2" },
          h("h2", { class: "sd-date-heading", text: d + " · " + groups[d].length + " job" + (groups[d].length === 1 ? "" : "s") }),
          h("ul", { class: "space-y-3" }, groups[d].map(function (x) { return jobGroup(x[0], x[1]); }))));
      });
    }
    function render() { renderHeader(); renderMsgs(); renderList(); }
    load().then(function () { if (st.view && st.view.index && st.view.index.state === "running" && !st.indexing) rebuild("continue"); });
  }

  // ================================================================ Candidate Sourcing (Searches · New search · LinkedIn research · Settings · one search)
  // Job ad -> Claude brief (JP edits) -> background search (Prospeo + Atlas pool, rules, Claude scoring) -> shortlist ->
  // "Approve → Atlas" (behind SOURCING_WRITES + ATLAS_WRITES). Nothing here ever contacts a candidate. No inline styles (CSP).
  /** "↻ Refresh Atlas jobs" next to an Atlas job dropdown: reloads the list from Atlas (no cache), keeps the first option and the choice. */
  function sHasOption(sel, value) { return Array.prototype.some.call(sel.options, function (o) { return o.value === value; }); }
  function sRefreshJobs(sel, fill) {
    var note = h("span", { class: "sd-o-small sd-muted", role: "status", "aria-live": "polite" });
    var b = h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "↻ Refresh Atlas jobs" });
    b.addEventListener("click", function () {
      b.disabled = true;
      note.textContent = "Loading…";
      api("/api/sourcing/projects?fresh=1").then(function (d) {
        var keep = sel.value, list = d.projects || [];
        while (sel.options.length > 1) sel.remove(1);
        fill(list, keep);
        if (keep && !Array.prototype.some.call(sel.options, function (o) { return o.value === keep; })) sel.value = "";
        else sel.value = keep;
        sel.dispatchEvent(new Event("change"));
        note.textContent = "Updated – " + list.length + (list.length === 1 ? " job" : " jobs");
      }, function (e) { note.textContent = e.message; }).then(function () { b.disabled = false; });
    });
    return h("span", { class: "sd-o-wrap-xs" }, b, note);
  }
  function sField(label, input, hint) {
    var id = input.id || ("sf-" + Math.random().toString(36).slice(2, 9));
    input.id = id;
    return h("div", { class: "sd-s-field" }, h("label", { for: id, class: "sd-o-label", text: label }), input, hint ? h("span", { class: "sd-o-small sd-muted", text: hint }) : null);
  }
  function sInput(name, value, attrs) {
    var a = { class: "sd-input sd-s-input", type: "text", name: name, value: value === null || value === undefined ? "" : String(value) };
    Object.keys(attrs || {}).forEach(function (k) { a[k] = attrs[k]; });
    return h("input", a);
  }
  function sArea(name, value, rows) {
    var t = h("textarea", { class: "sd-k-textarea", name: name, rows: String(rows || 3) });
    t.value = value || "";
    return t;
  }
  function sLines(v) { return String(v || "").split(/\n/).map(function (x) { return x.trim(); }).filter(Boolean); }
  function sBanner(kind, text) { return h("p", { class: "sd-k-banner" + (kind ? " sd-k-banner-" + kind : ""), role: kind === "error" ? "alert" : "status", text: text }); }
  function sDate(iso) { return iso ? String(iso).replace("T", " ").slice(0, 16) : ""; }
  function sHead(title, sub, right) {
    return h("div", { class: "sd-o-titlebar" }, h("div", { class: "sd-o-stack-xs" }, h("h1", { class: "sd-o-h1", text: title }), sub ? h("p", { class: "sd-o-text sd-muted", text: sub }) : null), right || null);
  }
  function sSwitches(sw) {
    var off = [];
    if (!sw.ai) off.push("Claude API is off (ANTHROPIC_BACKEND = anthropic in config.php): new searches cannot start.");
    if (!sw.prospeo) off.push("Prospeo is off: only the Atlas pool is searched.");
    if (!sw.writes) off.push("Approve → Atlas is in preview mode (SOURCING_WRITES " + (sw.sourcingWrites ? "on" : "off") + ", ATLAS_WRITES " + (sw.atlasWrites ? "on" : "off") + "): nothing is revealed or written.");
    if (!sw.sharepoint) off.push("SharePoint saving is off (SOURCING_SHAREPOINT): the Excel file is a download.");
    return off.length ? sBanner("warn", off.join("\n")) : null;
  }

  // "Delete search" (search page + dashboard): confirmation with the "keep as already known" tick box (default off).
  // s = {id, title, company, createdAt, project}. Resolves {deleted, message} or null (cancelled); errors are thrown.
  function sDeleteSearch(s) {
    return new Promise(function (resolve, reject) {
      var name = (s.title || "(untitled)") + (s.company ? " – " + s.company : "");
      var dlg = h("dialog", { class: "sd-k-dialog", "aria-labelledby": "sd-s-del-title" });
      var keep = h("input", { type: "checkbox", id: "sd-s-del-keep", disabled: !s.project });
      var msg = h("div", { class: "sd-o-stack-xs" });
      var ok = h("button", { type: "button", class: "sd-btn sd-btn-on", text: "Delete search" });
      var done = function (v) { try { dlg.close(); } catch (e) { /* ignore */ } dlg.remove(); resolve(v); };
      dlg.appendChild(h("div", { class: "sd-o-stack-s" },
        h("h2", { id: "sd-s-del-title", class: "sd-o-h2", text: "Delete search" }),
        h("p", { class: "sd-k-dialog-text", text: "Delete '" + name + "' (" + String(s.createdAt || "").slice(0, 10) + ")? This removes the search, its shortlist, reserve, excluded list and notes from Signal Desk. People already approved to Atlas stay in Atlas. This can't be undone." }),
        h("p", { class: "sd-k-dialog-text", text: "The Excel file in SharePoint is not deleted. Delete the Excel file in Searches yourself if you don't need it." }),
        h("label", { class: "sd-o-wrap-xs sd-o-small", for: "sd-s-del-keep" }, keep, s.project ? "Keep these people as 'already known' for this Atlas job (" + s.project.name + ")" : "Keep these people as 'already known' (not possible: no Atlas job chosen)"),
        h("p", { class: "sd-o-small sd-muted", text: "Leave it off for a test search, so these people are not blocked in future searches." }),
        msg,
        h("div", { class: "sd-k-dialog-actions" }, h("button", { type: "button", class: "sd-btn", onclick: function () { done(null); }, text: "Cancel" }), ok)));
      ok.addEventListener("click", function () {
        ok.disabled = true; ok.textContent = "Deleting…"; clear(msg);
        api("/api/sourcing/delete", { method: "POST", body: { id: s.id, confirm: true, keepKnown: keep.checked } }).then(done, function (e) {
          ok.disabled = false; ok.textContent = "Delete search"; msg.appendChild(sBanner("error", e.message));
        });
      });
      dlg.addEventListener("cancel", function (e) { e.preventDefault(); done(null); });
      document.body.appendChild(dlg);
      if (dlg.showModal) dlg.showModal(); else dlg.setAttribute("open", "");
      dlg.querySelector(".sd-btn").focus();
    });
  }

  // ---- Searches (dashboard)
  function sourcingSearchesPage() {
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    root.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), "Loading searches…"));
    api("/api/sourcing").then(function (d) {
      clear(root);
      root.appendChild(sHead("Candidate searches", "Every search: shortlisted, excluded and approved people, and its Excel file.",
        h("a", { class: "sd-btn-link sd-btn-on", href: "/sourcing/new", text: "New search" })));
      var sw = sSwitches(d);
      if (sw) root.appendChild(sw);
      var flash = sessionStorage.getItem("sd-s-deleted");
      if (flash) { sessionStorage.removeItem("sd-s-deleted"); root.appendChild(sBanner("ok", flash)); }
      if (!d.searches.length) { root.appendChild(h("p", { class: "sd-o-text sd-muted", text: "No searches yet. Start one with New search." })); return; }
      var rows = d.searches.map(function (s) {
        var c = s.counts || {};
        var status = s.label || s.status;
        return h("tr", null,
          h("td", { class: "sd-left", text: sDate(s.createdAt) }),
          h("td", { class: "sd-left" }, h("a", { href: "/sourcing/search?id=" + encodeURIComponent(s.id), text: s.title || "(untitled)" })),
          h("td", { class: "sd-left", text: s.company || "" }),
          h("td", { class: "sd-left", text: s.project ? s.project.name + (s.project.company ? " · " + s.project.company : "") : "—" }),
          h("td", { class: "sd-left", text: status }),
          h("td", { text: fmt(c.shortlist) }), h("td", { text: fmt(c.reserve || 0) }), h("td", { text: fmt((c.excluded || 0) + (c.held || 0) + (c.rejected || 0)) }), h("td", { text: fmt(c.approved) }),
          h("td", { class: "sd-left" }, s.file && s.file.url ? h("a", { href: safeHref(s.file.url), target: "_blank", rel: "noopener", text: "Excel (SharePoint)" })
            : s.status === "done" || s.status === "linkedin" || s.status === "claude" ? h("a", { href: "/api/sourcing/file?id=" + encodeURIComponent(s.id), text: "Download Excel" }) : null),
          h("td", null, h("button", { type: "button", class: "sd-btn sd-btn-sm sd-btn-icon", title: "Delete search", "aria-label": "Delete search " + (s.title || "(untitled)") + (s.company ? " – " + s.company : "") + " (" + String(s.createdAt || "").slice(0, 10) + ")",
            text: "×", onclick: function () {
              sDeleteSearch(s).then(function (r) { if (r) { sessionStorage.setItem("sd-s-deleted", r.message); sourcingSearchesPage(); } });
            } })));
      });
      root.appendChild(h("div", { class: "sd-card sd-o-scroll" }, h("table", { class: "sd-o-table sd-o-table-wide" },
        h("thead", null, h("tr", null, ["Date", "Job", "Company", "Atlas job", "Status", "Shortlisted", "Reserve", "Excluded / held", "Approved", "File", ""].map(function (t, i) {
          return h("th", { class: i < 5 || i === 9 ? "sd-left" : null, text: t, "aria-label": i === 10 ? "Delete" : null });
        }))), h("tbody", null, rows))));
    }, function (e) { clear(root); root.appendChild(sBanner("error", e.message)); });
  }

  // ---- New search: one paste box. Claude reads the brief once; the Claude chat "Candidates filtering and scoring" does the research.
  function sourcingNewPage() {
    var params = new URLSearchParams(window.location.search);
    if (params.get("mode") === "auto") { sourcingAutoPage(); return; }
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    var text = h("textarea", { class: "sd-k-textarea sd-s-brief", id: "brief-text", name: "brief", rows: "18", maxlength: "50000", spellcheck: "false", "aria-describedby": "brief-count" });
    var count = h("p", { class: "sd-o-small sd-muted", id: "brief-count", text: "0 / 50,000 characters" });
    text.addEventListener("input", function () { count.textContent = text.value.length.toLocaleString("en-GB") + " / 50,000 characters"; });
    var project = h("select", { class: "sd-k-select", id: "brief-project", name: "projectId" }, h("option", { value: "", text: "Match automatically (company + title)" }));
    var needed = sInput("needed", "", { id: "brief-needed", type: "number", min: "5", max: "200", step: "1", placeholder: "from the brief (default 50)" });
    var contract = h("select", { class: "sd-k-select", id: "brief-contract", name: "contract" }, [["", "From the brief"], ["permanent", "Permanent"], ["freelance", "Freelance"]].map(function (o) { return h("option", { value: o[0], text: o[1] }); }));
    var projField = sField("Atlas job", project);
    projField.appendChild(sRefreshJobs(project, function (list) { loaded = true; fillBrief(list); }));
    var more = h("details", { class: "sd-s-more", id: "brief-more" }, h("summary", { class: "sd-o-small", text: "More options (filled in automatically)" }),
      h("div", { class: "sd-s-grid" }, projField, sField("Candidates needed", needed, "5 to 200; empty = the number in the brief, else 50."), sField("Permanent / Freelance", contract)));
    var loaded = false;
    function fillBrief(list) { list.forEach(function (p) { if (sHasOption(project, p.id)) return; project.appendChild(h("option", { value: p.id, text: p.name + (p.company ? " · " + p.company : "") })); }); }
    more.addEventListener("toggle", function () {
      if (!more.open || loaded) return;
      loaded = true;
      api("/api/sourcing/projects").then(function (d) { fillBrief(d.projects || []); }, function () { /* no Atlas list: matched automatically, or chosen later on the search page */ });
    });
    var msg = h("div", { class: "sd-o-stack-s", id: "brief-result", role: "status", "aria-live": "polite" });
    var go = h("button", { type: "button", class: "sd-btn sd-btn-on", id: "brief-send", text: "Send to Claude" });
    root.appendChild(sHead("New search", "Paste the job brief in any format. Claude reads it once (title, client, location, target, must-haves, weights); the Claude chat \"Candidates filtering and scoring\" does the research and writes the candidates back here."));
    root.appendChild(h("div", { class: "sd-card sd-o-pad sd-o-stack-s" },
      h("label", { for: "brief-text", class: "sd-o-label", text: "Paste the job brief" }), text, count, more,
      h("div", { class: "sd-o-wrap" }, go), msg,
      h("p", { class: "sd-o-small" }, h("a", { href: "/sourcing/new?mode=auto", id: "brief-auto", text: "Quick automatic search (Atlas + Prospeo)" }))));
    function say(kind, t) { clear(msg); if (t) msg.appendChild(sBanner(kind, t)); }
    go.addEventListener("click", function () {
      var body = { text: text.value };
      if (text.value.trim().length < 30) { say("error", "Paste the job brief (the whole text)."); text.focus(); return; }
      if (needed.value.trim() !== "") {
        var n = Number(needed.value);
        if (!(n >= 5 && n <= 200 && Math.floor(n) === n)) { say("error", "Candidates needed: a whole number from 5 to 200 (or leave it empty)."); more.open = true; needed.focus(); return; }
        body.needed = n;
      }
      if (contract.value) body.contract = contract.value;
      if (project.value) body.projectId = project.value;
      go.disabled = true;
      say("", "");
      msg.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), "Claude is reading the brief…"));
      api("/api/sourcing/chat", { method: "POST", body: body }).then(function (v) {
        window.location.href = "/sourcing/search?id=" + encodeURIComponent(v.search.id);
      }, function (e) { say("error", e.message); go.disabled = false; });
    });
  }

  // ---- Quick automatic search (Atlas + Prospeo): job URL (or pasted text) -> brief
  function sourcingAutoPage() {
    var params = new URLSearchParams(window.location.search);
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    var url = sInput("jobUrl", params.get("jobUrl") || "", { type: "url", placeholder: "https://…", autocomplete: "off" });
    var text = sArea("jobText", "", 12);
    var needed = sInput("needed", "50", { type: "number", min: "5", max: "200", step: "1", required: true });
    var pasteBox = sField("Job text (paste the whole advert)", text, "Used when the page cannot be read (LinkedIn, Indeed, login walls).");
    pasteBox.classList.add("sd-hidden");
    var msg = h("div", { class: "sd-o-stack-s" });
    var go = h("button", { type: "button", class: "sd-btn sd-btn-on", text: "Read the ad" });
    root.appendChild(sHead("Quick automatic search", "Atlas + Prospeo. Paste the job ad link. Claude reads it and proposes a brief you can edit before anything is searched.",
      h("a", { class: "sd-btn-link", href: "/sourcing/new", text: "Paste a brief instead" })));
    root.appendChild(h("div", { class: "sd-card sd-o-pad sd-o-stack-s" }, sField("Job URL", url), pasteBox,
      sField("Candidates needed", needed, "5 to 200. Atlas, Prospeo and LinkedIn work towards this number; the top ones are the shortlist, the rest go to Reserve."),
      h("div", { class: "sd-o-wrap" }, go), msg));
    function say(kind, t) { clear(msg); if (t) msg.appendChild(sBanner(kind, t)); }
    function brief(jobText) {
      say("", "");
      msg.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), "Claude is reading the ad…"));
      return api("/api/sourcing/brief", { method: "POST", body: { jobUrl: url.value.trim(), jobText: jobText, needed: Number(needed.value) } }).then(function (v) {
        window.location.href = "/sourcing/search?id=" + encodeURIComponent(v.search.id);
      }, function (e) { say("error", e.message); go.disabled = false; });
    }
    go.addEventListener("click", function () {
      var n = Number(needed.value);
      if (!(n >= 5 && n <= 200 && Math.floor(n) === n)) { say("error", "Candidates needed: a whole number from 5 to 200."); needed.focus(); return; }
      go.disabled = true;
      if (text.value.trim().length >= 200) { brief(text.value); return; }
      if (!url.value.trim()) { say("error", "Paste the job URL, or the job text."); go.disabled = false; return; }
      say("", "");
      msg.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), "Reading the job page…"));
      api("/api/sourcing/fetch", { method: "POST", body: { url: url.value.trim() } }).then(function (r) {
        if (r.ok) { text.value = r.text; return brief(r.text); }
        pasteBox.classList.remove("sd-hidden");
        say("warn", (r.reason || "The page could not be read.") + " Paste the job text below, then press Read the ad again.");
        text.focus(); go.disabled = false;
      }, function (e) { pasteBox.classList.remove("sd-hidden"); say("error", e.message + " Paste the job text instead."); go.disabled = false; });
    });
  }

  // ---- One search: brief editor (draft), live progress (running), results (done)
  function sourcingSearchPage() {
    var id = new URLSearchParams(window.location.search).get("id") || "";
    var st = { v: null, tab: "ready", busy: {}, msg: null, projects: null, polling: false };
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    function load() {
      return api("/api/sourcing/search?id=" + encodeURIComponent(id)).then(function (v) { st.v = v; render(); if (v.search.status === "running") poll(); else if (v.search.status === "linkedin" || v.search.status === "claude") watch(); },
        function (e) { clear(root); root.appendChild(sBanner("error", e.message)); });
    }
    function poll() { // the search runs one step per request while this page is open (and on the server's cron)
      if (st.polling) return;
      st.polling = true;
      (function next() {
        api("/api/sourcing/step", { method: "POST", body: { id: id } }).then(function (v) {
          st.v = v; render();
          if (v.search.status === "running") setTimeout(next, v.busy ? 3000 : 300); else st.polling = false;
        }, function (e) { st.msg = ["error", e.message]; st.polling = false; render(); });
      })();
    }
    function watch() { // waiting for LinkedIn research: refresh every minute while the page is open
      if (st.watching) return;
      st.watching = true;
      var waits = function () { return st.v && (st.v.search.status === "linkedin" || st.v.search.status === "claude"); };
      setTimeout(function () { st.watching = false; if (!document.hidden && waits()) { st.msg = null; load(); } else if (waits()) watch(); }, 60000);
    }
    function act(path, body, okMsg) {
      return api(path, { method: "POST", body: Object.assign({ id: id }, body) }).then(function (v) {
        st.v = v; st.msg = v.message ? [/^Not finished/.test(v.message) ? "error" : "ok", v.message] : okMsg ? ["ok", okMsg] : null; render(); return v;
      }, function (e) { st.msg = [e.code === "WRITES_OFF" ? "warn" : "error", e.message]; render(); throw e; });
    }
    function render() {
      clear(root);
      var v = st.v, s = v.search;
      root.appendChild(sHead(s.brief.title || "Search", [s.brief.company, s.project ? "Atlas job: " + s.project.name : null, s.contract === "freelance" ? "Freelance" : "Permanent", "created " + sDate(s.createdAt) + " by " + s.createdBy].filter(Boolean).join(" · "),
        h("div", { class: "sd-o-wrap" }, h("a", { class: "sd-btn-link", href: "/sourcing/searches", text: "All searches" }),
          h("button", { type: "button", class: "sd-btn", text: "Delete search", onclick: function () {
            sDeleteSearch({ id: s.id, title: s.brief.title, company: s.brief.company, createdAt: s.createdAt, project: s.project }).then(function (r) {
              if (r) { st.deleted = true; sessionStorage.setItem("sd-s-deleted", r.message); window.location.href = "/sourcing/searches"; }
            });
          } }))));
      var sw = sSwitches(v.switches);
      if (sw) root.appendChild(sw);
      // one source of truth for LinkedIn: while a run is in progress the server's banner replaces any older LinkedIn message
      var liBanner = s.linkedin && s.linkedin.banner;
      if (liBanner) root.appendChild(sBanner("ok", liBanner));
      if (st.msg && !(liBanner && /^LinkedIn research/.test(st.msg[1]))) root.appendChild(sBanner(st.msg[0], st.msg[1]));
      if (s.error) root.appendChild(sBanner("error", "Stopped: " + s.error));
      if (s.source === "claude") { renderChat(v); return; }
      if (s.status === "draft") { renderBrief(s); return; }
      if (s.status === "running") {
        root.appendChild(h("div", { class: "sd-card sd-o-pad sd-o-stack-s" },
          h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), "Searching… " + s.progress.text + " · step: " + s.phase + " · " + s.counts.raw + " profiles so far"),
          linkedinLine(s),
          h("ol", { class: "sd-s-log" }, s.log.slice(-12).map(function (l) { return h("li", { text: l }); })),
          h("p", { class: "sd-o-small sd-muted", text: "Keep this page open to follow it; the server also continues it every few minutes." })));
        return;
      }
      renderResults(v);
    }

    function renderBrief(s) {
      var b = s.brief;
      var f = {
        title: sInput("title", b.title), company: sInput("company", b.company), officeCity: sInput("officeCity", b.officeCity), officeAddress: sInput("officeAddress", b.officeAddress),
        seniority: sInput("seniority", b.seniority), titles: sArea("titles", b.titles.join("\n"), 4), keywords: sArea("keywords", b.keywords.join("\n"), 3),
        nice: sArea("niceToHaves", b.niceToHaves.join("\n"), 3), languages: sInput("languages", b.languages.join(", ")),
        distance: sInput("distanceKm", s.distanceKm, { type: "number", min: "5", max: "300", step: "5" }),
        needed: sInput("needed", s.needed, { type: "number", min: "5", max: "200", step: "1", required: true }),
        officeDays: h("select", { class: "sd-k-select", name: "officeDays" }, ["yes", "no", "unknown"].map(function (o) { return h("option", { value: o, selected: b.officeDays === o, text: o }); })),
        contract: h("select", { class: "sd-k-select", name: "contract" }, [["permanent", "Permanent"], ["freelance", "Freelance"]].map(function (o) { return h("option", { value: o[0], selected: s.contract === o[0], text: o[1] }); })),
        project: h("select", { class: "sd-k-select", name: "projectId" }, h("option", { value: "", text: "— pick the Atlas job —" }))
      };
      var musts = b.mustHaves.map(function (m) { return { text: m.text, check: m.check, allowUnverified: !!m.allowUnverified }; });
      var mustBox = h("div", { class: "sd-o-stack-xs" });
      function renderMusts() {
        clear(mustBox);
        musts.forEach(function (m, i) {
          var t = sInput("must" + i, m.text, { "aria-label": "Must-have " + (i + 1) });
          t.addEventListener("input", function () { m.text = t.value; });
          var c = h("select", { class: "sd-k-select", "aria-label": "Check type " + (i + 1) }, ["years", "tech", "language", "other"].map(function (o) { return h("option", { value: o, selected: m.check === o, text: o }); }));
          c.addEventListener("change", function () { m.check = c.value; });
          var u = h("input", { type: "checkbox", checked: m.allowUnverified });
          u.addEventListener("change", function () { m.allowUnverified = u.checked; });
          t.classList.add("sd-s-grow");
          mustBox.appendChild(h("div", { class: "sd-o-wrap sd-s-mustrow" }, t, c, h("label", { class: "sd-o-wrap-xs sd-o-small" }, u, "allow unverified (confirm on call)"),
            h("button", { type: "button", class: "sd-btn sd-btn-sm", "aria-label": "Remove must-have " + (i + 1), text: "Remove", onclick: function () { musts.splice(i, 1); renderMusts(); } })));
        });
        mustBox.appendChild(h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "+ Add must-have", onclick: function () { musts.push({ text: "", check: "tech", allowUnverified: false }); renderMusts(); } }));
      }
      renderMusts();
      function fillProjects(list, keep) {
        if (keep !== undefined) { list.forEach(function (p) { if (sHasOption(f.project, p.id)) return; f.project.appendChild(h("option", { value: p.id, text: (p.company ? p.company + " · " : "") + p.name })); }); st.projects = list; return; }
        list.forEach(function (p) { if (sHasOption(f.project, p.id)) return; f.project.appendChild(h("option", { value: p.id, selected: s.project && s.project.id === p.id, text: (p.company ? p.company + " · " : "") + p.name })); });
        if (s.project && !list.some(function (p) { return p.id === s.project.id; })) f.project.appendChild(h("option", { value: s.project.id, selected: true, text: s.project.name }));
      }
      if (st.projects) fillProjects(st.projects);
      else api("/api/sourcing/projects").then(function (r) { st.projects = r.projects; fillProjects(r.projects); }, function (e) { st.msg = ["error", "Atlas jobs: " + e.message]; });
      var projAuto = sField("Atlas job", f.project);
      projAuto.appendChild(sRefreshJobs(f.project, fillProjects));
      var save = h("button", { type: "button", class: "sd-btn", text: "Save brief" });
      var start = h("button", { type: "button", class: "sd-btn sd-btn-on", text: "Start search" });
      function payload() {
        return { contract: f.contract.value, distanceKm: Number(f.distance.value), needed: Number(f.needed.value), projectId: f.project.value, brief: {
          title: f.title.value, company: f.company.value, officeCity: f.officeCity.value, officeAddress: f.officeAddress.value, officeDays: f.officeDays.value,
          seniority: f.seniority.value, titles: sLines(f.titles.value), keywords: sLines(f.keywords.value), niceToHaves: sLines(f.nice.value),
          languages: f.languages.value.split(",").map(function (x) { return x.trim(); }).filter(Boolean),
          mustHaves: musts.filter(function (m) { return m.text.trim(); }) } };
      }
      save.addEventListener("click", function () { save.disabled = true; act("/api/sourcing/save", payload(), "Brief saved.").catch(function () {}); });
      start.addEventListener("click", function () {
        start.disabled = true;
        act("/api/sourcing/save", payload()).then(function () { return act("/api/sourcing/start", {}); }).then(function () { poll(); }, function () { start.disabled = false; });
      });
      root.appendChild(h("div", { class: "sd-card sd-o-pad sd-o-stack-s" },
        h("h2", { class: "sd-o-h2", text: "Brief (edit before searching)" }),
        s.jobUrl ? h("p", { class: "sd-o-small" }, "Ad: ", h("a", { href: safeHref(s.jobUrl), target: "_blank", rel: "noopener", text: s.jobUrl })) : null,
        h("div", { class: "sd-s-grid" }, sField("Job title", f.title), sField("Company", f.company), sField("Permanent / Freelance", f.contract), projAuto, sField("Candidates needed", f.needed, "5 to 200"),
          sField("Office city", f.officeCity), sField("Office address", f.officeAddress), sField("Office days", f.officeDays),
          sField("Distance limit (km, straight line)", f.distance, s.office ? "Office found on the map ✓" : "Office not found on the map: check the city (distance is then not checked)"),
          sField("Seniority", f.seniority), sField("Languages", f.languages, "Comma-separated")),
        h("h3", { class: "sd-o-strong", text: "Must-haves (a missing must-have excludes, whatever the score)" }), mustBox,
        h("div", { class: "sd-s-grid" }, sField("Search titles for Prospeo (one per line)", f.titles), sField("Keywords (one per line)", f.keywords), sField("Nice-to-haves (one per line)", f.nice)),
        h("p", { class: "sd-o-small sd-muted", text: "Limits for this search: Claude €" + s.limits.maxClaudeEur.toFixed(2) + " · Prospeo " + s.limits.maxProspeoCredits + " search credits · minimum score " + s.minScore + " (Settings). People already found for this Atlas job are skipped. Searching never reveals phones." }),
        h("div", { class: "sd-o-wrap" }, save, start)));
    }

    // LinkedIn research status: Waiting / Running since HH:MM (Claude session) / Done / Not started (reason), and the start button
    function linkedinLine(s) {
      var li = s.linkedin || {};
      var box = h("div", { class: "sd-o-wrap sd-o-small" }, h("span", { class: "sd-o-strong", text: "LinkedIn research: " }), h("span", { text: li.text || "" }),
        li.sessionUrl ? h("a", { href: safeHref(li.sessionUrl), target: "_blank", rel: "noopener", text: "Claude session" }) : null,
        s.verification ? h("span", { class: "sd-muted", text: "· " + s.verification.text }) : null);
      if ((s.status === "running" || s.status === "linkedin") && li.state !== "running" && li.state !== "off") {
        box.appendChild(h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "Start LinkedIn research now", onclick: function (e) {
          e.target.disabled = true; act("/api/sourcing/linkedin", {}).catch(function () {});
        } }));
      }
      return box;
    }

    // The candidate table (Ready for JP, All shortlisted, Reserve) for both kinds of search. Display only: phone, email, skills, gaps and the
    // separate language columns stay in the search file and the Excel. Fits 1366 px; on a narrower screen Actions, Score and Name stay put.
    function candTable(s, rows, chat) {
      var cols = [["act", "Actions"], ["score", "Score"], ["name", "Name"], ["title", "Current title"], ["co", "Current company"], ["loc", "Location"],
        ["emp", "Employment type"], ["lang", "Languages"], ["yrs", "Years exp."]];
      var sub = function (text, cls) { return text ? h("span", { class: "sd-s-sub" + (cls ? " " + cls : ""), text: text }) : null; };
      return h("div", { class: "sd-card sd-o-scroll sd-s-candwrap" }, h("table", { class: "sd-o-table sd-s-cands", id: "cand-results", "data-kind": chat ? "chat" : "auto" },
        h("colgroup", null, cols.map(function (c) { return h("col", { class: "sd-s-c-" + c[0] }); })),
        h("thead", null, h("tr", null, cols.map(function (c) { return h("th", { scope: "col", class: "sd-left", text: c[1] }); }))),
        h("tbody", null, rows.length ? rows.map(function (c) {
          var p = c.push || {};
          var actions = c.status === "approved" ? h("span", { class: "sd-o-strong sd-s-ok", text: "In Atlas ✓" })
            : h("div", { class: "sd-s-acts" },
              c.status === "shortlist" ? h("button", { type: "button", class: "sd-btn sd-btn-sm sd-btn-on", disabled: !!st.busy[c.id] || (chat && !s.project), title: chat && !s.project ? "Link the Atlas job first" : null,
                text: st.busy[c.id] ? "Working…" : "Approve → Atlas", "aria-label": "Approve " + c.name + " → Atlas", onclick: function () { approve(c); } }) : null,
              h("button", { type: "button", class: "sd-btn sd-btn-sm", disabled: !!st.busy[c.id], text: "Reject", "aria-label": "Reject " + c.name, onclick: function () { act("/api/sourcing/reject", { candidate: c.id }).catch(function () {}); } }),
              p.state === "error" ? sub(p.error, "sd-s-err") : null);
          var hover = chat ? c.breakdown : c.reason;
          var missing = chat && c.status === "shortlist" && c.notReady && c.notReady.length ? "Not ready: " + c.notReady.join("; ") : "";
          return h("tr", { "data-candidate": c.id },
            h("td", { class: "sd-left" }, actions),
            h("td", { class: "sd-left sd-o-num-strong" + (hover ? " sd-s-score" : ""), text: c.score === null ? "—" : String(c.score), title: hover || null,
              tabindex: hover ? "0" : null, "aria-label": hover ? "Score " + c.score + ": " + hover : null }),
            h("td", { class: "sd-left" }, h("div", { class: "sd-s-namecell" },
              h("span", { class: "sd-o-strong", text: c.name, title: chat && c.notes ? c.notes : null }),
              c.linkedin ? h("a", { class: "sd-s-li", href: safeHref(c.linkedin), target: "_blank", rel: "noopener noreferrer", text: "in", "aria-label": "LinkedIn profile of " + c.name + " (opens in a new tab)", title: "LinkedIn profile" }) : null),
              c.inAtlas || c.cvOnFile ? h("div", { class: "sd-s-tags" }, c.inAtlas ? h("span", { class: "sd-s-tag", text: "In Atlas" }) : null, c.cvOnFile ? h("span", { class: "sd-s-tag", text: "CV on file" }) : null) : null,
              sub(missing, "sd-s-err")),
            h("td", { class: "sd-left", text: c.title || "—" }),
            h("td", { class: "sd-left", text: c.company || "—" }),
            h("td", { class: "sd-left" }, h("span", { text: c.location || "Unknown" }), c.distanceKm === null || c.distanceKm === undefined ? null : sub(c.distanceKm + " km")),
            h("td", { class: "sd-left" }, h("span", { text: chat ? c.employmentType : c.employment }), chat && c.employmentEvidence ? sub(c.employmentEvidence, "sd-s-clamp") : null),
            h("td", { class: "sd-left", text: c.languages || "–" }),
            h("td", { class: "sd-left" }, h("span", { class: "sd-s-yrs", text: typeof c.yearsTotal === "number" ? c.yearsTotal + " yrs" : "–" }),
              typeof c.years === "number" && c.years !== c.yearsTotal ? sub(c.years + " relevant") : null));
        }) : h("tr", null, h("td", { class: "sd-left sd-muted", colspan: String(cols.length), text: "Nobody here yet." })))));
    }
    function renderResults(v) {
      var s = v.search, n = s.counts;
      var lists = { ready: [], shortlist: [], reserve: [], excluded: [] };
      v.candidates.forEach(function (c) { if (c.ready) lists.ready.push(c); });
      v.candidates.forEach(function (c) { (c.status === "shortlist" || c.status === "approved" ? lists.shortlist : c.status === "reserve" ? lists.reserve : lists.excluded).push(c); });
      root.appendChild(h("p", { class: "sd-o-text sd-o-strong", id: "search-label", text: s.label }));
      root.appendChild(h("div", { class: "sd-o-tiles" }, [["Found", s.progress.found + " of " + s.needed], ["Shortlisted", n.shortlist], ["Reserve", n.reserve], ["Approved → Atlas", n.approved],
        ["Excluded", n.excluded], ["Held back", n.held], ["Rejected", n.rejected]].map(function (t) {
        return h("div", { class: "sd-card sd-o-tile sd-c-accent" }, h("span", { class: "sd-o-tile-label sd-muted", text: t[0] }), h("span", { class: "sd-o-tile-value", text: typeof t[1] === "number" ? fmt(t[1]) : t[1] }));
      })));
      root.appendChild(h("p", { class: "sd-o-small sd-muted", text: s.progress.text + (s.known.excluded ? " · " + s.known.excluded + " skipped as already known for this Atlas job" : "") }));
      root.appendChild(linkedinLine(s));
      var file = s.file || {};
      var research = h("label", { class: "sd-o-wrap-xs sd-o-small" }, h("input", { type: "checkbox", checked: !!s.research.waiting, onchange: function (e) { act("/api/sourcing/research", { waiting: e.target.checked }).catch(function () {}); } }), "Waiting for LinkedIn research");
      root.appendChild(h("div", { class: "sd-o-wrap" },
        file.url ? h("a", { class: "sd-btn-link", href: safeHref(file.url), target: "_blank", rel: "noopener", text: "Excel in SharePoint" }) : null,
        h("a", { class: "sd-btn-link", href: "/api/sourcing/file?id=" + encodeURIComponent(s.id), text: "Download Excel" }),
        h("button", { type: "button", class: "sd-btn", text: "Save Excel again", onclick: function () { act("/api/sourcing/publish", {}).then(load, function () {}); } }),
        research));
      if (file.error) root.appendChild(sBanner(file.permission ? "warn" : "error", "Excel not saved to SharePoint: " + file.error + (file.permission ? "\n" + file.permission : "")));
      root.appendChild(h("div", { class: "sd-o-wrap", role: "tablist" }, [["ready", "Ready for JP (" + lists.ready.length + ")"], ["shortlist", "All shortlisted (" + lists.shortlist.length + ")"], ["reserve", "Reserve (" + lists.reserve.length + ")"],
        ["excluded", "Excluded & held back (" + lists.excluded.length + ")"], ["notes", "Notes"]].map(function (t) {
        return h("button", { type: "button", role: "tab", "aria-selected": st.tab === t[0] ? "true" : "false", class: "sd-btn" + (st.tab === t[0] ? " sd-btn-on" : ""), text: t[1], onclick: function () { st.tab = t[0]; render(); } });
      })));
      if (st.tab === "notes") { root.appendChild(notes(s)); return; }
      if (st.tab === "excluded") {
        root.appendChild(h("div", { class: "sd-card sd-o-scroll" }, h("table", { class: "sd-o-table" },
          h("thead", null, h("tr", null, ["Name", "Company", "Title", "LinkedIn", "Reason", ""].map(function (t) { return h("th", { class: "sd-left", text: t }); }))),
          h("tbody", null, lists.excluded.map(function (c) {
            return h("tr", null, h("td", { class: "sd-left", text: c.name }), h("td", { class: "sd-left", text: c.company }), h("td", { class: "sd-left", text: c.title }),
              h("td", { class: "sd-left" }, c.linkedin ? h("a", { href: safeHref(c.linkedin), target: "_blank", rel: "noopener", text: "Profile" }) : null),
              h("td", { class: "sd-left", text: c.why || c.status }),
              h("td", { class: "sd-left" }, c.status === "held" ? h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "Release", onclick: function (e) { e.target.disabled = true; act("/api/sourcing/release", { candidate: c.id }).catch(function () {}); } }) : null));
          })))));
        return;
      }
      var rows = st.tab === "reserve" ? lists.reserve : st.tab === "ready" ? lists.ready : lists.shortlist;
      if (st.tab === "ready") root.appendChild(h("p", { class: "sd-o-small sd-muted", id: "ready-help", text: lists.ready.length
        ? "Shortlisted, verified on LinkedIn, nothing left to check on LinkedIn (a \"confirm on call\" note may remain)."
        : "Nobody is ready yet: shortlisted people appear here once they are verified on LinkedIn with nothing left to check (see All shortlisted)." }));
      if (st.tab === "reserve") root.appendChild(h("p", { class: "sd-o-small sd-muted", text: "Qualified, but beyond the " + s.needed + " needed. When someone on the shortlist is rejected, held back or fails the LinkedIn check, the best reserve person moves up (see Notes)." }));
      root.appendChild(candTable(s, rows, false));
    }
    // Claude chat search: the chat's own scores and columns; "Ready for JP" = shortlisted + phone verified + employment type,
    // mandatory French / English and location as the brief asks.
    function projectPicker(s) {
      var box = h("div", { class: "sd-o-wrap", id: "search-project" });
      var sel = h("select", { class: "sd-k-select", id: "search-project-select", "aria-label": "Atlas job" }, h("option", { value: "", text: "— choose the Atlas job —" }));
      var btn = h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "Link", disabled: true, onclick: function () {
        btn.disabled = true; act("/api/sourcing/save", { projectId: sel.value }, "Atlas job linked.").catch(function () {});
      } });
      sel.addEventListener("change", function () { btn.disabled = !sel.value; });
      var fillSel = function (list) { list.forEach(function (p) { if (sHasOption(sel, p.id)) return; sel.appendChild(h("option", { value: p.id, text: p.name + (p.company ? " · " + p.company : ""), selected: s.project && s.project.id === p.id })); }); };
      var refresh = sRefreshJobs(sel, fillSel);
      var loadList = function () {
        api("/api/sourcing/projects").then(function (d) { fillSel(d.projects || []); }, function (e) { box.appendChild(h("span", { class: "sd-o-small sd-s-err", text: e.message })); });
      };
      if (s.project) {
        box.appendChild(h("span", { class: "sd-o-text", text: "Atlas job: " + s.project.name + (s.project.company ? " · " + s.project.company : "") }));
        var change = h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "Change", onclick: function () { change.remove(); box.appendChild(sel); box.appendChild(btn); box.appendChild(refresh); loadList(); } });
        box.appendChild(change);
      } else {
        box.appendChild(h("span", { class: "sd-o-text sd-o-strong", id: "search-project-none", text: "Atlas job: not linked – choose" }));
        box.appendChild(sel); box.appendChild(btn); box.appendChild(refresh); loadList();
      }
      return box;
    }
    function renderChat(v) {
      var s = v.search, n = s.counts;
      var lists = { ready: [], shortlist: [], reserve: [], excluded: [] };
      v.candidates.forEach(function (c) {
        if (c.ready) lists.ready.push(c);
        (c.status === "shortlist" || c.status === "approved" ? lists.shortlist : c.status === "reserve" ? lists.reserve : lists.excluded).push(c);
      });
      root.appendChild(h("p", { class: "sd-o-text sd-o-strong", id: "search-label", text: s.label }));
      root.appendChild(h("p", { class: "sd-o-small sd-muted", text: "Source: Claude chat \"Candidates filtering and scoring\" · " + (s.contract === "freelance" ? "Freelance" : "Permanent") + " · " + s.needed + " needed · location within " + s.distanceKm + " km of " + (s.brief.officeCity || "the office (unknown)") }));
      root.appendChild(projectPicker(s));
      root.appendChild(h("div", { class: "sd-o-tiles" }, [["Found", Math.min(s.progress.found, s.needed) + " of " + s.needed], ["Ready for JP", lists.ready.length], ["Shortlisted", n.shortlist], ["Reserve", n.reserve],
        ["Approved → Atlas", n.approved], ["Excluded", n.excluded], ["Rejected", n.rejected]].map(function (t) {
        return h("div", { class: "sd-card sd-o-tile sd-c-accent" }, h("span", { class: "sd-o-tile-label sd-muted", text: t[0] }), h("span", { class: "sd-o-tile-value", text: typeof t[1] === "number" ? fmt(t[1]) : t[1] }));
      })));
      if (s.status === "claude" && !v.candidates.length) root.appendChild(sBanner("", s.chat && s.chat.state === "running"
        ? "Claude is researching this search. The candidates appear here when the chat saves them."
        : "Waiting for Claude: the chat \"Candidates filtering and scoring\" picks this brief up on the LinkedIn research page."));
      var file = s.file || {};
      root.appendChild(h("div", { class: "sd-o-wrap" },
        file.url ? h("a", { class: "sd-btn-link", href: safeHref(file.url), target: "_blank", rel: "noopener", text: "Excel in SharePoint" }) : null,
        h("a", { class: "sd-btn-link", href: "/api/sourcing/file?id=" + encodeURIComponent(s.id), text: "Download Excel" }),
        h("button", { type: "button", class: "sd-btn", text: "Save Excel again", onclick: function () { act("/api/sourcing/publish", {}).then(load, function () {}); } })));
      if (file.error) root.appendChild(sBanner(file.permission ? "warn" : "error", "Excel not saved to SharePoint: " + file.error + (file.permission ? "\n" + file.permission : "")));
      root.appendChild(h("div", { class: "sd-o-wrap", role: "tablist" }, [["ready", "Ready for JP (" + lists.ready.length + ")"], ["shortlist", "All shortlisted (" + lists.shortlist.length + ")"], ["reserve", "Reserve (" + lists.reserve.length + ")"],
        ["excluded", "Excluded (" + lists.excluded.length + ")"], ["notes", "Notes & brief"]].map(function (t) {
        return h("button", { type: "button", role: "tab", "aria-selected": st.tab === t[0] ? "true" : "false", class: "sd-btn" + (st.tab === t[0] ? " sd-btn-on" : ""), text: t[1], onclick: function () { st.tab = t[0]; render(); } });
      })));
      if (st.tab === "notes") { root.appendChild(chatNotes(s)); return; }
      if (st.tab === "excluded") {
        root.appendChild(h("div", { class: "sd-card sd-o-scroll" }, h("table", { class: "sd-o-table" },
          h("thead", null, h("tr", null, ["Score", "Name", "Title", "Company", "LinkedIn", "Reason"].map(function (t) { return h("th", { class: t === "Score" ? null : "sd-left", text: t }); }))),
          h("tbody", null, lists.excluded.map(function (c) {
            return h("tr", null, h("td", { text: c.score === null ? "—" : String(c.score) }), h("td", { class: "sd-left", text: c.name }), h("td", { class: "sd-left", text: c.title }), h("td", { class: "sd-left", text: c.company }),
              h("td", { class: "sd-left" }, c.linkedin ? h("a", { href: safeHref(c.linkedin), target: "_blank", rel: "noopener", text: "Profile" }) : null),
              h("td", { class: "sd-left", text: c.why || c.status }));
          })))));
        return;
      }
      var rows = st.tab === "reserve" ? lists.reserve : st.tab === "ready" ? lists.ready : lists.shortlist;
      if (st.tab === "ready") root.appendChild(h("p", { class: "sd-o-small sd-muted", id: "ready-help", text: "Shortlisted, phone verified, employment type as the brief (" + (s.contract === "freelance" ? "Freelance" : "Permanent") + ")"
        + (s.mandatoryLangs && s.mandatoryLangs.length ? ", " + s.mandatoryLangs.map(function (l) { return l.charAt(0).toUpperCase() + l.slice(1); }).join(" / ") + " confirmed (mandatory)" : "")
        + ", within " + s.distanceKm + " km." + (lists.ready.length ? "" : " Nobody yet: see All shortlisted for what is missing.") }));
      if (st.tab === "reserve") root.appendChild(h("p", { class: "sd-o-small sd-muted", text: "Ranked below the top " + s.needed + " by the chat's score. When someone on the shortlist is rejected, the best reserve person moves up." }));
      root.appendChild(candTable(s, rows, true));
    }
    function chatNotes(s) {
      var b = s.brief;
      var rows = [["Status", s.label], ["Candidates needed", String(s.needed)], ["Found", s.progress.text], ["Atlas job", s.project ? s.project.name + " · " + s.project.company : "not linked"],
        ["Engagement", s.contract === "freelance" ? "Freelance" : "Permanent"], ["Location", [b.officeAddress, b.officeCity].filter(Boolean).join(", ") + " · within " + s.distanceKm + " km"],
        ["Must-haves", b.mustHaves.map(function (m) { return m.text; }).join("\n")], ["Nice-to-haves", b.niceToHaves.join("\n")], ["Languages", b.languages.join(", ")], ["Seniority", b.seniority],
        ["Scoring weights", (b.weights || []).map(function (w) { return w.criterion + ": " + w.weight; }).join("\n")],
        ["Named to include", (b.include || []).map(function (p) { return [p.name, p.linkedin, p.note].filter(Boolean).join(" · "); }).join("\n")],
        ["Named to exclude", (b.exclude || []).map(function (p) { return [p.name, p.linkedin, p.note].filter(Boolean).join(" · "); }).join("\n")],
        ["Already known (excluded)", s.known.excluded + " (earlier searches " + s.known.earlier + ", in the Atlas job " + s.known.atlas + ")"],
        ["Progress log", s.log.join("\n")]];
      return h("div", { class: "sd-card sd-o-pad sd-o-stack-s" }, h("dl", { class: "sd-k-dl" }, rows.filter(function (r) { return String(r[1] || "").trim(); }).map(function (r) {
        return h("div", { class: "sd-s-note" }, h("dt", { class: "sd-o-label", text: r[0] }), h("dd", { class: "sd-o-text sd-s-pre", text: r[1] }));
      })), h("h3", { class: "sd-o-strong", text: "Brief (as pasted)" }), h("pre", { class: "sd-s-format sd-s-brieftext", id: "search-brief", text: s.briefText || "" }));
    }
    function approve(c) {
      st.busy[c.id] = true; render();
      // first call without confirm: the server answers what will happen (credits, Atlas job)
      api("/api/sourcing/approve", { method: "POST", body: { id: id, candidate: c.id, confirm: false } }).then(function (v) {
        st.v = v; st.msg = v.message ? [/^Not finished/.test(v.message) ? "error" : "ok", v.message] : null; st.busy[c.id] = false; render();
      }, function (e) {
        if (e.code !== "CONFIRM_REQUIRED") { st.msg = ["error", e.message]; st.busy[c.id] = false; render(); return; }
        confirmDialog("Approve → Atlas", e.message, "Approve").then(function (yes) {
          if (!yes) { st.busy[c.id] = false; render(); return; }
          act("/api/sourcing/approve", { candidate: c.id, confirm: true }).catch(function () {}).then(function () { st.busy[c.id] = false; render(); });
        });
      });
    }
    function notes(s) {
      var b = s.brief, u = s.usage;
      var rows = [["Status", s.label], ["Candidates needed", String(s.needed)], ["Found", s.progress.text], ["Minimum score", s.minScore + "/100"],
        ["Already known (skipped)", s.known.excluded + " (earlier searches " + s.known.earlier + ", in the Atlas job " + s.known.atlas + ")"],
        ["LinkedIn", (s.linkedin ? s.linkedin.text : "") + (s.verification ? " · " + s.verification.text : "")],
        ["Job ad", s.jobUrl], ["Atlas job", s.project ? s.project.name + " · " + s.project.company : ""], ["Contract", s.contract], ["Office", [b.officeAddress, b.officeCity].filter(Boolean).join(", ") + " · office days: " + b.officeDays],
        ["Distance limit", s.distanceKm + " km (straight line)"], ["Seniority", b.seniority], ["Must-haves", b.mustHaves.map(function (m) { return m.text + " [" + m.check + "]" + (m.allowUnverified ? " (unverified allowed)" : ""); }).join("\n")],
        ["Nice-to-haves", b.niceToHaves.join("\n")], ["Languages", b.languages.join(", ")], ["Searched titles", (u.titles && u.titles.length ? u.titles : b.titles).join(", ")], ["Searched location", u.location || "Belgium"],
        ["Keywords", b.keywords.join(", ")], ["Clients held back", s.clients.join(", ")],
        ["Prospeo search credits", u.prospeoCredits + " of " + s.limits.maxProspeoCredits], ["Claude spend", "€" + Number(u.claudeEur).toFixed(3) + " in " + u.claudeCalls + " calls (limit €" + Number(s.limits.maxClaudeEur).toFixed(2) + ")"],
        ["Progress log", s.log.join("\n")]];
      return h("div", { class: "sd-card sd-o-pad" }, h("dl", { class: "sd-k-dl" }, rows.filter(function (r) { return String(r[1] || "").trim(); }).map(function (r) {
        return h("div", { class: "sd-s-note" }, h("dt", { class: "sd-o-label", text: r[0] }), h("dd", { class: "sd-o-text sd-s-pre", text: r[1] }));
      })));
    }
    load();
  }

  // ---- LinkedIn research (worked by a Claude-in-Chrome task, or by hand): plain labelled inputs with stable ids, never reveals phones.
  // Per search: 1) verify the shortlisted Atlas/Prospeo people (highest score first), 2) add new people until the target is reached.
  function sourcingResearchPage() {
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    var flash = null; // the last result, shown above the list after it reloads
    var bulkLast = null; // the last Bulk verify / Bulk add result: { search, kind, message, results }
    function load() {
      api("/api/sourcing/research").then(render, function (e) { clear(root); root.appendChild(sBanner("error", e.message)); });
    }
    function labelled(id, label, inp) {
      inp.id = id;
      return h("div", { class: "sd-s-field" }, h("label", { for: id, class: "sd-o-label", text: label }), inp);
    }
    function textInput(name, type, required) {
      return h("input", { class: "sd-input sd-s-input", type: type || "text", name: name, required: !!required, autocomplete: "off" });
    }
    function budgetCard(b) {
      var inp = h("input", { class: "sd-input sd-s-input", type: "text", inputmode: "numeric", name: "opened", value: String(b.opened), "aria-describedby": "research-budget-help" });
      var msg = h("div", { id: "research-budget-result", role: "status", "aria-live": "polite" });
      var save = h("button", { type: "button", class: "sd-btn", id: "research-budget-save", text: "Save profiles opened today" });
      save.addEventListener("click", function () {
        save.disabled = true; clear(msg);
        api("/api/sourcing/research/budget", { method: "POST", body: { opened: String(inp.value).trim() } }).then(function () { load(); },
          function (e) { msg.appendChild(sBanner("error", e.message)); save.disabled = false; });
      });
      return h("section", { class: "sd-card sd-o-pad sd-o-stack-s", id: "research-budget", "aria-label": "Daily LinkedIn profile budget" },
        h("p", { class: "sd-o-text sd-o-strong", id: "research-budget-text", text: "LinkedIn " + b.text + (b.used ? ": budget used up, stop for today (the next run continues)" : "") }),
        h("div", { class: "sd-o-wrap" }, labelled("research-budget-opened", "Profiles opened today", inp), save),
        h("p", { class: "sd-o-small sd-muted", id: "research-budget-help", text: "Enter the total (e.g. 34), or +N to add N profiles opened (e.g. +1, +12)." }), msg);
    }
    function render(d) {
      clear(root);
      root.appendChild(sHead("LinkedIn research", "Searches waiting for Claude (pasted briefs), then searches waiting for LinkedIn research. Phones are never revealed by this page."));
      if (flash) { root.appendChild(h("div", { id: "research-message", role: "status" }, sBanner("ok", flash))); flash = null; }
      var cl = d.claude || [];
      var claudeSec = h("section", { class: "sd-o-stack-s", id: "claude-queue", "aria-labelledby": "claude-queue-h" },
        h("h2", { class: "sd-o-h2", id: "claude-queue-h", text: "Waiting for Claude (" + cl.length + ")" }));
      if (!cl.length) claudeSec.appendChild(h("p", { class: "sd-o-text sd-muted", id: "claude-empty", text: "No pasted brief is waiting for Claude." }));
      cl.forEach(function (s) { claudeSec.appendChild(chatCard(s)); });
      root.appendChild(claudeSec);
      root.appendChild(h("h2", { class: "sd-o-h2", id: "linkedin-queue-h", text: "Waiting for LinkedIn research (" + d.searches.length + ")" }));
      root.appendChild(budgetCard(d.budget));
      if (d.run) root.appendChild(h("p", { class: "sd-o-small sd-muted", id: "research-run", text: "A LinkedIn run is in progress for search " + d.run.search + "." }));
      if (!d.searches.length) { root.appendChild(h("p", { class: "sd-o-text sd-muted", id: "research-empty", text: "No search is waiting for LinkedIn research." })); return; }
      d.searches.forEach(function (s) { root.appendChild(searchCard(s, d.budget)); });
    }
    function searchCard(s, budget) {
      var fid = "research-" + s.id;
      var result = h("div", { id: fid + "-result", role: "status", "aria-live": "polite" });
      function fail(btn) { return function (err) { clear(result); result.appendChild(sBanner("error", err.message)); if (btn) btn.disabled = false; }; }
      var startBtn = h("button", { type: "button", class: "sd-btn", id: fid + "-start", text: "Start research", disabled: s.linkedin.state === "running", onclick: function () {
        startBtn.disabled = true;
        api("/api/sourcing/research/start", { method: "POST", body: { id: s.id } }).then(render, fail(startBtn));
      } });
      var done = h("button", { type: "button", class: "sd-btn", id: fid + "-done", text: "Research done", onclick: function () {
        done.disabled = true;
        api("/api/sourcing/research/done", { method: "POST", body: { id: s.id } }).then(load, fail(done));
      } });
      var card = h("section", { class: "sd-card sd-o-pad sd-o-stack-s", id: fid, "aria-labelledby": fid + "-h", "data-search": s.id },
        h("div", { class: "sd-o-between" }, h("h2", { class: "sd-o-h2", id: fid + "-h", text: s.title + " · " + s.company }), h("div", { class: "sd-o-wrap" }, startBtn, done)),
        h("p", { class: "sd-o-small sd-muted", text: (s.project ? "Atlas job: " + s.project.name + " · " : "") + (s.contract === "freelance" ? "Freelance" : "Permanent") + " · search " + s.id + " · created " + sDate(s.createdAt) }),
        h("p", { class: "sd-o-text sd-o-strong", id: fid + "-progress", text: s.progress.text }),
        h("p", { class: "sd-o-text", id: fid + "-verification", text: s.verification.text + " · LinkedIn research: " + s.linkedin.text }),
        s.jobUrl ? h("p", { class: "sd-o-small" }, "Job ad: ", h("a", { href: safeHref(s.jobUrl), target: "_blank", rel: "noopener", text: s.jobUrl })) : null,
        result,
        h("h3", { class: "sd-o-strong", text: "Rules" }), h("ul", { class: "sd-s-rules", id: fid + "-rules" }, s.rules.map(function (r) { return h("li", { text: r }); })),
        h("h3", { class: "sd-o-strong", text: "Brief" }),
        h("ul", { class: "sd-s-rules" }, [["Search titles", s.brief.titles.join(", ")], ["Keywords", s.brief.keywords.join(", ")], ["Nice-to-haves", s.brief.niceToHaves.join(", ")],
          ["Languages", s.brief.languages.join(", ")], ["Seniority", s.brief.seniority], ["Office", (s.office || s.brief.officeCity || "unknown") + " · within " + s.distanceKm + " km"], ["Clients (hold back)", s.clients.join(", ")]]
          .filter(function (r) { return r[1]; }).map(function (r) { return h("li", { text: r[0] + ": " + r[1] }); })));
      // 1) verify
      card.appendChild(h("h3", { class: "sd-o-strong", id: fid + "-verify-h", text: "1. Verify on LinkedIn (" + s.verify.length + " to check, highest score first)" }));
      if (!s.verify.length) card.appendChild(h("p", { class: "sd-o-small sd-muted", text: "Everyone on the shortlist is verified." }));
      if (s.verify.length) card.appendChild(bulkBox(s, "verify", budget));
      s.verify.forEach(function (c) { card.appendChild(verifyForm(s, c, result, budget)); });
      // 2) discover
      card.appendChild(h("h3", { class: "sd-o-strong", text: "2. Find new people on LinkedIn" }));
      if (s.targetReached) card.appendChild(h("p", { class: "sd-o-text", id: fid + "-target", text: "Target reached (" + s.needed + " needed): no new people for this search. Finish the verification above." }));
      else { card.appendChild(bulkBox(s, "add", budget)); card.appendChild(addForm(s, result, budget)); }
      var known = h("ul", { class: "sd-s-known", id: fid + "-known" }, s.known.map(function (k) { return h("li", { text: k.name + " · " + (k.linkedin || "no LinkedIn") + " · " + k.reason }); }));
      card.appendChild(h("details", null, h("summary", { class: "sd-o-strong", text: "Already known (" + s.known.length + "): skip these people" }), known));
      return card;
    }
    // One pasted brief for the Claude chat "Candidates filtering and scoring": the full brief, target, Atlas job, who to skip,
    // and the Bulk add box for its results (ids are stable: claude-<search id>-…).
    function chatCard(s) {
      var fid = "claude-" + s.id;
      var result = h("div", { id: fid + "-result", role: "status", "aria-live": "polite" });
      function fail(btn) { return function (err) { clear(result); result.appendChild(sBanner("error", err.message)); if (btn) btn.disabled = false; }; }
      var startBtn = h("button", { type: "button", class: "sd-btn", id: fid + "-start", text: "Start research", disabled: s.state.state === "running",
        "aria-label": "Start research – " + s.title + " (search " + s.id + ")", onclick: function () {
          startBtn.disabled = true;
          api("/api/sourcing/research/start", { method: "POST", body: { id: s.id } }).then(render, fail(startBtn));
        } });
      var done = h("button", { type: "button", class: "sd-btn", id: fid + "-done", text: "Research done", "aria-label": "Research done – " + s.title + " (search " + s.id + ")", onclick: function () {
        done.disabled = true;
        api("/api/sourcing/research/done", { method: "POST", body: { id: s.id } }).then(function () { flash = "Research done: " + s.title + " (search " + s.id + ")."; load(); }, fail(done));
      } });
      var known = h("ul", { class: "sd-s-known", id: fid + "-known" }, s.known.map(function (k) { return h("li", { text: k.name + " · " + (k.linkedin || "no LinkedIn") + " · " + k.reason }); }));
      return h("section", { class: "sd-card sd-o-pad sd-o-stack-s", id: fid, "aria-labelledby": fid + "-h", "data-search": s.id },
        h("div", { class: "sd-o-between" }, h("h3", { class: "sd-o-h2", id: fid + "-h", text: (s.title || "(no title)") + (s.company ? " · " + s.company : "") }), h("div", { class: "sd-o-wrap" }, startBtn, done)),
        h("ul", { class: "sd-s-rules", id: fid + "-facts" }, [["Search id", s.id], ["Target", s.needed + " candidates"], ["Atlas job", s.project ? s.project.name + " · " + s.project.company : "not linked"],
          ["Engagement", s.contract === "freelance" ? "Freelance" : "Permanent"], ["Location", (s.office || "unknown") + " · within " + s.distanceKm + " km"], ["Status", s.label],
          ["Created", sDate(s.createdAt) + " by " + s.createdBy]].map(function (r) { return h("li", { text: r[0] + ": " + r[1] }); })),
        result,
        h("h4", { class: "sd-o-strong", text: "Brief (full text)" }), h("pre", { class: "sd-s-format sd-s-brieftext", id: fid + "-brief", text: s.briefText }),
        h("details", { open: true }, h("summary", { class: "sd-o-strong", text: "Already known (" + s.known.length + "): skip these people" + (s.knownBuilt ? "" : (s.project ? "" : " – link the Atlas job to include the people in it")) }), known),
        bulkBox(s, "chat", { used: false }));
    }
    // Bulk verify / Bulk add: one JSON array per save; the format and a filled example are shown above the box (the task reads them there)
    function bulkFormat(s, kind) {
      if (kind === "chat") {
        return ["Paste a JSON array, one object per person (at most 50 per save). Fields:",
          "  first_name, last_name     (or name) required",
          "  linkedin_url              https://www.linkedin.com/in/…",
          "  current_title, current_company, location (\"Gent, Belgium\")",
          "  employment_type           \"Permanent\" | \"Freelance\" | \"Unclear\";  freelance_evidence  (why)",
          "  phone, phone_verified     \"Verified\" | \"Unverified\" | \"None\";  email",
          "  years_experience          total years of professional experience (whole number);  relevant_years  years relevant to this role",
          "  french, english           e.g. \"Native\", \"Fluent\", \"Basic\", \"Unconfirmed\"",
          "  score                     0-100 (required unless excluded);  score_breakdown  object or text",
          "  skills                    object {\"Python\": \"Yes\"} or \"Python=Yes;Airflow=No\"",
          "  in_atlas, cv_on_file      true | false",
          "  gaps, notes",
          "  excluded, reason          \"excluded\": true + \"reason\" for people you rejected (they go to the Excluded tab)",
          "Your score is kept: ranked by score, the top " + s.needed + " are the shortlist, the rest Reserve. People already known (list above) are excluded",
          "with the reason; people already in this search are refused per row.",
          "Example:",
          JSON.stringify([{ first_name: "Example", last_name: "Person", linkedin_url: "https://www.linkedin.com/in/example-person", current_title: s.title || "Security Engineer",
            current_company: "Example NV", location: "Gent, Belgium", employment_type: s.contract === "freelance" ? "Freelance" : "Permanent", freelance_evidence: "",
            phone: "+32 470 00 00 00", phone_verified: "Verified", email: "example.person@example.com", years_experience: 12, relevant_years: 7, french: "Fluent", english: "Fluent", score: 86,
            score_breakdown: { "Must-haves": 40, Experience: 25, Languages: 15, Location: 6 }, skills: { Python: "Yes", Kubernetes: "No" }, in_atlas: false, cv_on_file: false,
            gaps: "No cloud certification", notes: "Security Engineer at Example NV since 2021" },
            { first_name: "Other", last_name: "Person", linkedin_url: "https://www.linkedin.com/in/other-person", current_company: "Other NV", excluded: true, reason: "Lives in Lille (France)" }], null, 2)].join("\n");
      }
      var musts = (s.brief.mustHaves || []).map(function (m) { return m.text; });
      var mh = {};
      musts.forEach(function (m, i) { mh[m] = i === musts.length - 1 && musts.length > 1 ? "not_on_profile" : "confirmed"; });
      if (kind === "verify") {
        var first = s.verify[0] || { id: "c1", linkedin: "" };
        var second = s.verify[1] || { id: "c2" };
        return ["Paste a JSON array, one object per person (at most 50 per save). Fields:",
          "  personId         the person's id on this page (e.g. " + first.id + "), or the Atlas person id; or leave it out and give linkedinUrl",
          "  linkedinUrl      https://www.linkedin.com/in/…",
          "  currentTitle, currentCompany, startDate (YYYY-MM at the current company), city (\"Gent, Belgium\")",
          "  employmentType   \"permanent\" | \"freelance\" | \"unclear\"",
          "  relevantYears    whole number, from the job dates",
          "  years_experience total years of professional experience (whole number, from the first job start date)",
          "  dutchEvidence, frenchEvidence, skills (text or a list), notes",
          "  mustHaves        {\"<must-have>\": \"confirmed\" | \"not_on_profile\"}; this search's must-haves: " + (musts.length ? musts.join(" · ") : "none"),
          "  profileNotFound  true when the profile cannot be found (the other fields are then ignored)",
          "Example:",
          JSON.stringify([{ personId: first.id, linkedinUrl: first.linkedin || "https://www.linkedin.com/in/example-person", currentTitle: s.title || "Data Engineer",
            currentCompany: "Example NV", startDate: "2022-03", city: "Gent, Belgium", employmentType: "permanent", relevantYears: 6, years_experience: 11,
            dutchEvidence: "Dutch – native (Languages section)", frenchEvidence: "French – professional working proficiency", skills: "Python, Airflow, SQL",
            mustHaves: mh, profileNotFound: false, notes: "Data Engineer at Example NV since 2022-03; before: BI developer 2018-2022" },
            { personId: second.id, profileNotFound: true }], null, 2)].join("\n");
      }
      return ["Paste a JSON array, one object per NEW person found on LinkedIn (at most 50 per save). Fields:",
        "  name (required), linkedinUrl (required, https://www.linkedin.com/in/…)",
        "  currentTitle, currentCompany, city (\"Gent, Belgium\")",
        "  employmentType   \"permanent\" | \"freelance\" | \"unclear\" (or own company, interim…)",
        "  relevantYears    whole number, from the job dates",
        "  years_experience total years of professional experience (whole number, from the first job start date)",
        "  dutchEvidence, frenchEvidence, skills (text or a list), notes",
        "People already known (list below) or already in this search are refused per row with the reason.",
        "Example:",
        JSON.stringify([{ name: "Example Person", linkedinUrl: "https://www.linkedin.com/in/example-person", currentTitle: s.title || "Data Engineer", currentCompany: "Example NV",
          city: "Antwerpen, Belgium", employmentType: "permanent", relevantYears: 7, years_experience: 9, dutchEvidence: "Dutch – native (Languages section)", frenchEvidence: "",
          skills: ["Python", "Airflow"], notes: "Data Engineer at Example NV since 2021-01; before: Developer at Other NV 2017-2020" }], null, 2)].join("\n");
    }
    function bulkBox(s, kind, budget) {
      var fid = "research-" + s.id + "-bulk-" + kind;
      var title = kind === "verify" ? "Bulk verify (several shortlisted people in one go)" : kind === "chat" ? "Bulk add – the chat's results (up to 50 per save)" : "Bulk add (several new LinkedIn people in one go)";
      var area = h("textarea", { class: "sd-k-textarea sd-s-bulk", name: "json", rows: "10", spellcheck: "false", "aria-describedby": fid + "-format" });
      var btn = h("button", { type: "button", class: "sd-btn sd-btn-on", id: fid + "-save", text: "Save all", disabled: !!budget.used,
        "aria-label": "Save all – " + (kind === "verify" ? "Bulk verify" : "Bulk add") + " – " + s.title + " (search " + s.id + ")" });
      var out = h("div", { id: fid + "-results", role: "status", "aria-live": "polite" });
      var last = bulkLast && bulkLast.search === s.id && bulkLast.kind === kind ? bulkLast : null;
      if (last) {
        out.appendChild(sBanner(last.results.every(function (r) { return r.ok; }) ? "ok" : "warn", last.message));
        out.appendChild(h("ol", { class: "sd-s-bulk-results", id: fid + "-list" }, last.results.map(function (r) {
          return h("li", { class: r.ok ? "sd-s-ok" : "sd-s-err", "data-row": String(r.row), "data-ok": r.ok ? "1" : "0",
            text: "Row " + r.row + (r.who ? " (" + r.who + ")" : "") + ": " + r.message });
        })));
      }
      btn.addEventListener("click", function () {
        var txt = area.value.trim();
        clear(out);
        if (!txt) { out.appendChild(sBanner("error", "Paste the JSON array first.")); return; }
        btn.disabled = true;
        btn.textContent = "Saving…";
        api("/api/sourcing/research/" + (kind === "verify" ? "verify-bulk" : "add-bulk"), { method: "POST", body: { id: s.id, json: txt } }).then(function (d) {
          bulkLast = { search: s.id, kind: kind, message: d.message, results: d.results || [] };
          render(d);
        }, function (err) { out.appendChild(sBanner("error", err.message)); btn.disabled = false; btn.textContent = "Save all"; });
      });
      return h("section", { class: "sd-card sd-o-pad sd-o-stack-s sd-s-verify", id: fid, "aria-labelledby": fid + "-h" },
        h("h4", { class: "sd-o-strong", id: fid + "-h", text: title }),
        h("pre", { class: "sd-s-format", id: fid + "-format", text: bulkFormat(s, kind) }),
        h("div", { class: "sd-s-field" }, h("label", { for: fid + "-json", class: "sd-o-label", text: (kind === "verify" ? "Bulk verify" : "Bulk add") + " – JSON array" }), (area.id = fid + "-json", area)),
        h("div", { class: "sd-o-wrap" }, btn), out);
    }
    function verifyForm(s, c, result, budget) {
      var fid = "research-" + s.id + "-" + c.id;
      var fields = [["linkedin", "LinkedIn URL (found / confirmed)", "url", c.linkedin], ["title", "Current title", "text", c.title], ["company", "Current company", "text", c.company],
        ["start", "Start date at current company (YYYY-MM)", "text", ""], ["location", "Location (city, country)", "text", c.location], ["years", "Relevant years (from the job dates)", "number", ""],
        ["dutch", "Dutch evidence", "text", ""], ["skills", "Skills for this job", "text", ""], ["notes", "Notes", "text", ""]];
      var inputs = {};
      var grid = h("div", { class: "sd-s-grid" });
      fields.forEach(function (fd) {
        var inp = textInput(fd[0], fd[2]);
        inp.value = fd[3] || "";
        inputs[fd[0]] = inp;
        grid.appendChild(labelled(fid + "-" + fd[0], fd[1], inp));
      });
      var emp = h("select", { class: "sd-k-select", name: "employment" }, [["", "— employment type —"], ["permanent", "permanent (employee)"], ["freelance", "freelance / self-employed"], ["unclear", "unclear"]].map(function (o) { return h("option", { value: o[0], text: o[1] }); }));
      grid.appendChild(labelled(fid + "-employment", "Employment type", emp));
      var nf = h("input", { type: "checkbox", name: "notFound", id: fid + "-notfound" });
      var save = h("button", { type: "submit", class: "sd-btn sd-btn-on", id: fid + "-save", text: "Save check", disabled: !!budget.used });
      var form = h("form", { class: "sd-o-stack-s sd-s-verify", id: fid + "-verify", "data-candidate": c.id, "aria-label": "Verify " + c.name },
        h("p", { class: "sd-o-strong", text: c.name + " · " + (c.score === null ? "not scored" : c.score + "/100") + " · from " + (c.source === "atlas" ? "Atlas" : "Prospeo") + (c.linkedin ? "" : " · no LinkedIn URL yet") }),
        (c.unverified && c.unverified.length ? h("p", { class: "sd-o-small", id: fid + "-unverified", text: "Unverified – check on LinkedIn: " + c.unverified.join(", ") + " (put the evidence in Skills / Notes / years; clearly absent = excluded)" }) : null),
        grid, h("label", { class: "sd-o-wrap-xs sd-o-small", for: nf.id }, nf, "Profile not found"), h("div", { class: "sd-o-wrap" }, save));
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        save.disabled = true;
        var body = { id: s.id, candidate: c.id, employment: emp.value, notFound: nf.checked };
        Object.keys(inputs).forEach(function (k) { body[k] = inputs[k].value; });
        api("/api/sourcing/research/verify", { method: "POST", body: body }).then(function (v) {
          flash = v.message || "Saved."; load();
        }, function (err) { clear(result); result.appendChild(sBanner("error", err.message)); save.disabled = false; });
      });
      return form;
    }
    function addForm(s, result, budget) {
      var fid = "research-" + s.id;
      var fields = [["name", "Name", "text", true], ["linkedin", "LinkedIn URL", "url", true], ["company", "Current company"], ["title", "Current title"], ["location", "Location (city, country)"],
        ["years", "Years of experience"], ["dutch", "Dutch evidence"], ["employment", "Employment type (employee, freelance, own company…)"], ["skills", "Skills"], ["notes", "Notes (experience, dates)"]];
      var inputs = {};
      var form = h("form", { class: "sd-o-stack-s", id: fid + "-form", "data-search": s.id, "aria-label": "Add candidate to " + s.title });
      var grid = h("div", { class: "sd-s-grid" });
      fields.forEach(function (fd) {
        var inp = fd[0] === "notes" || fd[0] === "skills"
          ? h("textarea", { class: "sd-k-textarea", name: fd[0], rows: "3" })
          : textInput(fd[0], fd[2], fd[3]);
        inputs[fd[0]] = inp;
        grid.appendChild(labelled(fid + "-" + fd[0], fd[1] + (fd[3] ? " (required)" : ""), inp));
      });
      var add = h("button", { type: "submit", class: "sd-btn sd-btn-on", id: fid + "-add", text: "Add candidate", disabled: !!budget.used });
      form.appendChild(grid); form.appendChild(h("input", { type: "hidden", name: "source", value: "LinkedIn" })); form.appendChild(h("div", { class: "sd-o-wrap" }, add));
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        add.disabled = true;
        var body = { id: s.id, source: "linkedin" };
        Object.keys(inputs).forEach(function (k) { body[k] = inputs[k].value; });
        api("/api/sourcing/research/add", { method: "POST", body: body }).then(function (v) {
          flash = v.message || "Added."; load();
        }, function (err) { clear(result); result.appendChild(sBanner("error", err.message)); add.disabled = false; });
      });
      return form;
    }
    load();
  }

  // ---- Settings: client list, default distance, limits, the Atlas title index
  function sourcingSettingsPage() {
    clear(app);
    var root = h("div", { class: "sd-o sd-o-stack" });
    app.appendChild(root);
    api("/api/sourcing").then(function (d) {
      var s = d.settings;
      var clients = sArea("clients", s.clients.join("\n"), 6);
      var dist = sInput("distanceKm", s.distanceKm, { type: "number", min: "5", max: "300" });
      var eur = sInput("maxClaudeEur", s.maxClaudeEur, { type: "number", min: "0.1", max: "20", step: "0.1" });
      var cred = sInput("maxProspeoCredits", s.maxProspeoCredits, { type: "number", min: "1", max: "40" });
      var minScore = sInput("minScore", s.minScore, { type: "number", min: "0", max: "100" });
      var liLimit = sInput("linkedinDailyLimit", s.linkedinDailyLimit, { type: "number", min: "1", max: "1000" });
      var msg = h("div");
      var save = h("button", { type: "button", class: "sd-btn sd-btn-on", text: "Save settings" });
      save.addEventListener("click", function () {
        save.disabled = true; clear(msg);
        api("/api/sourcing/settings", { method: "POST", body: { clients: sLines(clients.value), distanceKm: Number(dist.value), maxClaudeEur: Number(eur.value), maxProspeoCredits: Number(cred.value),
          minScore: Number(minScore.value), linkedinDailyLimit: Number(liLimit.value) } })
          .then(function () { msg.appendChild(sBanner("ok", "Saved.")); }, function (e) { msg.appendChild(sBanner("error", e.message)); }).then(function () { save.disabled = false; });
      });
      root.appendChild(sHead("Sourcing settings", "Applies to new searches."));
      var sw = sSwitches(d);
      if (sw) root.appendChild(sw);
      root.appendChild(h("div", { class: "sd-card sd-o-pad sd-o-stack-s" },
        sField("SwooScale clients (one per line): their employees are held back", clients),
        h("div", { class: "sd-s-grid" }, sField("Default distance limit (km)", dist), sField("Max Claude spend per search (€)", eur), sField("Max Prospeo search credits per search", cred, "1 credit = one page of 25 people. Phone reveals (≈10 credits) only happen on Approve."),
          sField("Minimum score to qualify (0-100)", minScore, "Below it a person is excluded and does not count towards Candidates needed."),
          sField("LinkedIn profiles per day (research task)", liLimit, "When reached, the LinkedIn run stops; the next run continues.")),
        h("div", { class: "sd-o-wrap" }, save), msg));
      if (atlasOn) root.appendChild(indexCard());
    }, function (e) { root.appendChild(sBanner("error", e.message)); });

    // The Atlas title index (used to find matching people in the Atlas pool): build it here.
    function indexCard() {
      var box = h("div", { class: "sd-card sd-o-pad sd-o-stack-s" });
      var busy = false;
      function show(ix, note) {
        clear(box);
        box.appendChild(h("h2", { class: "sd-o-h2", text: "Atlas title index" }));
        var t = !ix ? "Unknown" : ix.state === "running" ? "Building… " + (ix.phase === "members" ? "reading pool members (" + ix.poolsScanned + " of " + ix.pools + " pools)" : fmt(ix.done) + " of " + fmt(ix.total) + " people")
          : ix.builtAt ? fmt(ix.entries) + " people · built " + sDate(ix.builtAt) + " UTC" : "Not built yet";
        box.appendChild(h("p", { class: "sd-o-text", text: t }));
        if (note) box.appendChild(sBanner(note[0], note[1]));
        box.appendChild(h("div", { class: "sd-o-wrap" }, h("button", { type: "button", class: "sd-btn", disabled: busy, text: ix && ix.state === "running" ? "Continue building" : "Rebuild index",
          onclick: function () { run(ix && ix.state === "running" ? "continue" : "start"); } })));
      }
      function run(action) {
        busy = true;
        api("/api/atlas/index", { method: "POST", body: { action: action } }).then(function (r) {
          if (r.state === "running") { show(r); setTimeout(function () { run("continue"); }, r.result === "paused" ? 20000 : 300); return; }
          busy = false; show(r, r.result === "done" ? ["ok", "Title index built."] : null);
        }, function (e) { busy = false; show(null, [e.code === "REBUILD_TOO_SOON" ? "warn" : "error", e.message]); });
      }
      api("/api/atlas/index").then(function (ix) { show(ix); if (ix.state === "running") run("continue"); }, function () { show(null); });
      return box;
    }
  }

  // ================================================================ Dashboard page (was "Outreach"; lemlist, read-only)
  // Layout and look follow the approved mockup (signal-desk-design/outreach-mockup.dc.html). No inline styles (CSP):
  // colours come from classes that set --c (sd-c-*, sd-st-*, sd-f-*), widths through el.style.width (the "width" key of h()).
  // The selection lives in the URL (?c=ids&p=7) and is remembered per user.
  // "Live · last lemlist event 14 s ago" in the top bar (#sd-live). The server fills data-at; the Outreach page updates it.
  function liveStatus(eventAt, syncedAt) {
    var el = document.getElementById("sd-live");
    if (!el) return;
    if (eventAt !== undefined) el.setAttribute("data-at", eventAt || "");
    if (syncedAt !== undefined) el.setAttribute("data-synced", syncedAt || "");
    var at = el.getAttribute("data-at");
    var t = !at ? 0 : /^\d+$/.test(at) ? Number(at) * 1000 : Date.parse(at);
    var s = Math.max(0, Math.round((Date.now() - t) / 1000));
    var live = t && s < 86400;
    var txt = !live ? "No lemlist event in 24 h" : "Live · last lemlist event " + (s < 60 ? s + " s" : s < 3600 ? Math.round(s / 60) + " min" : Math.round(s / 3600) + " h") + " ago";
    el.classList.toggle("sd-live-off", !live);
    el.firstChild.className = "sd-dot " + (live ? "sd-c-live" : "sd-c-muted");
    el.lastChild.textContent = txt;
    var sy = el.getAttribute("data-synced");
    el.title = "lemlist webhook events arrive live; the full sync runs every 15 minutes" + (sy ? " (last sync " + new Date(/^\d+$/.test(sy) ? Number(sy) * 1000 : Date.parse(sy)).toLocaleString("en-GB") + ")" : "");
  }
  // ================================================================ Calls tab (SDR desk): call tasks, manual tasks, inbox
  // Layout and look follow the approved mockup (signal-desk-design/outreach-mockup.dc.html, Calls tab). Everything acts as the
  // shared lemlist sender; LEMLIST_WRITES=off = preview mode (the server answers what it WOULD send). No inline styles (CSP).
  function confirmDialog(title, text, okLabel) {
    return new Promise(function (resolve) {
      var dlg = h("dialog", { class: "sd-k-dialog", "aria-labelledby": "sd-k-dialog-title" });
      var done = function (v) { try { dlg.close(); } catch (e) { /* ignore */ } dlg.remove(); resolve(v); };
      dlg.appendChild(h("div", { class: "sd-o-stack-s" },
        h("h2", { id: "sd-k-dialog-title", class: "sd-o-h2", text: title }),
        h("p", { class: "sd-k-dialog-text", text: text }),
        h("div", { class: "sd-k-dialog-actions" },
          h("button", { type: "button", class: "sd-btn", onclick: function () { done(false); }, text: "Cancel" }),
          h("button", { type: "button", class: "sd-btn sd-btn-on", onclick: function () { done(true); }, text: okLabel }))));
      dlg.addEventListener("cancel", function (e) { e.preventDefault(); done(false); });
      document.body.appendChild(dlg);
      if (dlg.showModal) dlg.showModal(); else dlg.setAttribute("open", "");
      dlg.querySelector(".sd-btn").focus();
    });
  }
  // Top-bar badges: Calls = open call + manual tasks, Inbox = unread conversations
  function setBadge(id, n) {
    var b = document.getElementById(id);
    if (!b) return;
    b.textContent = String(n || 0);
    if (n > 0) b.removeAttribute("hidden"); else b.setAttribute("hidden", "");
  }
  function refreshInboxBadge() {
    if (!document.getElementById("sd-badge-inbox")) return;
    api("/api/inbox/unread").then(function (d) { setBadge("sd-badge-inbox", d.badge); }, function () { /* keep the cached number */ });
  }
  function callsPage(sub) {
    var wantTask = new URLSearchParams(window.location.search).get("task"); // "Log call" on a manual call task
    var st = { sub: sub === "manual" || sub === "inbox" ? sub : "calls", data: null, error: null, msg: null, sel: null, ans: null, res: null, note: "", cb: "",
      attempt: newAttempt(), caller: "", logged: {}, mFilter: "all", mDone: {}, busy: false,
      inbox: { view: "all", filter: "all", yourTurn: 0, q: "", page: 1, total: 0, hasMore: false, more: false, older: false, full: {}, list: null, unread: 0, sel: null, thread: null, ch: "email", draft: "", loading: false, sent: [] }, seen: {} };
    var MT = { call: ["Call again", "sd-c-call"], li: ["LinkedIn message", "sd-c-message"], email: ["Email to review", "sd-c-email"], ooo: ["Out of office", "sd-c-fin"],
      visit: ["LinkedIn visit", "sd-c-invite"], task: ["Task", "sd-c-muted"] };
    var MF = [["all", "All"], ["call", "Calls"], ["li", "LinkedIn"], ["email", "Email"], ["ooo", "Out of office"], ["visit", "LinkedIn visit"], ["task", "Other"]];
    var CH = { email: ["Email", "sd-c-email"], linkedin: ["LinkedIn", "sd-c-message"], whatsapp: ["WhatsApp", "sd-c-invite"], sms: ["SMS", "sd-c-call"] };
    var LBL = { Interested: "sd-c-int", Meeting: "sd-c-meet", "Not interested": "sd-c-bnc", "Out of office": "sd-c-fin" };
    var root = h("div", { class: "sd-o sd-o-stack" });
    clear(app);
    app.appendChild(root);

    function newAttempt() {
      var a = new Uint8Array(8);
      (window.crypto || window.msCrypto).getRandomValues(a);
      return Array.prototype.map.call(a, function (b) { return ("0" + b.toString(16)).slice(-2); }).join("");
    }
    function tz(d, o) { return d.toLocaleString("en-GB", Object.assign({ timeZone: "Europe/Brussels" }, o)); }
    function dayKey(d) { return tz(d, { year: "numeric", month: "2-digit", day: "2-digit" }); }
    function when(iso) {
      if (!iso) return "";
      var d = new Date(iso), now = new Date();
      if (dayKey(d) === dayKey(now)) return tz(d, { hour: "2-digit", minute: "2-digit" });
      if (dayKey(d) === dayKey(new Date(now.getTime() - 86400000))) return "Yesterday";
      return tz(d, { day: "numeric", month: "short" });
    }
    function shortDay(iso) { // "6 Nov" (with the year when not this year)
      if (!iso) return "";
      var d = new Date(iso);
      return tz(d, { day: "numeric", month: "short" }) + (tz(d, { year: "numeric" }) === tz(new Date(), { year: "numeric" }) ? "" : " " + tz(d, { year: "numeric" }));
    }
    function whenLong(iso) { return iso ? (dayKey(new Date(iso)) === dayKey(new Date()) ? "Today " + tz(new Date(iso), { hour: "2-digit", minute: "2-digit" }) : tz(new Date(iso), { day: "numeric", month: "short" }) + " " + tz(new Date(iso), { hour: "2-digit", minute: "2-digit" })) : ""; }
    function due(t) {
      if (!t.dueDate) return { text: "No due date", late: false };
      var d = new Date(t.dueDate), now = new Date();
      var days = Math.round((new Date(dayKey(now)) - new Date(dayKey(d))) / 86400000);
      if (d <= now) return days >= 1 ? { text: "Overdue " + days + (days === 1 ? " day" : " days"), late: true } : { text: "Due now", late: false };
      if (days === 0) return { text: "Due " + tz(d, { hour: "2-digit", minute: "2-digit" }), late: false };
      if (days === -1) return { text: "Tomorrow", late: false };
      return { text: tz(d, { weekday: "short", day: "numeric", month: "short" }), late: false };
    }
    function pill(text, cls) { return h("span", { class: "sd-pill sd-pill-fill " + cls, text: text }); }
    function btn(label, on, onclick, extra) {
      var b = h("button", { type: "button", class: "sd-btn" + (on ? " sd-btn-on" : "") + (extra ? " " + extra : ""), onclick: onclick, text: label });
      if (on !== null) b.setAttribute("aria-pressed", on ? "true" : "false");
      return b;
    }
    function say(kind, text) { st.msg = { kind: kind, text: text }; render(); }
    function previewText(r) {
      return r.message + (r.wouldSend ? " It would send: " + r.wouldSend.map(function (w) { return w.request + " (" + w.fields.join(", ") + ")"; }).join(" + ") + "." : "");
    }

    function load() {
      return api("/api/calls").then(function (d) {
        st.data = d; st.error = null;
        var open = d.queue.filter(function (q) { return !st.logged[q.id]; });
        if (wantTask && d.queue.some(function (q) { return q.id === wantTask; })) { st.sel = wantTask; resetCall(); }
        wantTask = null;
        if (!st.sel || !d.queue.some(function (q) { return q.id === st.sel; })) { st.sel = open.length ? open[0].id : null; resetCall(); }
        setBadge("sd-badge-calls", d.counts.badge);
        [["calls", d.counts.calls], ["manual", d.counts.manual]].forEach(function (c) {
          var el = document.querySelector('.sd-sub-count[data-count="' + c[0] + '"]');
          if (el) el.textContent = String(c[1]);
        });
      }, function (e) { st.error = e.message; }).then(render);
    }
    // the lemlist inbox, contacts who replied only, newest REPLY first (never lemlist's lastActivityAt), 25 at a time ("Load more"); a refresh keeps what is loaded
    function inboxQuery(page, per) {
      return "/api/calls/inbox?view=" + encodeURIComponent(st.inbox.view) + "&filter=" + encodeURIComponent(st.inbox.filter) + "&q=" + encodeURIComponent(st.inbox.q) + "&page=" + page + (per ? "&per=" + per : "");
    }
    function loadInbox(keepThread) {
      var ib = st.inbox;
      ib.loading = !ib.list;
      var url = keepThread && ib.page > 1 ? inboxQuery(1, ib.page * 25) : inboxQuery(1);
      if (!keepThread) ib.page = 1;
      return api(url).then(function (d) {
        ib.list = d.conversations; ib.total = d.total; ib.hasMore = keepThread && ib.page > 1 ? ib.list.length < d.total : d.hasMore; ib.unread = d.unread; ib.yourTurn = d.yourTurn || 0; ib.loading = false;
        setBadge("sd-badge-inbox", d.unread);
        if (!ib.sel && d.conversations.length) openThread(d.conversations[0].contactId);
        else if (keepThread && ib.sel) openThread(ib.sel, true);
      }, function (e) { ib.loading = false; ib.error = e.message; }).then(render);
    }
    function loadMore() {
      var ib = st.inbox;
      ib.more = true; render();
      api(inboxQuery(ib.page + 1)).then(function (d) {
        var seen = {};
        (ib.list || []).forEach(function (x) { seen[x.contactId] = 1; });
        ib.list = (ib.list || []).concat(d.conversations.filter(function (x) { return !seen[x.contactId]; }));
        ib.page = d.page; ib.hasMore = d.hasMore; ib.total = d.total; ib.more = false;
      }, function (e) { ib.more = false; say("error", e.message); }).then(render);
    }
    function openThread(contactId, quiet) {
      if (!quiet) { st.inbox.sel = contactId; st.inbox.thread = null; st.inbox.draft = ""; st.inbox.full = {}; render(); }
      return api("/api/calls/thread?contactId=" + encodeURIComponent(contactId)).then(function (t) {
        if (st.inbox.sel !== contactId) return;
        if (quiet && st.inbox.thread && st.inbox.thread.contactId === contactId && st.inbox.thread.skip + st.inbox.thread.messages.length > t.messages.length) {
          t.messages = mergeMsgs(st.inbox.thread.messages, t.messages); t.hasOlder = st.inbox.thread.hasOlder; // keep "Load older" pages on a refresh
        }
        st.inbox.thread = t;
        if (!t.canLinkedin) st.inbox.ch = "email";
        else if (!quiet) { var c = (st.inbox.list || []).filter(function (x) { return x.contactId === contactId; })[0]; st.inbox.ch = c && c.channel === "linkedin" ? "linkedin" : "email"; }
        if (t.markedRead || !quiet) (st.inbox.list || []).forEach(function (x) {
          if (x.contactId !== contactId || !x.unread) return;
          x.unread = false; st.inbox.unread = Math.max(0, st.inbox.unread - 1); // opening it marks it read, as in lemlist
          setBadge("sd-badge-inbox", st.inbox.unread);
        });
      }, function (e) { st.inbox.error = e.message; }).then(render);
    }
    function mergeMsgs(a, b) {
      var byId = {}, out = [];
      a.concat(b).forEach(function (m) { var k = m.id || (m.at + m.type); if (!byId[k]) { byId[k] = 1; out.push(m); } });
      return out.sort(function (x, y) { return x.at < y.at ? -1 : x.at > y.at ? 1 : 0; });
    }
    function loadOlder() {
      var t = st.inbox.thread;
      if (!t) return;
      st.inbox.older = true; render();
      api("/api/calls/thread?contactId=" + encodeURIComponent(t.contactId) + "&skip=" + t.messages.length).then(function (o) {
        if (!st.inbox.thread || st.inbox.thread.contactId !== t.contactId) return;
        st.inbox.thread.messages = mergeMsgs(o.messages, st.inbox.thread.messages);
        st.inbox.thread.hasOlder = o.hasOlder;
      }, function (e) { say("error", e.message); }).then(function () { st.inbox.older = false; render(); });
    }
    // the call script (the step's lead variable, filled in) with a Copy button; the raw step text when the lead has none
    function copyBtn(text) {
      var b = h("button", { type: "button", class: "sd-btn sd-btn-sm", text: "Copy" });
      b.addEventListener("click", function () {
        var ok = function () { b.textContent = "Copied"; setTimeout(function () { b.textContent = "Copy"; }, 1500); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(ok, function () { b.textContent = "Copy failed"; });
        else {
          var ta = h("textarea", { class: "sr-only", "aria-hidden": "true" });
          ta.value = text; document.body.appendChild(ta); ta.select();
          try { document.execCommand("copy"); ok(); } catch (e) { b.textContent = "Copy failed"; }
          ta.remove();
        }
      });
      return b;
    }
    function scriptBox(sc) {
      if (!sc) return null;
      var box = h("div", { class: "sd-k-script", role: "region", "aria-label": "Call script" });
      box.appendChild(h("div", { class: "sd-o-between" }, h("span", { class: "sd-k-script-label" }, "Call script",
        sc.fields && sc.fields.length ? h("span", { class: "sd-k-script-field", text: " · " + sc.fields.join(", ") }) : null), sc.empty ? null : copyBtn(sc.text)));
      if (sc.empty) {
        box.appendChild(h("p", { class: "sd-k-script-text sd-muted", text: "No script for this lead." }));
        box.appendChild(h("p", { class: "sd-k-script-raw" }, h("span", { class: "sd-k-approx", text: "Step text in lemlist" }), sc.raw));
      } else box.appendChild(h("p", { class: "sd-k-script-text", text: sc.text }));
      return box;
    }
    function voicemailBox(vm) {
      if (!vm) return null;
      return h("details", { class: "sd-k-vm" }, h("summary", { class: "sd-k-vm-sum", text: "If no answer: voicemail" }),
        h("div", { class: "sd-k-vm-body" }, h("p", { class: "sd-k-script-text", text: vm.text }), h("div", null, copyBtn(vm.text))));
    }
    function resetCall() { st.ans = null; st.res = null; st.note = ""; st.cb = ""; st.attempt = newAttempt(); }

    // ---------------------------------------------------------- lead search (every synced lead, every campaign) + lead card
    var srch = { q: "", results: null, total: 0, loading: false, seq: 0, timer: null, live: null, card: null, cardLoading: false, form: null };
    var searchInput = h("input", { id: "lead-search", type: "search", class: "sd-k-search", placeholder: "Search name, phone, company or email", autocomplete: "off", maxlength: "100", spellcheck: "false" });
    searchInput.addEventListener("input", function () {
      srch.q = searchInput.value; srch.live = null; srch.card = null;
      clearTimeout(srch.timer);
      if (srch.q.trim().length < 2) { srch.seq++; srch.results = null; srch.loading = false; render(); return; }
      srch.timer = setTimeout(runSearch, 300); // results while typing, after a short pause
    });
    searchInput.addEventListener("keydown", function (e) { if (e.key === "Escape") { e.preventDefault(); clearSearch(); } });
    function clearSearch() {
      clearTimeout(srch.timer); srch.seq++;
      searchInput.value = ""; srch.q = ""; srch.results = null; srch.loading = false; srch.live = null; srch.card = null; srch.cardLoading = false; srch.form = null;
      render();
    }
    function runSearch() {
      var my = ++srch.seq, q = srch.q.trim();
      srch.loading = true; render();
      api("/api/calls/search?q=" + encodeURIComponent(q)).then(function (r) {
        if (my !== srch.seq) return;
        srch.loading = false; srch.results = r.results; srch.total = r.total; render();
      }, function (e) { if (my !== srch.seq) return; srch.loading = false; say("error", e.message); });
    }
    function searchLemlist() {
      var q = srch.q.trim();
      srch.live = { loading: true, results: null, source: null, error: null }; render();
      api("/api/calls/searchLemlist?q=" + encodeURIComponent(q)).then(function (r) {
        srch.live = { loading: false, results: r.results, source: r.source, error: null }; render();
      }, function (e) { srch.live = { loading: false, results: null, source: null, error: e.message }; render(); });
    }
    function newForm() { return { open: false, ans: null, res: null, note: "", cb: "", attempt: newAttempt(), busy: false, last: null }; }
    function openCard(id) {
      srch.cardLoading = true; srch.card = null; srch.form = newForm(); render();
      api("/api/calls/lead?id=" + encodeURIComponent(id)).then(function (c) { srch.cardLoading = false; srch.card = c; render(); },
        function (e) { srch.cardLoading = false; say("error", e.message); });
    }
    // a live lemlist lead (not synced yet): read-only card from GET /leads; a synced one opens the full card
    function openLive(x) {
      if (x.inDb) { openCard(x.id); return; }
      if (x.fields) { srch.form = null; srch.card = Object.assign({ live: true, calls: [], signal: null, otherPhones: [] }, x); render(); return; }
      if (!x.email) { srch.form = null; srch.card = { live: true, contactOnly: true, name: x.name, title: x.title, company: x.company, phone: x.phone, linkedin: x.linkedin, fields: [], calls: [], otherPhones: [] }; render(); return; }
      srch.cardLoading = true; render();
      api("/api/calls/lemlistLeads?email=" + encodeURIComponent(x.email)).then(function (r) {
        srch.cardLoading = false;
        var local = r.results.filter(function (l) { return l.inDb; })[0];
        if (local) { openCard(local.id); return; }
        if (!r.results.length) { srch.card = { live: true, contactOnly: true, name: x.name, title: x.title, company: x.company, email: x.email, phone: x.phone, linkedin: x.linkedin, fields: [], calls: [], otherPhones: [] }; render(); return; }
        srch.card = Object.assign({ live: true, calls: [], signal: null, otherPhones: [], others: r.results.slice(1) }, r.results[0]); render();
      }, function (e) { srch.cardLoading = false; say("error", e.message); });
    }
    function jobBtn(job) {
      var u = job && safeHref(job.url);
      if (u) return h("a", { href: u, target: "_blank", rel: "noopener noreferrer", class: "sd-btn-link", title: "Job advert (" + job.from + ")", text: "Job advert" });
      return h("span", { class: "sd-btn-link sd-btn-off", role: "link", "aria-disabled": "true", tabindex: "0", title: "No job link for this lead", text: "Job advert" });
    }
    function telOf(c) { return c.tel && /^tel:\+?[0-9]{4,20}$/.test(c.tel) ? c.tel : null; }
    function searchBlock() {
      var wrap = h("div", { class: "sd-k-search-wrap", role: "search", "aria-label": "Lead search" });
      wrap.appendChild(h("label", { for: "lead-search", class: "sr-only", text: "Search name, phone, company or email" }));
      wrap.appendChild(h("div", { class: "sd-k-search-row" }, searchInput,
        srch.q ? h("button", { type: "button", class: "sd-btn sd-btn-sm", onclick: clearSearch, text: "Clear", title: "Esc clears" }) : null));
      if (srch.card || srch.cardLoading) { wrap.appendChild(leadCardView()); return wrap; }
      var q = srch.q.trim();
      if (q.length < 2) return wrap;
      if (!srch.results) { wrap.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Searching…")); return wrap; }
      var list = h("div", { class: "sd-k-slist", role: "list", "aria-label": "Matching leads" });
      srch.results.forEach(function (x) {
        list.appendChild(h("button", { type: "button", role: "listitem", class: "sd-k-srow", onclick: function () { openCard(x.id); } },
          h("span", { class: "sd-o-strong", text: x.name }),
          h("span", { class: "sd-muted sd-o-small13", text: [x.title, x.company].filter(Boolean).join(" · ") || "—" }),
          h("span", { class: "sd-o-small13", text: (x.campaign || "No campaign") + (x.campaignStatus && x.campaignStatus !== "running" ? " (" + x.campaignStatus + ")" : "") }),
          h("span", { class: "sd-o-small13 sd-k-snum", text: x.phone || "No phone" })));
      });
      if (srch.results.length) {
        wrap.appendChild(h("p", { class: "sd-muted sd-o-small", "aria-live": "polite", text: srch.total > srch.results.length ? "Showing " + srch.results.length + " of " + srch.total + " leads: type more to narrow it down." : srch.total + (srch.total === 1 ? " lead" : " leads") + " in the local database (all campaigns)." }));
        wrap.appendChild(list);
      } else {
        wrap.appendChild(h("p", { class: "sd-k-empty sd-muted", "aria-live": "polite", text: "No lead in the local database matches \"" + q + "\"." + (srch.loading ? " Searching…" : "") }));
        if (!srch.live) wrap.appendChild(h("button", { type: "button", class: "sd-k-linkbtn", onclick: searchLemlist, text: "Search lemlist", title: "Live, read-only lookup in lemlist by email or name" }));
      }
      if (srch.live) wrap.appendChild(liveBlock());
      return wrap;
    }
    function liveBlock() {
      var lv = srch.live, box = h("div", { class: "sd-k-live", "aria-live": "polite" }, h("span", { class: "sd-k-eyebrow", text: "lemlist (live, read-only)" }));
      if (lv.loading) { box.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Asking lemlist…")); return box; }
      if (lv.error) { box.appendChild(h("p", { class: "sd-k-empty sd-muted", text: lv.error })); return box; }
      if (!lv.results.length) { box.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "Not found in lemlist either." })); return box; }
      var list = h("div", { class: "sd-k-slist", role: "list" });
      lv.results.forEach(function (x) {
        var camp = x.campaign ? x.campaign.name + (x.campaign.status && x.campaign.status !== "running" ? " (" + x.campaign.status + ")" : "") : (x.campaigns ? x.campaigns + (x.campaigns === 1 ? " campaign" : " campaigns") : "");
        list.appendChild(h("button", { type: "button", role: "listitem", class: "sd-k-srow", onclick: function () { openLive(x); } },
          h("span", { class: "sd-o-strong", text: x.name }), h("span", { class: "sd-muted sd-o-small13", text: [x.title, x.company].filter(Boolean).join(" · ") || "—" }),
          h("span", { class: "sd-o-small13", text: camp || "—" }), h("span", { class: "sd-o-small13 sd-k-snum", text: x.phone || "No phone" })));
      });
      box.appendChild(list);
      return box;
    }
    function leadCardView() {
      var box = h("div", { class: "sd-k-card", role: "region", "aria-label": "Lead card" });
      if (srch.cardLoading) { box.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Opening the lead…")); return box; }
      var c = srch.card, tel = telOf(c), li = safeHref(c.linkedin);
      box.appendChild(h("div", { class: "sd-o-between" },
        h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("span", { class: "sd-k-eyebrow", text: c.live ? "Lead in lemlist (not synced here yet)" : "Lead" }), h("span", { class: "sd-k-name", text: c.name }),
          h("span", { class: "sd-muted sd-o-small13", text: [c.title, c.company].filter(Boolean).join(" · ") })),
        h("button", { type: "button", class: "sd-btn sd-btn-sm", onclick: function () { srch.card = null; srch.form = null; render(); searchInput.focus(); }, text: srch.results ? "Back to results" : "Close" })));
      var info = h("dl", { class: "sd-k-dl" });
      var row = function (k, v, copy) { if (!v) return; info.appendChild(h("dt", { text: k })); info.appendChild(h("dd", null, h("span", { text: v }), copy ? copyBtn(v) : null)); };
      row("Email", c.email, true);
      row("Phone", c.phone, true);
      (c.otherPhones || []).forEach(function (p, i) { row("Phone " + (i + 2), p, true); });
      if (c.campaign) row("Campaign", c.campaign.name + (c.campaign.status ? " · " + c.campaign.status : ""));
      if (!c.contactOnly) row("Lead status", [c.leadStatus, c.paused ? "paused" : "", c.lemlistState].filter(Boolean).join(" · "));
      if (c.step && c.step.total) row("Current step", c.step.label || (c.step.n + "/" + c.step.total));
      box.appendChild(info);
      var acts = h("div", { class: "sd-o-wrap" },
        tel ? h("a", { href: tel, class: "sd-k-callbtn", text: "Call " + c.phone }) : h("span", { class: "sd-k-nophone sd-muted", text: "No phone number in lemlist" }),
        li ? h("a", { href: li, target: "_blank", rel: "noopener noreferrer", class: "sd-btn-link", text: "LinkedIn" }) : null,
        jobBtn(c.jobUrl));
      var ro = c.live || st.data.viewOnly || !st.data.statuses.callsApi;
      if (!c.live) {
        var lb = btn(srch.form && srch.form.open ? "Hide the call form" : "Log a call", null, function () { if (!srch.form) srch.form = newForm(); srch.form.open = !srch.form.open; render(); });
        if (ro) { lb.disabled = true; lb.title = st.data.viewOnly ? "View only" : "Calls API needs Email Pro+"; }
        acts.appendChild(lb);
      }
      box.appendChild(acts);
      if (c.live) box.appendChild(h("p", { class: "sd-muted sd-o-small", text: "Read from lemlist just now; it appears here after the next sync. Log a call works once it is synced (or log it in lemlist)." }));
      if (srch.form && srch.form.open && !c.live) box.appendChild(cardForm(c, ro));
      if (c.signal) {
        var s = c.signal, sj = safeHref(s.jobUrl);
        box.appendChild(h("div", { class: "sd-k-sig" }, h("span", { class: "sd-k-eyebrow", text: "Signal (" + s.match + ")" }),
          h("span", { class: "sd-o-small13", text: [s.track, s.jobTitle, s.company, s.roleGroup, s.dateFound ? "found " + s.dateFound : "", s.tab + " row " + s.row].filter(Boolean).join(" · ") }),
          sj ? h("a", { href: sj, target: "_blank", rel: "noopener noreferrer", class: "sd-o-small13", text: sj }) : null));
      }
      box.appendChild(h("h3", { class: "sd-k-h3", text: "Call history" }));
      if (!c.calls.length) box.appendChild(h("p", { class: "sd-muted sd-o-small13", text: c.live ? "Not synced yet." : "No calls logged yet." }));
      else box.appendChild(h("ul", { class: "sd-k-hist" }, c.calls.map(function (x) {
        return h("li", { class: "sd-k-hrow" }, h("span", { class: "sd-o-small13 sd-o-strong", text: whenLong(x.at) + " · " + x.outcome + (x.callback ? " · call back " + x.callback : "") }),
          h("span", { class: "sd-muted sd-o-small", text: [x.campaign, x.source === "lemlist" ? "in lemlist" : (x.by ? "by " + x.by : "")].filter(Boolean).join(" · ") }),
          x.note ? h("span", { class: "sd-k-hnote", text: x.note }) : null);
      })));
      box.appendChild(h("h3", { class: "sd-k-h3", text: "Lead variables (" + c.fields.length + ")" }));
      if (!c.fields.length) box.appendChild(h("p", { class: "sd-muted sd-o-small13", text: "No variables or custom fields on this lead." }));
      c.fields.forEach(function (f) {
        box.appendChild(h("div", { class: "sd-k-var" }, h("div", { class: "sd-o-between" }, h("span", { class: "sd-k-script-label", text: f.name }), copyBtn(f.value)),
          h("p", { class: "sd-k-var-text", text: f.value })));
      });
      if (c.others && c.others.length) box.appendChild(h("p", { class: "sd-muted sd-o-small", text: "Also in: " + c.others.map(function (o) { return o.campaign.name; }).join(", ") }));
      return box;
    }
    // the same outcome / note / call-back steps as Now calling; logs the call on the lead (POST /calls {leadId}), no task
    function cardForm(c, ro) {
      var f = srch.form, d = st.data, box = h("div", { class: "sd-k-now sd-k-cardform", role: "group", "aria-label": "Log a call" });
      box.appendChild(h("span", { class: "sd-k-step", text: "1. Did they answer?" }));
      var a1 = btn("Answered", f.ans === true, function () { f.ans = true; f.res = null; render(); }), a2 = btn("Not answered", f.ans === false, function () { f.ans = false; f.res = null; render(); });
      if (ro) { a1.disabled = true; a2.disabled = true; }
      box.appendChild(h("div", { class: "sd-o-wrap" }, a1, a2));
      var opts = f.ans === null ? [] : (f.ans ? d.statuses.answered : d.statuses.notAnswered);
      if (f.ans !== null) {
        box.appendChild(h("span", { class: "sd-k-step", text: "2. Outcome" }));
        box.appendChild(h("div", { class: "sd-o-wrap", role: "group", "aria-label": "Outcome" }, opts.map(function (o) {
          var b = btn(o.label, f.res === o.key, function () { f.res = o.key; render(); });
          b.title = [o.positive ? "marks the lead interested" : "", o.negative ? "marks the lead not interested" : "", o.pauses ? "pauses the campaign" : ""].filter(Boolean).join(", ");
          if (ro) b.disabled = true;
          return b;
        })));
      }
      box.appendChild(h("label", { for: "card-note", class: "sd-k-step", text: "3. Note (goes to lemlist)" }));
      var note = h("textarea", { id: "card-note", rows: "3", class: "sd-k-textarea", placeholder: "e.g. Called back about the Data Architect, wants CVs Friday", maxlength: "2000" });
      note.value = f.note;
      note.addEventListener("input", function () { f.note = note.value; });
      box.appendChild(note);
      var tomorrow = new Date(Date.now() + 86400000);
      var cb = h("input", { id: "card-callback", type: "date", class: "sd-k-date", min: tz(tomorrow, { year: "numeric" }) + "-" + tz(tomorrow, { month: "2-digit" }) + "-" + tz(tomorrow, { day: "2-digit" }) });
      cb.value = f.cb;
      cb.addEventListener("change", function () { f.cb = cb.value; render(); });
      box.appendChild(h("div", { class: "sd-o-wrap" }, h("label", { for: "card-callback", class: "sd-muted sd-o-small13", text: "Call back on" }), cb));
      var save = h("button", { type: "button", class: "sd-k-save", onclick: function () { saveLeadCall(c); }, text: f.busy ? "Saving…" : f.res ? "Save call on this lead" : "Pick an outcome first" });
      if (!f.res || f.busy || ro) save.disabled = true;
      box.appendChild(save);
      box.appendChild(h("span", { class: "sd-muted sd-o-small", text: "Logs the call on the lead in lemlist (no task is completed or moved)" + (f.cb ? "; the call-back date becomes an Atlas task when Atlas writes are on" : "") + (f.note ? "; the note also goes to Atlas when Atlas writes are on" : "") + "." }));
      if (f.last) box.appendChild(h("ul", { class: "sd-k-results", "aria-live": "polite", "aria-label": "Saved to" }, [h("li", { class: "sd-k-results-head", text: "Last save:" })].concat(f.last.map(function (x) {
        return h("li", { class: "sd-k-result " + (x.ok === true ? "sd-k-result-ok" : x.ok === false ? "sd-k-result-err" : "sd-k-result-info"), text: x.text });
      }))));
      return box;
    }
    function saveLeadCall(c) {
      var f = srch.form;
      if (!f || !f.res || f.busy) return;
      f.busy = true; render();
      api("/api/calls/logLead", { method: "POST", body: { leadId: c.id, attempt: f.attempt, answered: f.ans, status: f.res, note: f.note, callbackDate: f.cb } }).then(function (r) {
        f.busy = false;
        if (r.results) f.last = r.results;
        if (r.ok === false) { st.msg = { kind: "error", text: r.message }; render(); return; } // same attempt: Save again sends nothing twice
        if (r.preview) { st.msg = { kind: "warn", text: previewText(r) }; render(); return; }
        if (r.card) srch.card = r.card;
        if (r.today) st.data.today = r.today;
        var last = f.last;
        srch.form = newForm(); srch.form.last = last;
        st.msg = { kind: "ok", text: r.message }; render();
      }, function (e) { f.busy = false; say("error", e.message); });
    }
    // ---------------------------------------------------------- title (the sub-tabs are the pill row under the top bar)
    function header() {
      return h("div", { class: "sd-o-titlebar" }, h("h1", { class: "sd-o-h1", text: st.sub === "inbox" ? "Inbox" : "SDR desk" }));
    }
    function banners() {
      var d = st.data, out = [];
      if (!d) return out;
      if (d.writes !== "on") out.push(h("p", { class: "sd-k-banner", role: "status", text: "Preview mode: LEMLIST_WRITES is off, so nothing is sent to lemlist. Every button shows what it would send." }));
      if (d.viewOnly) out.push(h("p", { class: "sd-k-banner", role: "status", text: "View only: your login is not allowed to send or log calls as the lemlist user." }));
      if (!d.statuses.callsApi) out.push(h("p", { class: "sd-k-banner", role: "status", text: "Calls API needs Email Pro+: call tasks are listed, but log the calls in lemlist itself. Manual tasks and the inbox work." }));
      if (st.msg) out.push(h("p", { class: "sd-k-banner sd-k-banner-" + st.msg.kind, role: st.msg.kind === "error" ? "alert" : "status", text: st.msg.text }));
      if (st.error) out.push(h("p", { class: "sd-k-banner sd-k-banner-error", role: "alert", text: st.error }));
      return out;
    }

    // ---------------------------------------------------------- A. call tasks + "Now calling"
    function callsSection() {
      var d = st.data;
      var queue = d.queue.filter(function (q) { return !st.caller || q.assignedTo === st.caller; });
      var cur = queue.filter(function (q) { return q.id === st.sel && !st.logged[q.id]; })[0] || queue.filter(function (q) { return !st.logged[q.id]; })[0] || null;
      if (cur && cur.id !== st.sel) { st.sel = cur.id; resetCall(); }
      var callerSel = h("select", { id: "owner", class: "sd-k-select", "aria-label": "Caller" });
      [["", "All callers"]].concat(d.callers.map(function (u) { return [u.userId, u.name]; })).forEach(function (o) { var op = h("option", { value: o[0], text: o[1] }); if (o[0] === st.caller) op.selected = true; callerSel.appendChild(op); });
      callerSel.addEventListener("change", function () { st.caller = callerSel.value; render(); });
      var list = h("div", { class: "sd-k-list" });
      if (!queue.length) list.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "No call tasks in lemlist right now." }));
      queue.forEach(function (k) {
        var done = st.logged[k.id], on = cur && k.id === cur.id, du = due(k);
        list.appendChild(h("button", { type: "button", class: "sd-k-row" + (on ? " sd-k-row-on" : done ? " sd-k-row-done" : ""), "aria-current": on ? "true" : null,
          onclick: function () { if (!st.logged[k.id] && st.sel !== k.id) { st.sel = k.id; resetCall(); render(); } } },
          h("span", { class: "sd-k-cell" }, h("span", { class: "sd-o-strong", text: k.name }), h("span", { class: "sd-muted sd-o-small", text: [k.jobTitle, k.company].filter(Boolean).join(" · ") })),
          h("span", { class: "sd-k-cell" }, h("span", { class: "sd-o-small13", text: [k.campaign, k.step ? "step " + k.step : ""].filter(Boolean).join(" · ") }),
            h("span", { class: "sd-o-signal", text: k.signal ? k.signal.track + " · " + k.signal.jobTitle : (k.kind === "manualCall" ? k.title : "") })),
          h("span", { class: "sd-o-small" + (du.late ? " sd-k-late" : " sd-muted"), text: du.text }),
          h("span", { class: "sd-k-status sd-pill-fill " + (done ? done.cls : on ? "sd-c-call" : "sd-st-in-sequence"), text: done ? done.label : on ? "Calling" : "To call" })));
      });
      var t = d.today;
      return h("section", { class: "sd-card sd-k-sec sd-c-call", "aria-label": "Call tasks" },
        h("div", { class: "sd-k-head" },
          h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("h2", { class: "sd-k-h2" }, "Call tasks ", h("span", { class: "sd-k-count", text: d.counts.calls + " due" })),
            h("span", { class: "sd-muted sd-o-small13", text: "Synced from lemlist Tasks. Logging the outcome here completes the task in lemlist and moves the lead to its next step." })),
          h("div", { class: "sd-o-wrap" }, h("span", { class: "sd-muted sd-o-small13" }, "Done today: ", h("strong", { class: "sd-k-strong", text: String(t.done) }), " · answered " + t.answered + " · positive " + t.positive),
            h("label", { for: "owner", class: "sr-only", text: "Caller" }), callerSel)),
        searchBlock(), h("div", { class: "sd-k-body" }, list, nowCalling(cur)));
    }
    function nowCalling(cur) {
      var d = st.data;
      var box = h("div", { class: "sd-k-now", "aria-label": "Now calling", role: "region" });
      if (!cur) {
        box.appendChild(h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("span", { class: "sd-k-eyebrow", text: "Now calling" }), h("span", { class: "sd-k-name", text: "All calls done" }),
          h("span", { class: "sd-o-small13", text: "Context: Nothing left in the queue." })));
        return box;
      }
      var c = cur.context, parts = [];
      if (c.events.length) parts.push(c.events.map(function (e) { return e.label + " " + when(e.at); }).join("; "));
      else parts.push("No email or LinkedIn activity yet");
      if (c.atlas) parts.push((c.atlas.matching !== null ? c.atlas.matching + " matching titles in Atlas" : c.atlas.pool + " in the Atlas pool"));
      if (cur.signal) parts.push("Signal: " + cur.signal.track + " · " + cur.signal.jobTitle);
      if (cur.kind === "manualCall") parts.push("lemlist task: " + cur.title);
      var tel = c.tel && /^tel:\+?[0-9]{4,20}$/.test(c.tel) ? c.tel : null; // digits only (built by the server)
      var li = safeHref(c.linkedin);
      box.appendChild(h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("span", { class: "sd-k-eyebrow", text: "Now calling" }), h("span", { class: "sd-k-name", text: cur.name }),
        h("span", { class: "sd-muted sd-o-small13", text: [cur.jobTitle, cur.company].filter(Boolean).join(" · ") }), h("span", { class: "sd-o-small13", text: "Context: " + parts.join(". ") + "." })));
      var sb = scriptBox(c.script);
      if (sb) box.appendChild(sb);
      var vb = voicemailBox(c.voicemail);
      if (vb) box.appendChild(vb);
      box.appendChild(h("div", { class: "sd-o-wrap" },
        tel ? h("a", { href: tel, class: "sd-k-callbtn", text: "Call " + c.phone }) : h("span", { class: "sd-k-nophone sd-muted", text: "No phone number in lemlist" }),
        li ? h("a", { href: li, target: "_blank", rel: "noopener noreferrer", class: "sd-btn-link", text: "LinkedIn" }) : null, jobBtn(c.jobUrl)));
      var ro = d.viewOnly || !d.statuses.callsApi;
      box.appendChild(h("span", { class: "sd-k-step", text: "1. Did they answer?" }));
      var a1 = btn("Answered", st.ans === true, function () { st.ans = true; st.res = null; render(); }), a2 = btn("Not answered", st.ans === false, function () { st.ans = false; st.res = null; render(); });
      if (ro) { a1.disabled = true; a2.disabled = true; }
      box.appendChild(h("div", { class: "sd-o-wrap" }, a1, a2));
      var opts = st.ans === null ? [] : (st.ans ? d.statuses.answered : d.statuses.notAnswered);
      if (st.ans !== null) { // step 2 appears once step 1 is picked, with only that group's outcomes (changing step 1 clears it)
        box.appendChild(h("span", { class: "sd-k-step", text: "2. Outcome" }));
        box.appendChild(h("div", { class: "sd-o-wrap", role: "group", "aria-label": "Outcome" }, opts.map(function (o) {
          var b = btn(o.label, st.res === o.key, function () { st.res = o.key; render(); });
          b.title = [o.positive ? "marks the lead interested" : "", o.negative ? "marks the lead not interested" : "", o.pauses ? "pauses the campaign" : ""].filter(Boolean).join(", ");
          if (ro) b.disabled = true;
          return b;
        })));
      }
      box.appendChild(h("label", { for: "call-note", class: "sd-k-step", text: "3. Note (goes to lemlist)" }));
      var note = h("textarea", { id: "call-note", rows: "3", class: "sd-k-textarea", placeholder: "e.g. Hiring 2 SOC analysts in Q1, call back Monday", maxlength: "2000" });
      note.value = st.note;
      note.addEventListener("input", function () { st.note = note.value; });
      box.appendChild(note);
      var tomorrow = new Date(Date.now() + 86400000);
      var cb = h("input", { id: "callback", type: "date", class: "sd-k-date", min: tz(tomorrow, { year: "numeric" }) + "-" + tz(tomorrow, { month: "2-digit" }) + "-" + tz(tomorrow, { day: "2-digit" }) });
      cb.value = st.cb;
      cb.addEventListener("change", function () { st.cb = cb.value; render(); });
      box.appendChild(h("div", { class: "sd-o-wrap" }, h("label", { for: "callback", class: "sd-muted sd-o-small13", text: "Call back on" }), cb));
      var lbl = st.res ? (st.cb ? "Save & move task to " + st.cb : "Save & complete task in lemlist") : "Pick an outcome first";
      var save = h("button", { type: "button", class: "sd-k-save", onclick: function () { saveCall(cur); }, text: st.busy ? "Saving…" : lbl });
      if (!st.res || st.busy || ro) save.disabled = true;
      box.appendChild(save);
      var resLabel = st.res ? (opts.filter(function (o) { return o.key === st.res; })[0] || {}).label : "";
      box.appendChild(h("span", { class: "sd-muted sd-o-small", text: st.res ? (st.cb ? "Logs the call as \"" + resLabel + "\" with your note, moves this lemlist task to " + st.cb + " with your note and keeps it open (plus an Atlas note and task when Atlas writes are on)." : "Logs the call as \"" + resLabel + "\" with your note (also as an Atlas note when Atlas writes are on), completes the lemlist task, and opens the next call.") : "Choose Answered or Not answered, then the outcome." }));
      if (st.lastSave) { // one line per destination: lemlist / Atlas note / Atlas task
        box.appendChild(h("ul", { class: "sd-k-results", "aria-live": "polite", "aria-label": "Saved to" }, [h("li", { class: "sd-k-results-head", text: "Last save" + (st.lastSave.name ? " (" + st.lastSave.name + ")" : "") + ":" })].concat(st.lastSave.results.map(function (x) {
          return h("li", { class: "sd-k-result " + (x.ok === true ? "sd-k-result-ok" : x.ok === false ? "sd-k-result-err" : "sd-k-result-info"), text: x.text });
        }))));
      }
      box.appendChild(h("span", { class: "sd-muted sd-o-small", text: d.sender ? d.sender.label : "View only: calls cannot be logged from this login." }));
      return box;
    }
    function saveCall(cur) {
      if (!st.res || st.busy) return;
      var opts = st.ans ? st.data.statuses.answered : st.data.statuses.notAnswered;
      var o = opts.filter(function (x) { return x.key === st.res; })[0] || { label: st.res };
      st.busy = true; render();
      api("/api/calls/log", { method: "POST", body: { taskId: cur.id, attempt: st.attempt, answered: st.ans, status: st.res, note: st.note, callbackDate: st.cb } }).then(function (r) {
        st.busy = false;
        if (r.results) st.lastSave = { name: cur.name, results: r.results };
        if (r.retry) { say("warn", r.message); return; }
        if (r.ok === false && r.results) { st.msg = { kind: "error", text: r.message }; render(); return; } // keep the form (same attempt): Save again sends nothing twice
        if (r.preview) { st.logged[cur.id] = { label: "Preview", cls: "sd-c-fin" }; st.msg = { kind: "warn", text: previewText(r) }; }
        else if (r.ok) { st.logged[cur.id] = { label: st.cb ? "Call back" : o.label, cls: o.positive ? "sd-c-int" : o.negative ? "sd-c-bnc" : "sd-c-fin" }; st.msg = { kind: "ok", text: r.message }; if (r.today) st.data.today = r.today; }
        else { st.msg = { kind: "warn", text: r.message }; }
        resetCall();
        st.sel = null;
        if (r.refreshed || r.ok) load(); else render();
      }, function (e) { st.busy = false; say("error", e.message); });
    }

    // ---------------------------------------------------------- B. manual tasks
    function manualSection() {
      var d = st.data;
      var count = function (f) { return d.manual.filter(function (m) { return (f === "all" || m.manualType === f) && !st.mDone[m.id]; }).length; };
      var filters = MF.filter(function (f) { return ["all", "call", "li", "email", "ooo"].indexOf(f[0]) >= 0; }); // as in the mockup; visits and other tasks show under All
      var list = h("div", { class: "sd-k-mlist" });
      var shown = d.manual.filter(function (m) { return st.mFilter === "all" || m.manualType === st.mFilter; });
      if (!shown.length) list.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "No open manual tasks here." }));
      shown.forEach(function (m) {
        var t = MT[m.manualType] || MT.task, du = due(m), closed = st.mDone[m.id];
        var typeLabel = m.manualType === "li" && m.type === "linkedinInvite" ? "LinkedIn invite" : m.manualType === "li" && m.type === "linkedinVoiceNote" ? "LinkedIn voice note" : t[0];
        var left = h("div", { class: "sd-k-mleft" }, h("span", { class: "sd-k-type " + t[1], text: typeLabel }),
          h("div", { class: "sd-o-stack-xxs" }, h("span", { class: "sd-o-strong", text: m.title || typeLabel }),
            h("span", { class: "sd-muted sd-o-small", text: [m.name, m.company, m.campaign].filter(Boolean).join(" · ") }),
            m.preview ? h("span", { class: "sd-k-preview" }, h("span", { class: "sd-k-approx", text: "Approximate preview" }), (m.preview.subject ? "Subject: " + m.preview.subject + "\n" : "") + m.preview.text) : null,
            m.script ? h("span", { class: "sd-k-preview sd-k-preview-call" }, h("span", { class: "sd-k-approx", text: m.script.empty ? "No script for this lead · step text" : "Call script" }),
              m.script.empty ? m.script.raw : m.script.text) : null));
        var right = h("div", { class: "sd-o-wrap" }, h("span", { class: "sd-k-due" + (du.late ? " sd-k-late" : " sd-muted"), text: du.text }));
        if (closed) right.appendChild(h("span", { class: "sd-k-closed sd-pill-fill " + (closed === "Skipped" || closed === "Preview" ? "sd-c-fin" : "sd-c-int"), text: closed }));
        else {
          var primary = m.kind === "manualCall" ? btn("Log call", true, function () { window.location.href = "/calls/tasks?task=" + encodeURIComponent(m.id); }, null)
            : m.kind === "message" ? btn("Send", true, function () { manualAction(m, "send"); }) : btn("Done", true, function () { manualAction(m, "done"); });
          primary.removeAttribute("aria-pressed");
          var skip = btn("Skip", null, function () { manualAction(m, "skip"); });
          if (d.viewOnly) { primary.disabled = m.kind !== "manualCall"; skip.disabled = true; }
          right.appendChild(h("div", { class: "sd-k-btns" }, primary, skip));
        }
        list.appendChild(h("div", { class: "sd-k-mrow" + (closed ? " sd-k-row-done" : "") }, left, right));
      });
      return h("section", { class: "sd-card sd-k-sec sd-c-message", "aria-label": "Manual tasks" },
        h("div", { class: "sd-k-head" },
          h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("h2", { class: "sd-k-h2" }, "Manual tasks ", h("span", { class: "sd-k-count", text: count("all") + " open" })),
            h("span", { class: "sd-muted sd-o-small13", text: "Every manual step from lemlist: follow-up calls, LinkedIn messages and emails to review, out-of-office checks. Done or Skip here closes it in lemlist." })),
          h("div", { class: "sd-o-group", role: "group", "aria-label": "Task type" }, filters.map(function (f) {
            var b = btn(f[1] + " ", st.mFilter === f[0], function () { st.mFilter = f[0]; render(); });
            b.appendChild(h("span", { class: "sd-k-tabcount", text: String(count(f[0])) }));
            return b;
          }))),
        list,
        h("span", { class: "sd-muted sd-o-small", text: "Call-type manual tasks (\"Calling again\", \"Final call\") open the call logger, so the outcome is recorded too. Message tasks show the text lemlist will send; Send closes the task and lemlist sends the step." }));
    }
    function manualAction(m, action) {
      var go = action !== "send" ? Promise.resolve(true) : confirmDialog("Send this step to " + m.name + "?",
        "lemlist sends the " + (m.type === "email" ? "email" : "LinkedIn step") + " exactly as it is in the campaign \"" + m.campaign + "\" (the preview here is approximate). "
        + (st.data.sender ? st.data.sender.label + "." : ""), "Send");
      go.then(function (yes) {
        if (!yes) return;
        api("/api/calls/task", { method: "POST", body: { taskId: m.id, action: action, confirm: action === "send" ? true : undefined } }).then(function (r) {
          st.mDone[m.id] = r.preview ? "Preview" : r.refreshed ? "Closed" : { send: "Sent", done: "Done", skip: "Skipped" }[action];
          st.msg = { kind: r.preview || r.refreshed ? "warn" : "ok", text: r.preview ? previewText(r) : r.message };
          if (r.ok && !r.preview) load(); else render();
        }, function (e) { say("error", e.message); });
      });
    }

    // ---------------------------------------------------------- C. inbox (mirrors the lemlist inbox)
    function campLine(x) {
      if (x.inCampaign === false) return "Not in a campaign";
      var camp = x.campaign ? x.campaign + (x.campaignStatus && x.campaignStatus !== "running" ? " · " + x.campaignStatus : "") : "";
      return [x.company, camp, x.signal].filter(Boolean).join(" · ");
    }
    function inboxSection() {
      var ib = st.inbox, d = st.data;
      var left = h("div", { class: "sd-k-ileft" });
      var search = h("input", { id: "inbox-search", type: "search", class: "sd-k-isearch", placeholder: "Search name, email or company", "aria-label": "Search conversations", maxlength: "100" });
      search.value = ib.q;
      search.addEventListener("input", function () {
        ib.q = search.value;
        clearTimeout(ib.qTimer);
        ib.qTimer = setTimeout(function () { ib.sel = null; loadInbox(); }, 350);
      });
      left.appendChild(h("div", { class: "sd-k-ihead" },
        h("div", { class: "sd-o-between" }, h("h2", { class: "sd-o-h2", text: "Inbox" }), h("span", { class: "sd-muted sd-o-small", text: ib.unread + " new · " + ib.total + (ib.view === "all" && ib.filter === "all" && !ib.q ? " replies" : " shown") })),
        h("div", { class: "sd-k-views", role: "group", "aria-label": "Show" }, [["all", "All replies"], ["yourTurn", "Your turn" + (ib.yourTurn ? " (" + ib.yourTurn + ")" : "")], ["recent7", "Replied in last 7 days"]].map(function (v) {
          return btn(v[1], ib.view === v[0], function () { ib.view = v[0]; ib.sel = null; loadInbox(); }, "sd-btn-sm");
        })),
        search,
        h("div", { class: "sd-k-chips", role: "group", "aria-label": "Inbox filter" }, [["all", "All"], ["unread", "Unread"], ["Interested", "Interested"], ["Meeting", "Meeting"], ["Not interested", "Not interested"], ["Out of office", "Out of office"]].map(function (f) {
          return btn(f[1], ib.filter === f[0], function () { ib.filter = f[0]; ib.sel = null; loadInbox(); }, "sd-btn-sm");
        }))));
      if (ib.loading) left.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "Reading the lemlist inbox…" }));
      else if (ib.list && !ib.list.length) left.appendChild(h("p", { class: "sd-k-empty sd-muted", text: ib.q ? "No conversation matches \"" + ib.q + "\"." : "No conversations here." }));
      (ib.list || []).forEach(function (c) {
        left.appendChild(h("button", { type: "button", class: "sd-k-conv" + (c.contactId === ib.sel ? " sd-k-conv-on" : ""), "aria-current": c.contactId === ib.sel ? "true" : null, onclick: function () { openThread(c.contactId); } },
          h("span", { class: "sd-o-between" }, h("span", { class: "sd-k-convname" + (c.unread ? " sd-k-unread" : "") }, h("span", { class: "sd-dot " + (c.unread ? "sd-c-accent" : "sd-k-nodot"), "aria-hidden": "true" }), c.name, c.unread ? h("span", { class: "sr-only", text: " (unread)" }) : null),
            c.yourTurn ? h("span", { class: "sd-k-turn", text: "Your turn" }) : null),
          h("span", { class: "sd-muted sd-o-small", text: campLine(c) }),
          h("span", { class: "sd-k-snippet" }, c.ours ? h("span", { class: "sd-k-you", text: "You: " }) : null, c.snippet || ""),
          h("span", { class: "sd-k-dates" }, h("span", { class: "sd-k-chip " + (CH[c.repliedChannel] || CH.email)[1], text: (CH[c.repliedChannel] || CH.email)[0] }),
            h("span", { class: "sd-k-replied", text: "Replied " + shortDay(c.repliedAt) }),
            c.sentAt ? h("span", { class: "sd-muted sd-o-xsmall", text: "Last sent " + shortDay(c.sentAt) }) : null),
          (c.labels || []).length ? h("span", { class: "sd-k-chips6" }, c.labels.map(function (l) { return h("span", { class: "sd-k-lbl " + (LBL[l] || "sd-c-muted"), text: l }); })) : null));
      });
      if (ib.hasMore) left.appendChild(h("div", { class: "sd-k-more" }, btn(ib.more ? "Loading…" : "Load more", null, loadMore, "sd-btn-sm")));
      var right = h("div", { class: "sd-k-iright" });
      var t = ib.thread;
      if (!ib.sel) right.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "Choose a conversation." }));
      else if (!t) right.appendChild(h("p", { class: "sd-k-empty sd-muted", text: "Loading the conversation…" }));
      else {
        var conv = (ib.list || []).filter(function (c) { return c.contactId === t.contactId; })[0] || {};
        var unreadBtn = btn("Mark as unread", null, function () { markUnread(conv.contactId ? conv : { contactId: t.contactId }); }, "sd-btn-sm");
        right.appendChild(h("div", { class: "sd-k-thead" },
          h("div", { class: "sd-o-stack-xxs" }, h("span", { class: "sd-k-tname", text: t.name || conv.name || "Contact" }),
            h("span", { class: "sd-muted sd-o-small13", text: [t.jobTitle, campLine(t)].filter(Boolean).join(" · ") })),
          h("div", { class: "sd-k-chips", role: "group", "aria-label": "Label" }, ["Interested", "Meeting", "Not interested", "Out of office"].map(function (l) {
            var b = btn(l, conv.label === l, function () { setLabel(conv, conv.label === l ? null : l); }, "sd-btn-sm");
            if (d.viewOnly || !conv.contactId) b.disabled = true;
            return b;
          }).concat([unreadBtn]))));
        var msgs = h("div", { class: "sd-k-msgs" });
        if (t.hasOlder) msgs.appendChild(h("div", { class: "sd-k-more" }, btn(ib.older ? "Loading…" : "Load older messages", null, loadOlder, "sd-btn-sm")));
        t.messages.concat(ib.sent.filter(function (s) { return s.contactId === t.contactId; })).forEach(function (m) {
          var key = m.id || (m.at + m.type);
          var showFull = !!ib.full[key];
          var body = h("div", { class: "sd-k-bubble" + (m.out ? " sd-k-bubble-out" : "") },
            h("span", { class: "sd-k-meta", text: (m.out ? "You · " + m.who : (t.name || conv.name || m.who)) + " · " + m.channel + " · " + whenLong(m.at) }),
            m.subject ? h("span", { class: "sd-k-subject", text: m.subject }) : null,
            h("span", { class: "sd-k-text", text: showFull && m.full ? m.full : m.text }),
            m.attachments && m.attachments.length ? h("span", { class: "sd-k-files", text: "Attachments: " + m.attachments.join(", ") }) : (m.hasAttachments ? h("span", { class: "sd-k-files", text: "Has attachments (open in lemlist)" }) : null),
            m.full ? h("button", { type: "button", class: "sd-k-fulltoggle", "aria-expanded": showFull ? "true" : "false", onclick: function () { ib.full[key] = !showFull; render(); }, text: showFull ? "Show less" : "Show full email" }) : null);
          msgs.appendChild(h("div", { class: "sd-k-msgrow" + (m.out ? " sd-k-out" : "") }, body));
        });
        right.appendChild(msgs);
        var box = h("textarea", { id: "reply-box", rows: "4", class: "sd-k-textarea", placeholder: "Write your reply…", maxlength: "5000" });
        box.value = ib.draft;
        box.addEventListener("input", function () { ib.draft = box.value; });
        var liBtn = btn("LinkedIn", ib.ch === "linkedin", function () { ib.ch = "linkedin"; render(); }, "sd-btn-sm");
        if (!t.canLinkedin) { liBtn.disabled = true; liBtn.title = "LinkedIn replies need the lead of a campaign"; }
        var send = h("button", { type: "button", class: "sd-k-send", onclick: function () { sendReply(t); }, text: "Send via lemlist" });
        if (d.viewOnly) send.disabled = true;
        right.appendChild(h("div", { class: "sd-k-compose" },
          h("div", { class: "sd-o-wrap" }, h("span", { class: "sd-muted sd-o-small13", text: "Reply via" }), btn("Email", ib.ch === "email", function () { ib.ch = "email"; render(); }, "sd-btn-sm"), liBtn,
            h("span", { class: "sd-muted sd-o-small", text: d.sender ? d.sender.label + (ib.ch === "email" ? " · lemlist mailbox" : " · LinkedIn via lemlist") : "View only" }),
            !t.canLinkedin ? h("span", { class: "sd-muted sd-o-small", text: "LinkedIn: campaign leads only." }) : null),
          h("label", { for: "reply-box", class: "sr-only", text: "Reply" }), box,
          h("div", { class: "sd-k-composefoot" }, h("span", { class: "sd-muted sd-o-small", text: "Sent through lemlist, in the same thread. The lead's campaign stops automatically after a reply, as in lemlist." }), send)));
      }
      return h("section", { class: "sd-card sd-k-inbox sd-c-email", "aria-label": "Inbox" }, left, right);
    }
    function sendReply(t) {
      var text = (st.inbox.draft || "").trim();
      if (!text) { say("warn", "Write a reply first."); return; }
      var ch = st.inbox.ch;
      confirmDialog("Send this " + (ch === "email" ? "email" : "LinkedIn message") + " to " + (t.name || "this contact") + "?",
        (st.data.sender ? st.data.sender.label + ". " : "") + (ch === "email" ? "It goes out in the same email thread." : "It goes out on LinkedIn through lemlist.") + " No attachments.", "Send").then(function (yes) {
        if (!yes) return;
        api("/api/calls/reply", { method: "POST", body: { contactId: t.contactId, channel: ch, message: text, confirm: true } }).then(function (r) {
          if (r.preview) { st.msg = { kind: "warn", text: previewText(r) }; render(); return; }
          st.inbox.sent.push({ contactId: t.contactId, out: true, who: st.data.sender ? st.data.sender.name : "You", channel: ch === "email" ? "Email" : "LinkedIn", at: new Date().toISOString(), text: text });
          st.inbox.draft = "";
          (st.inbox.list || []).forEach(function (x) { if (x.contactId === t.contactId) { x.ours = true; x.snippet = text.replace(/\s+/g, " ").slice(0, 90); x.at = new Date().toISOString(); } });
          st.msg = { kind: "ok", text: r.message };
          render();
        }, function (e) { say("error", e.message); });
      });
    }
    function markUnread(conv) {
      api("/api/calls/unread", { method: "POST", body: { contactId: conv.contactId } }).then(function (r) {
        (st.inbox.list || []).forEach(function (x) { if (x.contactId === conv.contactId && !x.unread) { x.unread = true; st.inbox.unread++; } });
        setBadge("sd-badge-inbox", st.inbox.unread);
        st.inbox.sel = null; st.inbox.thread = null; // leave it, as lemlist does
        st.msg = { kind: "ok", text: r.message }; render();
      }, function (e) { say("error", e.message); });
    }
    function setLabel(conv, label) {
      api("/api/calls/label", { method: "POST", body: { contactId: conv.contactId, label: label } }).then(function (r) {
        if (r.preview) { st.msg = { kind: "warn", text: previewText(r) }; render(); return; }
        var ours = ["Interested", "Meeting", "Not interested", "Out of office"];
        conv.labels = (conv.labels || []).filter(function (l) { return ours.indexOf(l) < 0; }).concat(r.label ? [r.label] : []);
        conv.label = r.label; st.msg = { kind: "ok", text: r.message }; render();
      }, function (e) { say("error", e.message); });
    }

    function render() {
      var focus = document.activeElement && document.activeElement.id;
      clear(root);
      root.appendChild(header());
      banners().forEach(function (b) { root.appendChild(b); });
      if (!st.data) { if (!st.error) root.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Reading lemlist tasks…")); return; }
      root.appendChild(st.sub === "calls" ? callsSection() : st.sub === "manual" ? manualSection() : inboxSection());
      if (focus) { var el = document.getElementById(focus); if (el && el.focus) el.focus(); }
    }

    // live updates: the webhook marks news in the local database; poll that (cheap) every 15 s, reload what changed, full reload every 60 s
    var ticks = 0;
    setInterval(function () {
      if (document.hidden || st.busy) return;
      ticks++;
      var typing = document.activeElement && (document.activeElement.tagName === "TEXTAREA" || document.activeElement.tagName === "INPUT");
      api("/api/calls/updates").then(function (u) {
        setBadge("sd-badge-calls", u.badge);
        var changed = function (k) { var v = u[k] || 0; var was = st.seen[k]; st.seen[k] = v; return was !== undefined && was !== v; };
        var tasks = changed("tasksAt"), inbox = changed("inboxAt"), any = changed("eventAt");
        if ((tasks || any || ticks % 4 === 0) && st.sub !== "inbox" && !typing && st.ans === null) load();
        if ((inbox || ticks % 4 === 0) && st.inbox.list && !typing) loadInbox(true);
        else if (inbox && st.sub !== "inbox") refreshInboxBadge();
      }, function () { /* offline: try again next tick */ });
    }, 15000);
    render();
    load().then(function () { if (st.sub === "inbox") loadInbox(); else refreshInboxBadge(); });
  }

  var OUTREACH_STATUS_LABEL = { "Replied": "Replied: needs outcome" };
  function statusSlug(s) { return String(s || "").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, ""); }
  function outreachPage() {
    var params = new URLSearchParams(window.location.search);
    var st = { c: params.get("c"), p: params.get("p"), data: null, loading: true, error: null, picker: false, search: "", draft: null, saveName: "",
      compare: false, compareIds: [], compareData: null, board: { view: "table", f: { status: "", campaign: "", track: "", group: "", channel: "", needs: false, q: "" }, page: 1, data: null, loading: false },
      lead: null, leadLoading: false };
    var PERIODS = [["today", "Today"], ["7", "7 days"], ["30", "30 days"]];
    var CHANNELS = [
      { k: "email", name: "Email", short: "Email", chip: "Email", act: "Emails delivered", resp: "Replies", rate: "reply rate" },
      { k: "invite", name: "LinkedIn invites", short: "Invites", chip: "Invite", act: "Invites sent", resp: "Accepted", rate: "acceptance rate" },
      { k: "message", name: "LinkedIn messages", short: "LI msgs", chip: "LI msg", act: "Messages sent", resp: "Replies", rate: "reply rate" },
      { k: "call", name: "Calls", short: "Phone", chip: "Call", act: "Calls made", resp: "Conversations", rate: "connect rate" }];
    var BIZ_COLOR = { "Email": "email", "LinkedIn invites": "invite", "LinkedIn messages": "message", "Calls": "call", "Total": "accent" };
    var RESPONDED = { replied: 1, accepted: 1, answered: 1, positive: 1, negative: 1 };
    var NOT_YET = { "not sent": 1, "not called": 1, "": 1 };
    var ALERTS = { sendLimitReached: "Sending limit reached", connectionIssue: "Mailbox or LinkedIn connection issue", customDomainErrors: "Custom tracking domain error", lemwarmPaused: "lemwarm paused" };
    document.body.classList.add("sd-o-body");
    clear(app);
    var top = h("div", { class: "sd-o-stack" });
    var body = h("div", { class: "sd-o-stack" });
    var boardBox = h("section", { class: "sd-card sd-o-board-card", "aria-label": "Live lead board" });
    var panel = h("div");
    app.appendChild(h("div", { class: "sd-o sd-o-stack" }, top, body, boardBox, panel));

    function ids() { return st.data ? st.data.selection.ids : []; }
    function cParam() { return st.data && !st.data.selection.all ? ids().join(",") : ""; }
    function load(quiet) {
      if (!quiet) { st.loading = true; renderBody(); }
      var q = [];
      if (st.c !== null) q.push("c=" + encodeURIComponent(st.c));
      if (st.p !== null) q.push("p=" + encodeURIComponent(st.p));
      return api("/api/outreach" + (q.length ? "?" + q.join("&") : "")).then(function (d) {
        st.data = d; st.error = null; st.c = d.selection.all ? "" : d.selection.ids.join(","); st.p = d.selection.p;
        try { window.history.replaceState(null, "", "/dashboard" + d.selection.query); } catch (e) { /* ignore */ }
        if (st.compare && st.compareIds.length >= 2) loadCompare();
      }, function (e) { st.error = e.message; }).then(function () { st.loading = false; renderTop(); renderBody(); if (!quiet) { st.board.page = 1; loadBoard(); } else loadBoard(true); });
    }
    function loadBoard(quiet) {
      var f = st.board.f;
      var q = ["page=" + st.board.page];
      if (cParam()) q.push("c=" + encodeURIComponent(cParam()));
      Object.keys(f).forEach(function (k) { if (f[k] === true) q.push(k + "=1"); else if (f[k]) q.push(k + "=" + encodeURIComponent(f[k])); });
      if (!quiet) { st.board.loading = true; renderBoard(); }
      api("/api/outreach/leads?" + q.join("&")).then(function (d) { st.board.data = d; }, function (e) { st.error = e.message; })
        .then(function () { st.board.loading = false; renderBoard(); });
    }
    function loadCompare() {
      api("/api/outreach/compare?c=" + encodeURIComponent(st.compareIds.join(",")) + "&p=" + st.p).then(function (d) { st.compareData = d; renderBody(); }, function (e) { st.error = e.message; renderBody(); });
    }
    function setSelection(list) { st.c = list === null ? "" : list.join(","); st.picker = false; st.draft = null; load(); }
    function openLead(id) {
      st.leadLoading = true; st.lead = { id: id }; renderPanel(true);
      api("/api/outreach/lead?id=" + encodeURIComponent(id)).then(function (d) { st.lead = d; }, function (e) { st.lead = { id: id, error: e.message }; })
        .then(function () { st.leadLoading = false; renderPanel(false); });
    }
    function setOutcome(outcome) {
      var id = st.lead.id;
      api("/api/outreach/outcome", { method: "POST", body: { leadId: id, outcome: outcome } })
        .then(function () { openLead(id); load(true); }, function (e) { st.lead.error = e.message; renderPanel(false); });
    }
    function ts(iso) { return !iso ? 0 : typeof iso === "number" ? iso * 1000 : Date.parse(iso); }
    function ago(iso) {
      if (!iso) return "never";
      var s = Math.max(0, Math.round((Date.now() - ts(iso)) / 1000));
      if (s < 60) return s + " s ago";
      if (s < 3600) return Math.round(s / 60) + " min ago";
      if (s < 86400) return Math.round(s / 3600) + " h ago";
      return Math.round(s / 86400) + " d ago";
    }
    function when(iso) {
      if (!iso) return "";
      var d = new Date(ts(iso)), now = new Date();
      var time = d.toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit", timeZone: "Europe/Brussels" });
      var day = function (x) { return x.toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric", timeZone: "Europe/Brussels" }); };
      if (day(d) === day(now)) return "Today " + time;
      if (day(d) === day(new Date(now.getTime() - 86400000))) return "Yesterday";
      return d.toLocaleDateString("en-GB", { day: "numeric", month: "short", timeZone: "Europe/Brussels" });
    }
    function pct(r) { return r && r.rate !== null ? r.rate + "%" : "–"; }
    function rateText(r) { return r && r.actions ? pct(r) + " (" + fmt(r.responses) + "/" + fmt(r.actions) + ")" : "–"; }
    function pill(text, cls) { return h("span", { class: "sd-pill " + cls, text: text }); }
    function dot(cls) { return h("span", { class: "sd-dot " + cls, "aria-hidden": "true" }); }
    function btn(label, on, onclick, extra) {
      var a = { type: "button", class: "sd-btn" + (on ? " sd-btn-on" : "") + (extra ? " " + extra : ""), onclick: onclick, text: label };
      if (on !== null) a["aria-pressed"] = on ? "true" : "false";
      return h("button", a);
    }
    // section heading as in the mockup: h2 (18 px, or 20 px with big) and a muted sub-line on the right (12 or 13 px)
    function head(title, sub, subSize, big) {
      return h("div", { class: "sd-o-head" }, h("h2", { class: "sd-o-h2" + (big ? " sd-o-h2-lg" : ""), text: title }),
        sub ? h("span", { class: "sd-muted " + (subSize === 13 ? "sd-o-small13" : "sd-o-small"), text: sub }) : null);
    }

    // ---------------------------------------------------------- 1. header: title, live status, period, campaigns, compare
    function renderTop() {
      clear(top);
      var d = st.data;
      var n = d ? d.campaigns.length : 0;
      var label = !d ? "Campaigns: …" : d.selection.all ? "Campaigns: All running (" + n + ")" : "Campaigns: " + d.selection.ids.length + " of " + n;
      if (d) liveStatus(d.dashboard.eventAt, d.dashboard.syncedAt);
      top.appendChild(h("div", { class: "sd-o-titlebar" },
        h("h1", { class: "sd-o-h1", text: "Dashboard" }),
        h("div", { class: "sd-o-actions" },
          h("div", { class: "sd-o-group", role: "group", "aria-label": "Period" }, PERIODS.map(function (x) { return btn(x[1], st.p === x[0], function () { st.p = x[0]; load(); }); })),
          h("button", { type: "button", class: "sd-btn" + (st.picker ? " sd-btn-on" : ""), "aria-expanded": st.picker ? "true" : "false", onclick: function () { st.picker = !st.picker; st.draft = null; renderTop(); }, text: label + " ▾" }),
          btn(st.compare ? "Close compare" : "Compare", st.compare, function () { st.compare = !st.compare; st.compareData = null; renderTop(); renderBody(); }))));
      if (d && d.selection.dropped.length) top.appendChild(notice("warn", "No longer running, removed from your selection: " + d.selection.dropped.join(", ")));
      if (st.picker && d) top.appendChild(picker(d));
      if (st.compare && d) top.appendChild(compareChooser(d));
    }
    function picker(d) {
      var sel = st.draft || (d.selection.all ? d.campaigns.map(function (c) { return c.id; }) : d.selection.ids.slice());
      st.draft = sel;
      var box = h("div", { class: "sd-card sd-o-pad sd-o-stack sd-popover", role: "dialog", "aria-label": "Choose campaigns" });
      var search = h("input", { class: "sd-input", type: "search", placeholder: "Search campaigns", value: st.search, "aria-label": "Search campaigns" });
      var list = h("ul", { class: "sd-o-checklist" });
      function drawList() {
        clear(list);
        var q = st.search.toLowerCase();
        d.campaigns.filter(function (c) { return !q || c.name.toLowerCase().indexOf(q) >= 0; }).forEach(function (c) {
          var cb = h("input", { type: "checkbox", class: "sd-check", checked: sel.indexOf(c.id) >= 0 });
          cb.addEventListener("change", function () { var i = sel.indexOf(c.id); if (cb.checked && i < 0) sel.push(c.id); if (!cb.checked && i >= 0) sel.splice(i, 1); });
          list.appendChild(h("li", null, h("label", { class: "sd-o-checkrow" }, cb, h("span", { class: "sd-o-grow", text: c.name }), h("span", { class: "sd-muted sd-o-small", text: fmt(c.leads) + " leads" }))));
        });
      }
      search.addEventListener("input", function () { st.search = search.value; drawList(); });
      drawList();
      box.appendChild(search);
      box.appendChild(list);
      var set = function (arr) { sel.length = 0; arr.forEach(function (x) { sel.push(x); }); drawList(); };
      box.appendChild(h("div", { class: "sd-o-wrap" },
        btn("Select all", null, function () { set(d.campaigns.map(function (c) { return c.id; })); }),
        btn("Clear", null, function () { set([]); }),
        d.groups.map(function (g) { return btn(g.name + " (" + g.ids.length + ")", null, function () { set(g.ids); }); })));
      if (d.saved.length) box.appendChild(h("div", { class: "sd-o-stack-xs" }, h("span", { class: "sd-o-label", text: "Saved selections" }),
        h("ul", { class: "sd-o-wrap" }, d.saved.map(function (s) {
          return h("li", { class: "sd-o-wrap-xs" },
            btn(s.name + " (" + s.c.length + ")", null, function () { set(s.c); }),
            h("button", { type: "button", class: "sd-btn sd-btn-icon", "aria-label": "Delete saved selection " + s.name, onclick: function () {
              if (!window.confirm("Delete the saved selection \"" + s.name + "\"?")) return;
              api("/api/outreach/selection", { method: "POST", body: { action: "delete", id: s.id } }).then(function () { load(true).then(renderTop); });
            }, text: "×" }));
        }))));
      var nameIn = h("input", { class: "sd-input sd-o-grow", type: "text", placeholder: "Name this selection", value: st.saveName, "aria-label": "Selection name" });
      nameIn.addEventListener("input", function () { st.saveName = nameIn.value; });
      box.appendChild(h("div", { class: "sd-o-wrap" },
        h("button", { type: "button", class: "sd-btn sd-btn-on", onclick: function () { setSelection(sel.length === d.campaigns.length ? null : sel.slice()); }, text: "Apply" }),
        h("div", { class: "sd-o-wrap sd-o-grow" }, nameIn, btn("Save", null, function () {
          api("/api/outreach/selection", { method: "POST", body: { action: "save", name: st.saveName, c: sel } })
            .then(function () { st.saveName = ""; load(true).then(renderTop); }, function (e) { window.alert(e.message); });
        }))));
      return box;
    }
    function compareChooser(d) {
      return h("div", { class: "sd-card sd-o-pad sd-o-stack", role: "group", "aria-label": "Compare campaigns" },
        h("span", { class: "sd-muted sd-o-small", text: "Choose 2 or 3 campaigns to compare side by side." }),
        h("div", { class: "sd-o-wrap" }, d.campaigns.map(function (c) {
          var on = st.compareIds.indexOf(c.id) >= 0;
          var b = btn(c.name, on, function () {
            var i = st.compareIds.indexOf(c.id); if (i >= 0) st.compareIds.splice(i, 1); else st.compareIds.push(c.id);
            st.compareData = null; renderTop(); if (st.compareIds.length >= 2) loadCompare(); else renderBody();
          });
          if (!on && st.compareIds.length >= 3) b.disabled = true;
          return b;
        })));
    }

    // ---------------------------------------------------------- sections 2-6
    function tile(label, t, sub, color) {
      var delta = t.delta === 0 ? "Same as the previous period" : (t.delta > 0 ? "+" : "−") + fmt(Math.abs(t.delta)) + (t.pct !== null ? " (" + (t.pct > 0 ? "+" : "") + t.pct + "%)" : "") + " vs the previous period";
      return h("div", { class: "sd-card sd-o-tile sd-c-" + color, title: delta + " (" + fmt(t.prev) + " before)" },
        h("span", { class: "sd-muted sd-o-tile-label", text: label }), h("span", { class: "sd-o-tile-value", text: fmt(t.value) }),
        h("span", { class: "sd-muted sd-o-small", text: sub }));
    }
    function channelCard(def, c) {
      var extra = fmt(c.extra.value) + (c.extra.pct !== null ? " (" + c.extra.pct + "%)" : "");
      var barW = c.rate.rate === null ? 0 : Math.min(100, Math.round(c.rate.rate * 3));
      var rows = [[def.act, def.k === "email" ? c.delivered : c.actions], [def.resp, c.responses], ["Leads reached", c.reached], [c.extra.label, null, extra], ["Meetings from it", c.meetings]];
      return h("div", { class: "sd-card sd-o-channel sd-c-" + def.k },
        h("div", { class: "sd-o-between" }, h("span", { class: "sd-o-channel-name", text: def.name }), pill(def.short, "sd-pill-fill sd-c-" + def.k)),
        h("div", { class: "sd-o-baseline" }, h("span", { class: "sd-o-rate", text: pct(c.rate) }), h("span", { class: "sd-muted sd-o-small13", text: def.rate })),
        h("div", { class: "sd-o-bar", "aria-hidden": "true" }, h("div", { class: "sd-o-bar-fill", width: barW + "%" })),
        h("dl", { class: "sd-o-kv" }, [].concat.apply([], rows.map(function (r) { return [h("dt", { class: "sd-muted", text: r[0] }), h("dd", { text: r[2] !== undefined ? r[2] : fmt(r[1]) })]; }))));
    }
    function table(cols, rows, opts) {
      opts = opts || {};
      return h("div", { class: "sd-o-scroll" }, h("table", { class: "sd-o-table" + (opts.wide ? " sd-o-table-wide" : "") },
        h("caption", { class: "sr-only", text: opts.caption || "" }),
        h("thead", null, h("tr", null, cols.map(function (x, i) { return h("th", { scope: "col", class: i < (opts.left || 1) ? "sd-left" : "", text: x }); }))),
        h("tbody", null, rows.map(function (r) {
          return h("tr", { class: r.total ? "sd-o-total" : "" }, r.cells.map(function (x, i) {
            var cell = typeof x === "string" ? document.createTextNode(x) : x;
            return i === 0 ? h("th", { scope: "row", class: "sd-left" }, cell) : h("td", { class: i < (opts.left || 1) ? "sd-left" : "" }, cell);
          }));
        }))));
    }
    function needsCard(n) {
      var items = [];
      var lead = function (x) { return function () { openLead(x.leadId); }; };
      n.replies.forEach(function (x) { var li = String(x.type).indexOf("linkedin") === 0; items.push({ kind: li ? "LinkedIn reply" : "Email reply", c: li ? "message" : "email", text: x.name + (x.company ? " (" + x.company + ")" : "") + " replied: set an outcome", at: x.at, campaign: x.campaign, open: lead(x) }); });
      n.meetings.forEach(function (x) { items.push({ kind: "Meeting", c: "meet", text: x.name + (x.company ? " (" + x.company + ")" : "") + " booked a meeting", at: x.at, campaign: x.campaign, open: lead(x) }); });
      n.callbacks.forEach(function (x) { items.push({ kind: "Call back", c: "call", text: x.name + " asked for a call back", at: x.at, campaign: x.campaign, open: lead(x) }); });
      n.bounces.forEach(function (x) { items.push({ kind: "Bounce", c: "bnc", text: x.name + (x.company ? " (" + x.company + ")" : "") + " email bounced: check the address", at: x.at, campaign: x.campaign, open: lead(x) }); });
      n.alerts.slice(-5).forEach(function (a) { items.push({ kind: "Alert", c: "win", text: ALERTS[a.type] || a.type, at: a.at }); });
      if (n.unpushed.count) items.push({ kind: "To push", c: "win", text: fmt(n.unpushed.count) + " approved decision maker" + (n.unpushed.count === 1 ? "" : "s") + " not yet in lemlist"
        + (n.unpushed.items.length ? ": " + n.unpushed.items.slice(0, 3).map(function (x) { return x.company + " (" + x.track + ")"; }).join(", ") + (n.unpushed.count > 3 ? " …" : "") : ""), whenText: "Signal Desk" });
      var shown = items.slice(0, 12);
      return h("section", { class: "sd-card sd-o-pad sd-o-needs-card sd-o-side", "aria-label": "Needs action" },
        h("h2", { class: "sd-o-h2" }, "Needs action ", h("span", { class: "sd-badge", text: String(items.length) })),
        items.length ? null : h("span", { class: "sd-muted sd-o-small", text: "Nothing waiting. Call-back requests arrive with the Calls tab." }),
        shown.map(function (it) {
          var inner = [pill(it.kind, "sd-pill-fill sd-c-" + it.c), h("span", { class: "sd-o-stack-xxs" }, h("span", { class: "sd-o-text", text: it.text }), h("span", { class: "sd-muted sd-o-small", text: it.whenText || when(it.at) + (it.campaign ? " · " + it.campaign : "") }))];
          return it.open ? h("button", { type: "button", class: "sd-o-action", onclick: it.open }, inner) : h("div", { class: "sd-o-action" }, inner);
        }),
        items.length > shown.length ? h("span", { class: "sd-muted sd-o-small", text: "+" + (items.length - shown.length) + " more (use “Needs action only” on the lead board)" }) : null);
    }
    function funnelCard(f, label) {
      var max = Math.max.apply(null, f.map(function (x) { return x.value; }).concat([1]));
      return h("section", { class: "sd-card sd-o-pad sd-o-stack-s", "aria-label": "Funnel" },
        head("Funnel: signal to new client", label, 13),
        h("ol", { class: "sd-o-funnel" }, f.map(function (x, i) {
          var rate = i === 3 || i === 4 || x.pct === null ? "" : x.pct + "%"; // as in the mockup: no % into "Pushed" and "Reached" (different bases)
          return h("li", { class: "sd-o-funnel-row", title: x.scope === "workbook" ? "From the master sheet: counts all campaigns, not only the selected ones" : null }, h("span", { class: "sd-o-text", text: x.name }),
            h("span", { class: "sd-o-funnel-track", "aria-hidden": "true" }, h("span", { class: "sd-o-funnel-fill sd-f-" + i, width: Math.max(1, Math.round(100 * x.value / max)) + "%" })),
            h("span", { class: "sd-o-funnel-val" }, fmt(x.value) + " ", h("span", { class: "sd-muted sd-o-small", text: rate })));
        })));
    }
    function compareView(cd) {
      var rows = [["Leads", "leads"], ["Reached", "reached"], ["Email reply %", "email"], ["Invite accept %", "invite"], ["LI message reply %", "message"], ["Call connect %", "call"], ["Meetings", "meetings"], ["New jobs", "jobs"], ["Deals", "deals"], ["New clients", "clients"]];
      return h("section", { class: "sd-card sd-o-pad sd-o-stack-s sd-o-accent-border", "aria-label": "Compare campaigns" }, head("Compare", cd.period.label),
        table([""].concat(cd.campaigns.map(function (c) { return c.name; })), rows.map(function (r) {
          return { cells: [r[0]].concat(cd.campaigns.map(function (c) { var v = c[r[1]]; return v && typeof v === "object" ? rateText(v) : fmt(v); })) };
        }), { caption: "Campaigns side by side" }));
    }
    function renderBody() {
      clear(body);
      if (st.error) body.appendChild(notice("error", st.error));
      if (st.loading && !st.data) { body.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Reading lemlist data…")); return; }
      if (!st.data) return;
      var d = st.data.dashboard;
      if (!st.data.campaigns.length) { body.appendChild(notice("warn", "No running lemlist campaigns yet. They appear after the next sync (every 15 minutes).")); return; }
      var plabel = d.period.p === "today" ? "Today" : "Last " + d.period.label;
      if (st.compare && st.compareData) body.appendChild(compareView(st.compareData));
      var t = d.tiles;
      body.appendChild(h("section", { class: "sd-o-tiles", "aria-label": "Reach and results" },
        tile("Leads reached (any channel)", t.reached, "unique people", "accent"), tile("Reached by email", t.email, "delivered, not bounced", "email"),
        tile("Reached on LinkedIn", t.linkedin, "invite or message", "invite"),
        tile("Reached by phone", t.phone, "real conversations, of " + fmt(t.calls.value) + (t.calls.value === 1 ? " call" : " calls"), "call"),
        tile("Meetings", t.meetings, "from all channels", "meet"), tile("New jobs", t.jobs, "roles opened in Atlas", "win"),
        tile("Deals", t.deals, "Atlas opportunities won", "win"), tile("New clients", t.clients, "first placement or contract", "int")));
      body.appendChild(h("section", { class: "sd-o-stack-s", "aria-label": "Channels" }, head("By channel", plabel + " · each channel counted separately", 13, true),
        h("div", { class: "sd-o-channels" }, CHANNELS.map(function (def) { return channelCard(def, d.channels[def.k]); }))));
      body.appendChild(h("div", { class: "sd-o-split" },
        h("section", { class: "sd-card sd-o-pad sd-o-stack-s sd-o-main-col", "aria-label": "Results by channel" },
          head("From reach to business", d.attribution === "all_touches" ? "Credited to every channel that reached the lead" : "Credited to the channel that got the first positive response"),
          table(["Channel", "Reached", "Responded", "Meetings", "New jobs", "Deals", "New clients"], d.business.map(function (r) {
            return { total: r.channel === "Total", cells: [h("span", { class: "sd-o-dotlabel" }, dot("sd-sq sd-c-" + (BIZ_COLOR[r.channel] || "accent")), r.channel), fmt(r.reached), fmt(r.responded), fmt(r.meeting), fmt(r.job), fmt(r.deal), fmt(r.client)] };
          }), { caption: "From reach to business" }),
          h("span", { class: "sd-muted sd-o-small", text: "Meetings from lemlist and the reply-outcome buttons. New jobs, deals and clients from Atlas (roles, opportunities, placements), matched to the lead's company." })),
        needsCard(d.needs)));
      body.appendChild(funnelCard(d.funnel, plabel));
      var running = {};
      st.data.campaigns.forEach(function (c) { running[c.id] = c.running; });
      body.appendChild(h("section", { class: "sd-card sd-o-pad sd-o-stack-s", "aria-label": "Campaigns" },
        head("Running campaigns"),
        table(["Campaign", "Status", "Leads", "Email reply", "Invite accept", "LI message reply", "Call connect", "Meetings"], d.campaigns.map(function (r) {
          var tot = r.id === "total";
          return { total: tot, cells: [r.name, tot ? "" : pill(running[r.id] === false ? "Stopped" : "Running", "sd-pill-fill " + (running[r.id] === false ? "sd-c-fin" : "sd-c-int")),
            r.leads === null ? "" : fmt(r.leads), rateText(r.email), rateText(r.invite), rateText(r.message), rateText(r.call), h("span", { class: "sd-o-num-strong", text: fmt(r.meetings) })] };
        }), { caption: "Running campaigns", left: 2, wide: true }),
        h("span", { class: "sd-muted sd-o-small", text: "Each cell: rate (responses / actions). Email reply = replies ÷ delivered · Invite accept = accepted ÷ sent · LI message reply = replies ÷ messages sent · Call connect = conversations ÷ calls made." })));
    }

    // ---------------------------------------------------------- 7. live lead board
    function chips(c) {
      return h("span", { class: "sd-o-chips", role: "list", "aria-label": "Channels" }, CHANNELS.map(function (def) {
        var v = c[def.k] || "";
        var state = RESPONDED[v] ? "sd-chip-on" : NOT_YET[v] ? "sd-chip-off" : "sd-chip-done";
        if (v === "bounced" || v === "negative") state += " sd-chip-bad";
        return h("span", { role: "listitem", class: "sd-chip sd-c-" + def.k + " " + state, text: def.chip + ": " + (v || "not sent") });
      }));
    }
    function statusPill(s) { return pill(OUTREACH_STATUS_LABEL[s] || s, "sd-pill-fill sd-st-" + statusSlug(s)); }
    function select(label, value, options, onchange) {
      var s = h("select", { class: "sd-input sd-select-pill", "aria-label": label });
      options.forEach(function (o) { var op = h("option", { value: o[0], text: o[1] }); if (o[0] === value) op.selected = true; s.appendChild(op); });
      s.addEventListener("change", function () { onchange(s.value); });
      return s;
    }
    function renderBoard() {
      clear(boardBox);
      var b = st.board, d = b.data, f = b.f;
      if (!st.data || !st.data.campaigns.length) { boardBox.classList.add("sd-hidden"); return; }
      boardBox.classList.remove("sd-hidden");
      var setF = function (k, v) { f[k] = v; b.page = 1; loadBoard(); };
      var all = d ? Object.keys(d.byStatus).reduce(function (s, k) { return s + d.byStatus[k]; }, 0) : 0;
      boardBox.appendChild(h("div", { class: "sd-o-board-head" },
        h("h2", { class: "sd-o-h2" }, "Live lead board ", h("span", { class: "sd-muted sd-o-h2-sub", text: d ? "· " + fmt(d.total) + " of " + fmt(all) + " running leads" : "" })),
        h("div", { class: "sd-o-group", role: "group", "aria-label": "View" },
          btn("Table", b.view === "table", function () { b.view = "table"; renderBoard(); }),
          btn("Board by stage", b.view === "board", function () { b.view = "board"; renderBoard(); }))));
      var search = h("input", { class: "sd-input sd-o-search", type: "search", placeholder: "Search name or company", value: f.q, "aria-label": "Search leads" });
      var tmr = null;
      search.addEventListener("input", function () { clearTimeout(tmr); tmr = setTimeout(function () { setF("q", search.value); }, 300); });
      var allChip = btn("All ", !f.status, function () { setF("status", ""); });
      allChip.setAttribute("aria-label", "All statuses");
      allChip.appendChild(h("span", { class: "sd-count", text: fmt(all) }));
      var statusChips = [allChip];
      if (d) Object.keys(d.byStatus).forEach(function (s) {
        if (!d.byStatus[s] && f.status !== s) return;
        var c = btn(s + " ", f.status === s, function () { setF("status", f.status === s ? "" : s); });
        c.appendChild(h("span", { class: "sd-count", text: fmt(d.byStatus[s]) }));
        statusChips.push(c);
      });
      var extra = ["campaign", "channel", "track", "group"].filter(function (k) { return f[k]; }).length + (f.needs ? 1 : 0);
      var more = h("button", { type: "button", class: "sd-btn" + (b.more || extra ? " sd-btn-on" : ""), "aria-expanded": b.more ? "true" : "false",
        onclick: function () { b.more = !b.more; renderBoard(); }, text: "More filters" + (extra ? " (" + extra + ")" : "") + " ▾" });
      boardBox.appendChild(h("div", { class: "sd-o-wrap" }, search, statusChips, more));
      var camps = st.data.campaigns.filter(function (c) { return st.data.selection.ids.indexOf(c.id) >= 0; });
      var needs = h("input", { type: "checkbox", class: "sd-check", checked: f.needs });
      needs.addEventListener("change", function () { setF("needs", needs.checked); });
      if (b.more) boardBox.appendChild(h("div", { class: "sd-card sd-o-filters sd-o-wrap", role: "group", "aria-label": "More filters" },
        select("Campaign", f.campaign, [["", "All selected campaigns"]].concat(camps.map(function (c) { return [c.id, c.name]; })), function (v) { setF("campaign", v); }),
        select("Channel state", f.channel, [["", "Any channel state"], ["email:replied", "Email replied"], ["email:bounced", "Email bounced"], ["email:sent", "Email sent, no reply"],
          ["invite:accepted", "Invite accepted"], ["invite:pending", "Invite pending"], ["message:replied", "LinkedIn replied"], ["message:sent", "LinkedIn sent, no reply"],
          ["call:positive", "Call positive"], ["call:answered", "Call answered"], ["call:no answer", "Call no answer"], ["call:not called", "Not called yet"]], function (v) { setF("channel", v); }),
        select("IT or HR", f.track, [["", "IT and HR"], ["IT", "IT signals"], ["HR", "HR signals"]], function (v) { setF("track", v); }),
        select("Role group", f.group, [["", "All role groups"]].concat((d ? d.roleGroups : []).map(function (g) { return [g, g]; })), function (v) { setF("group", v); }),
        h("label", { class: "sd-o-checkrow sd-pill-box" }, needs, "Needs action only"),
        extra ? btn("Clear filters", null, function () { ["campaign", "channel", "track", "group"].forEach(function (k) { f[k] = ""; }); f.needs = false; b.page = 1; loadBoard(); }) : null));
      if (b.loading && !d) { boardBox.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Loading leads…")); return; }
      if (!d) return;
      if (b.view === "board") {
        var cols = d.board.filter(function (c) { return c.count; });
        boardBox.appendChild(h("div", { class: "sd-o-scroll" }, h("div", { class: "sd-o-board" }, cols.map(function (col) {
          return h("div", { class: "sd-o-board-col" },
            h("div", { class: "sd-o-between" }, pill(col.status, "sd-pill-fill sd-st-" + statusSlug(col.status)), h("span", { class: "sd-o-board-count", text: fmt(col.count) })),
            col.cards.map(function (c) {
              return h("button", { type: "button", class: "sd-o-card-btn", onclick: function () { openLead(c.id); } },
                h("span", { class: "sd-o-strong", text: c.name }), h("span", { class: "sd-muted sd-o-small", text: [c.company, c.track].filter(Boolean).join(" · ") }),
                h("span", { class: "sd-o-small", text: c.level }), c.last ? h("span", { class: "sd-muted sd-o-xsmall", text: c.last + " · " + when(c.at) }) : null);
            }),
            col.count > col.cards.length ? h("span", { class: "sd-muted sd-o-xsmall", text: "+" + (col.count - col.cards.length) + " more (use the table)" }) : null);
        }))));
        return;
      }
      if (!d.rows.length) { boardBox.appendChild(h("p", { class: "sd-muted", text: "No leads match these filters." })); return; }
      boardBox.appendChild(h("div", { class: "sd-o-scroll sd-o-framed" }, h("div", { class: "sd-o-rows" },
        h("div", { class: "sd-row sd-row-head", "aria-hidden": "true" }, ["Lead", "Company · job signal", "Campaign", "Level", "Channels", "Last activity", "Status"].map(function (x) { return h("span", { text: x }); })),
        d.rows.map(function (r) {
          var l = r.level;
          return h("button", { type: "button", class: "sd-lead", "aria-label": "Open timeline for " + r.name, onclick: function () { openLead(r.id); } },
            h("span", { class: "sd-row" },
              h("span", { class: "sd-o-cell" }, h("span", { class: "sd-o-strong", text: r.name }), h("span", { class: "sd-muted sd-o-small", text: r.title || "" })),
              h("span", { class: "sd-o-cell" }, h("span", { class: "sd-o-text", text: r.company }),
                h("span", { class: "sd-o-signal", text: r.jobTitle ? (r.track || "IT") + " · " + r.jobTitle : "no approved signal" })),
              h("span", { class: "sd-o-small", text: r.campaign }),
              h("span", { class: "sd-o-cell sd-o-cell-gap" }, h("span", { class: "sd-o-strong", text: l.label }),
                h("span", { class: "sd-o-progress", "aria-hidden": "true" }, h("span", { width: (l.total ? Math.round(100 * l.n / l.total) : 0) + "%" }))),
              chips(r.channels),
              h("span", { class: "sd-o-cell" }, h("span", { class: "sd-o-text", text: r.lastActivity ? r.lastActivity.label : "—" }), h("span", { class: "sd-muted sd-o-small", text: r.lastActivity ? when(r.lastActivity.at) : "" })),
              h("span", { class: "sd-o-cell" }, statusPill(r.status), r.needsAction ? h("span", { class: "sd-o-needs", text: "needs action" }) : null)));
        }))));
      boardBox.appendChild(h("span", { class: "sd-muted sd-o-small", text: "Channel chips: filled = responded (replied, accepted, call answered) · outlined = done, no response yet · faded = not reached on that channel yet." }));
      if (d.pages > 1) boardBox.appendChild(h("div", { class: "sd-o-between" },
        h("button", { type: "button", class: "sd-btn", disabled: d.page <= 1, onclick: function () { b.page = d.page - 1; loadBoard(); }, text: "← Previous" }),
        h("span", { class: "sd-muted sd-o-small", text: "Page " + d.page + " of " + d.pages }),
        h("button", { type: "button", class: "sd-btn", disabled: d.page >= d.pages, onclick: function () { b.page = d.page + 1; loadBoard(); }, text: "Next →" })));
    }

    // ---------------------------------------------------------- lead timeline panel (below the board, as in the mockup)
    var TL = { signal: "sd-f-0", approval: "sd-f-2", pushed: "sd-f-3", email: "sd-c-email", invite: "sd-c-invite", message: "sd-c-message", call: "sd-c-call", meeting: "sd-c-meet", other: "sd-c-muted" };
    // repeated events in a row (e.g. 30 "Email opened") become one line "Email opened ×30"
    function collapseTimeline(list) {
      var out = [];
      list.forEach(function (e) {
        var prev = out[out.length - 1];
        if (prev && prev.label === e.label && prev.detail === e.detail && prev.kind === e.kind) { prev.n++; prev.last = e.at; }
        else out.push({ at: e.at, last: e.at, label: e.label, detail: e.detail, kind: e.kind, n: 1 });
      });
      return out;
    }
    function renderPanel(scroll) {
      clear(panel);
      if (!st.lead) return;
      var l = st.lead;
      var close = function () { st.lead = null; renderPanel(false); };
      var box = h("section", { class: "sd-card sd-o-tl", "aria-label": "Lead timeline", tabindex: "-1" });
      var links = [];
      if (l.timeline) {
        var li = safeHref(l.linkedin), lem = safeHref(l.lemlistUrl), job = safeHref(l.signal && l.signal.jobUrl);
        if (li) links.push(h("a", { href: li, target: "_blank", rel: "noopener noreferrer", class: "sd-btn sd-btn-link", text: "LinkedIn" }));
        if (lem) links.push(h("a", { href: lem, target: "_blank", rel: "noopener noreferrer", class: "sd-btn sd-btn-link", text: "Open in lemlist" }));
      }
      var sigLine = l.timeline ? (l.signal.jobTitle ? "From " + (l.signal.track || "IT") + " signal: " + l.signal.jobTitle : "No approved signal linked")
        + " · Atlas: " + (l.atlas ? (l.atlas.matching !== null ? fmt(l.atlas.matching) + " matching titles" : fmt(l.atlas.pool) + " in pool") : "no pool") : "";
      box.appendChild(h("div", { class: "sd-o-tl-head" },
        h("div", { class: "sd-o-stack-xxs sd-o-gap4" }, h("h2", { class: "sd-o-h2 sd-o-h2-lg", text: l.name || "Lead" }),
          h("span", { class: "sd-muted sd-o-text", text: [l.title, l.company].filter(Boolean).join(" · ") }),
          l.timeline ? h("span", { class: "sd-o-signal sd-o-signal-lg", text: sigLine }) : null),
        h("div", { class: "sd-o-wrap" }, links, btn("Close", null, close))));
      if (st.leadLoading) box.appendChild(h("p", { class: "sd-o-loading" }, h("span", { class: "sd-spinner" }), " Loading…"));
      if (l.error) box.appendChild(notice("error", l.error));
      if (l.timeline) {
        box.appendChild(h("div", { class: "sd-o-tl-body" },
          h("ol", { class: "sd-o-timeline" }, collapseTimeline(l.timeline).map(function (e) {
            return h("li", null, h("span", { class: "sd-muted sd-o-small", text: when(e.at) + (e.n > 1 && when(e.last) !== when(e.at) ? " – " + when(e.last) : "") }), dot("sd-tl-dot " + (TL[e.kind] || TL.other)),
              h("span", { class: "sd-o-text", text: e.label + (e.n > 1 ? " ×" + e.n : "") + (e.detail ? " · " + e.detail : "") }));
          })),
          h("div", { class: "sd-o-tl-side" }, h("span", { class: "sd-o-strong", text: "Outcome" }),
            h("div", { class: "sd-o-wrap" }, l.outcomes.map(function (o) {
              var on = !!(l.outcome && l.outcome.outcome === o);
              var b2 = btn(o, on, function () { setOutcome(on ? null : o); });
              if (on) b2.title = "Set by " + l.outcome.by_user + " " + ago(l.outcome.at) + ". Click again to clear.";
              return b2;
            })),
            h("span", { class: "sd-muted sd-o-small", text: "Saved in Signal Desk; counts in \"From reach to business\". New job, deal and client are confirmed from Atlas when they exist there." }))));
      }
      panel.appendChild(box);
      if (scroll) { box.scrollIntoView({ behavior: "smooth", block: "start" }); box.focus({ preventScroll: true }); }
    }

    document.addEventListener("keydown", function (ev) {
      if (ev.key !== "Escape") return;
      if (st.picker) { st.picker = false; st.draft = null; renderTop(); } else if (st.lead) { st.lead = null; renderPanel(false); }
    });
    renderTop(); renderBody();
    load();
    setInterval(function () {
      var a = document.activeElement;
      var typing = a && app.contains(a) && (a.tagName === "INPUT" || a.tagName === "SELECT" || a.tagName === "TEXTAREA");
      if (!document.hidden && !st.picker && !typing) load(true);
    }, 60000);
  }

  // ================================================================ BD › Trigger signals (pre-hiring triggers, "Trigger signals" tab)
  // Cards newest first; filters by type, status, relevance and company. Verify / Reject (reason) / decision maker LinkedIn /
  // Approve (lemlist only when Settings has a campaign for the trigger type and LEMLIST_WRITES is on). Text via textContent only.
  var TRIGGER_FORMAT = [
    "One JSON list, one object per trigger (snake_case; camelCase also works):",
    "  company           required",
    "  trigger_type      required, one of the 12 types (see the Type filter)",
    "  summary           required, one line",
    "  source_url        required, the article / post / filing",
    "  relevance         required: High, Medium or Low",
    "  confidence        required: High or Low",
    "  domain, source_date (yyyy-mm-dd), lag_weeks (e.g. \"4-12\"), act_by (yyyy-mm-dd)",
    "  dm_name, dm_title, dm_linkedin (linkedin.com/in/…), opener, notes, date_found (default today)",
    "No act_by: source date (or today) + the first lag number in weeks (4 weeks without a lag).",
    "Duplicates (same company + trigger type + source URL) are skipped. Status is always New.",
    "",
    JSON.stringify([{ company: "Example NV", domain: "example.com", trigger_type: "New tech leader", summary: "Appointed a new CIO from a fintech scale-up.",
      source_url: "https://news.example.com/example-new-cio", source_date: "2026-12-10", lag_weeks: "4-12", relevance: "High", confidence: "High",
      dm_name: "Alex Example", dm_title: "CIO", dm_linkedin: "https://www.linkedin.com/in/alex-example", opener: "Congratulations on the new CIO role…" }], null, 1)
  ].join("\n");

  function setTriggerCount(c) {
    [["triggers", c.new, " new trigger"], ["vtriggers", c.waiting, " verified trigger"]].forEach(function (x) {
      var el = document.querySelector('.sd-sub-count[data-count="' + x[0] + '"]');
      var n = x[1] || 0;
      if (el) { el.textContent = n > 0 ? String(n) : ""; el.title = n > 0 ? n + x[2] + (n === 1 ? "" : "s") + (x[0] === "vtriggers" ? " waiting for a decision maker" : "") : ""; }
    });
  }
  function refreshTriggerCount() {
    if (!document.querySelector('.sd-sub-count[data-count="triggers"]') || page === "triggers" || page === "vtriggers") return;
    api("/api/triggers/count").then(setTriggerCount, function () { /* the badge is a convenience */ });
  }

  // mode "new": BD › Trigger signals (Status New; rejected behind "Show rejected"; + Add sweep results).
  // mode "verified": BD › Verified triggers (Verified / Approved; decision maker L-N; Approve; Back to New; Settings).
  function triggersPage(mode) {
    var V = mode === "verified";
    var st = { v: null, loading: true, error: null, busy: null, notice: null, type: "", stage: "pending", showRejected: false, rel: "", q: "", open: {}, msg: {}, importRes: null };
    var header = h("section", { class: "space-y-3 rounded-2xl border border-line bg-card/80 p-3" });
    var msgs = h("div", { class: "space-y-2" });
    var tools = h("div", { class: "space-y-2" });
    var list = h("ul", { class: "space-y-3" });
    clear(app);
    app.appendChild(h("div", { class: "space-y-4" }, header, msgs, tools, list));

    function load() {
      st.loading = true; st.error = null; renderMsgs();
      return api("/api/triggers", { onBusy: function (n) { st.busy = busyText(n); renderMsgs(); } })
        .then(function (v) { st.v = v; setTriggerCount(v.stages); }, function (e) { st.error = e.message; })
        .then(function () { st.loading = false; render(); });
    }
    function campaignName(id) {
      var c = (st.v.campaigns || []).filter(function (x) { return x.id === id; })[0];
      return c ? c.name : id;
    }
    function shown() {
      var q = st.q.trim().toLowerCase();
      return (st.v ? st.v.items : []).filter(function (t) {
        if (st.type && t.type !== st.type) return false;
        if (st.rel && t.relevance !== st.rel) return false;
        if (V ? !(st.stage === "pending" ? (t.stage === "waiting" || t.stage === "ready") : st.stage === "all" ? (t.stage === "waiting" || t.stage === "ready" || t.stage === "approved") : t.stage === st.stage)
          : !(t.stage === "new" || (st.showRejected && t.stage === "rejected"))) return false;
        return !q || t.company.toLowerCase().indexOf(q) >= 0 || (t.domain || "").toLowerCase().indexOf(q) >= 0;
      });
    }
    function select(label, value, options, onchange) {
      return h("label", { class: "sd-t-filter" }, h("span", { class: "text-xs text-white/60", text: label }),
        h("select", { class: fieldClass, onchange: function (e) { onchange(e.target.value); renderList(); renderHeader(); } },
          options.map(function (o) { return h("option", { value: o[0], selected: o[0] === value, text: o[1] }); })));
    }
    function renderHeader() {
      clear(header);
      var v = st.v;
      var c = v ? v.stages : {};
      var dup = v && v.duplicates ? " · " + v.duplicates + " duplicate row" + (v.duplicates === 1 ? "" : "s") + " hidden" : "";
      header.appendChild(h("div", null, h("h1", { class: "text-lg font-semibold", text: V ? "Verified triggers" : "Trigger signals" }),
        h("p", { class: "text-sm text-white/70" }, !v ? [V ? "Verified triggers: find the decision maker, then approve." : "Pre-hiring triggers (not job posts), researched weekly."]
          : V ? [h("strong", { class: "text-pink-soft", text: String(c.waiting) }), " waiting for a decision maker · ", h("strong", { class: "text-white", text: String(c.ready) }), " ready to approve · ",
            h("strong", { class: "text-ok", text: String(c.approved) }), " approved", dup]
          : [h("strong", { class: "text-pink-soft", text: String(c.new) }), " new · ", String(c.waiting + c.ready) + " verified (see Verified triggers) · " + c.rejected + " rejected", dup])));
      if (!v) return;
      var showSel = V ? select("Show", st.stage, [["pending", "Waiting + Ready to approve"], ["waiting", "Waiting for decision maker"], ["ready", "Ready to approve"], ["approved", "Approved"], ["all", "All"]], function (x) { st.stage = x; })
        : h("label", { class: "sd-t-filter sd-t-check" }, h("input", { type: "checkbox", checked: st.showRejected, onchange: function (e) { st.showRejected = e.target.checked; renderList(); } }),
          h("span", { class: "text-sm text-white/80", text: "Show rejected (" + c.rejected + ")" }));
      header.appendChild(h("div", { class: "sd-t-filters" },
        select("Trigger type", st.type, [["", "All types"]].concat(v.types.map(function (t) { return [t, t]; })), function (x) { st.type = x; }),
        select("Relevance", st.rel, [["", "All"]].concat(v.relevance.map(function (r) { return [r, r]; })), function (x) { st.rel = x; }),
        showSel));
      header.appendChild(h("input", { class: fieldClass, type: "search", placeholder: "Search company…", value: st.q, "aria-label": "Search company",
        oninput: function (e) { st.q = e.target.value; renderList(); } }));
    }
    function renderMsgs() {
      clear(msgs);
      if (st.busy) msgs.appendChild(notice("busy", st.busy));
      if (st.notice) msgs.appendChild(notice(st.notice.kind, st.notice.text, function () { st.notice = null; renderMsgs(); }));
      (st.v ? st.v.warnings : []).forEach(function (w) { msgs.appendChild(notice("warn", w)); });
      if (st.v && st.v.tab === "missing") msgs.appendChild(notice("warn", "The \"Trigger signals\" tab does not exist yet in the master workbook. The first \"Add sweep results\" creates it with its header row."));
      if (st.error) msgs.appendChild(h("div", null, notice("error", st.error), h("button", { type: "button", class: "mt-1 text-sm underline", onclick: load, text: "Retry" })));
      if (st.loading && !st.v) msgs.appendChild(h("p", { class: "flex items-center gap-2 text-sm text-white/70" }, h("span", { class: "sd-spinner" }), " Reading the master sheet…"));
    }

    // ---------------------------------------------------------- Add sweep results + Settings
    function renderTools() {
      clear(tools);
      if (!st.v) return;
      var ta = h("textarea", { class: fieldClass + " sd-t-json", rows: "8", spellcheck: "false", placeholder: "[ { \"company\": …, \"trigger_type\": …, … } ]", "aria-label": "Sweep results (JSON)" });
      var res = h("div", { class: "space-y-2" });
      var btn = h("button", { type: "button", class: "sd-btn sd-btn-on", text: "Add to the Trigger signals tab" });
      function drawRes() {
        clear(res);
        var r = st.importRes;
        if (!r) return;
        res.appendChild(notice(r.errors ? "warn" : "ok", r.message));
        var rows = r.results.filter(function (x) { return x.status !== "added"; });
        if (rows.length) res.appendChild(h("ul", { class: "sd-t-results" }, rows.map(function (x) {
          return h("li", { class: x.ok ? "text-white/70" : "text-bad", text: "#" + x.index + (x.company ? " " + x.company : "") + ": " + (x.message || x.status) });
        })));
      }
      btn.addEventListener("click", function () {
        if (!ta.value.trim()) return;
        btn.disabled = true; btn.textContent = "Adding…"; clear(res);
        api("/api/triggers/import-bulk", { method: "POST", body: { json: ta.value }, onBusy: function (n) { clear(res); if (n) res.appendChild(notice("busy", busyText(n))); } })
          .then(function (r) { st.importRes = r; if (r.added) ta.value = ""; return load(); }, function (e) { st.importRes = null; clear(res); res.appendChild(notice("error", e.message)); })
          .then(function () { btn.disabled = false; btn.textContent = "Add to the Trigger signals tab"; drawRes(); });
      });
      drawRes();
      var add = h("details", { class: "group rounded-2xl border border-line bg-card/60 p-3", open: !!st.open.add, ontoggle: function (e) { st.open.add = e.target.open; } },
        h("summary", { class: "text-sm font-medium text-pink-soft hover:text-white", text: "+ Add sweep results (JSON from the weekly Claude task)" }),
        h("div", { class: "mt-2 space-y-2" }, h("pre", { class: "sd-t-format", text: TRIGGER_FORMAT }), ta, btn, res));

      var v = st.v;
      var picks = {};
      var setMsg = h("div");
      var rows = v.types.map(function (t) {
        picks[t] = v.settings.campaigns[t] || "";
        var opts = [["", "— none: approve = status Approved —"]].concat((v.campaigns || []).map(function (c) { return [c.id, c.name]; }));
        if (picks[t] && !(v.campaigns || []).some(function (c) { return c.id === picks[t]; })) opts.push([picks[t], picks[t] + " (not running)"]);
        return h("label", { class: "sd-t-setting" }, h("span", { class: "text-sm text-white/80", text: t }),
          h("select", { class: fieldClass, disabled: !v.lemlist, onchange: function (e) { picks[t] = e.target.value; } },
            opts.map(function (o) { return h("option", { value: o[0], selected: o[0] === picks[t], text: o[1] }); })));
      });
      var save = h("button", { type: "button", class: "sd-btn sd-btn-on", disabled: !v.lemlist, text: "Save settings" });
      save.addEventListener("click", function () {
        save.disabled = true; clear(setMsg);
        api("/api/triggers/settings", { method: "POST", body: { campaigns: picks } })
          .then(function (r) { v.settings = r.settings; setMsg.appendChild(notice("ok", "Saved: " + Object.keys(r.settings.campaigns).length + " trigger type(s) with a lemlist campaign.")); },
            function (e) { setMsg.appendChild(notice("error", e.message)); })
          .then(function () { save.disabled = false; });
      });
      var settings = h("details", { class: "group rounded-2xl border border-line bg-card/60 p-3", open: !!st.open.settings, ontoggle: function (e) { st.open.settings = e.target.open; } },
        h("summary", { class: "text-sm font-medium text-white/80 hover:text-white", text: "Settings: lemlist campaign per trigger type" }),
        h("div", { class: "mt-2 space-y-2" },
          h("p", { class: "text-sm text-white/60", text: !v.lemlist ? "lemlist is not configured: approving marks the decision maker Approved, nothing is sent."
            : "Approve adds the decision maker to the campaign set for the trigger type (status In lemlist)" + (v.writesOn ? "." : ". LEMLIST_WRITES is off: preview only, nothing is sent and the status becomes Approved.") + " No campaign: status Approved."
              + ((v.campaigns || []).length ? "" : " No running lemlist campaigns are synced yet (the lemlist sync runs every 15 minutes).") }),
          h("div", { class: "sd-t-settings" }, rows), save, setMsg));
      tools.appendChild(V ? settings : add);
    }

    // ---------------------------------------------------------- one trigger
    function post(t, route, body, box) {
      clear(box);
      return api("/api/triggers/" + route, { method: "POST", body: Object.assign({ row: t.row, key: t.key }, body),
        onBusy: function (n) { clear(box); if (n) box.appendChild(notice("busy", busyText(n))); } })
        .then(function (r) {
          st.msg[t.key] = r.message ? { kind: r.trigger === "In lemlist" ? "ok" : "warn", text: r.message } : null;
          var moved = { Verified: V ? null : "Moved to Verified triggers", New: V ? "Moved back to Trigger signals" : null, Rejected: "Rejected: hidden (\"Show rejected\" on Trigger signals)" }[r.trigger];
          if (moved && r.status === "saved") st.notice = { kind: "ok", text: t.company + " · " + t.type + ": " + moved + "." };
          return load();
        }, function (e) {
          clear(box);
          box.appendChild(notice("error", e.message));
          if (e.code === "ROW_CHANGED") box.appendChild(h("button", { type: "button", class: "sd-btn-secondary mt-1", onclick: load, text: "Refresh" }));
          throw e;
        });
    }
    function copyText(text, btn) {
      var done = function () { btn.textContent = "Copied ✓"; setTimeout(function () { btn.textContent = "Copy"; }, 1500); };
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () { btn.textContent = "Copy failed"; });
      else btn.textContent = "Select and copy";
    }
    function card(t) {
      var box = h("div", { class: "space-y-2" });
      var approved = t.status === "Approved" || t.status === "In lemlist";
      var src = safeHref(t.sourceUrl);
      var host = "";
      try { host = src ? new URL(src).hostname.replace(/^www\./, "") : ""; } catch (e) { host = ""; }
      var li = safeHref(t.dmLinkedin);
      var campaign = st.v.settings.campaigns[t.type];

      var acts = h("div", { class: "flex flex-wrap items-center gap-2" });
      function act(label, cls, fn) {
        var b = h("button", { type: "button", class: cls, text: label });
        b.addEventListener("click", function () { b.disabled = true; fn().then(null, function () { b.disabled = false; }); });
        return b;
      }
      if (!V && (t.status === "New" || t.status === "Rejected")) acts.appendChild(act(t.status === "Rejected" ? "Verify (re-open)" : "✓ Verify", "sd-btn sd-btn-on", function () { return post(t, "review", { action: "verify" }, box); }));
      if (V && t.status === "Verified") {
        if (t.dmLinkedin) acts.appendChild(act("✓ Approve decision maker", "sd-btn-approve", function () {
          var push = campaign && st.v.lemlist && st.v.writesOn;
          var text = push ? "Add " + (t.dmName || "this decision maker") + " to the lemlist campaign \"" + campaignName(campaign) + "\" (set for " + t.type + ")? lemlist starts that campaign's sequence for them."
            : "Mark " + (t.dmName || "this decision maker") + " Approved? Nothing is sent: " + (!campaign ? "no lemlist campaign is set for " + t.type + " in Settings." : !st.v.lemlist ? "lemlist is not configured." : "LEMLIST_WRITES is off (preview mode).");
          return confirmDialog("Approve decision maker", text, push ? "Approve and add to lemlist" : "Approve").then(function (ok) {
            if (!ok) return Promise.reject(new Error("cancelled"));
            return post(t, "approve", { confirm: true }, box);
          });
        }));
        else acts.appendChild(h("span", { class: "text-xs text-white/50", text: "Approve appears once the decision maker LinkedIn is saved." }));
        acts.appendChild(act("↩ Back to New", "sd-btn-secondary", function () { return post(t, "review", { action: "unverify" }, box); }));
      }
      if ((!V && t.status === "New") || (V && t.status === "Verified")) {
        var reason = h("input", { class: fieldClass, type: "text", maxlength: "300", placeholder: "Reason (goes to Notes)", "aria-label": "Reject reason for " + t.company });
        var rej = h("button", { type: "button", class: "sd-btn", text: "Reject" });
        rej.addEventListener("click", function () {
          if (!reason.value.trim()) { reason.focus(); clear(box); box.appendChild(notice("error", "Give a reason for the reject.")); return; }
          rej.disabled = true;
          post(t, "review", { action: "reject", reason: reason.value.trim() }, box).then(null, function () { rej.disabled = false; });
        });
        acts.appendChild(h("details", { class: "sd-t-reject" }, h("summary", { class: "sd-btn-secondary", text: "Reject…" }), h("div", { class: "mt-2 flex gap-2" }, reason, rej)));
      }

      // Decision maker: read-only on Trigger signals; name / title / LinkedIn + Save (L-N) on Verified triggers
      var dmEdit = null;
      if (V && t.status === "Verified") {
        var nameIn = h("input", { class: fieldClass, type: "text", maxlength: "120", value: t.dmName, placeholder: "Name", "aria-label": "Decision maker name for " + t.company });
        var titleIn = h("input", { class: fieldClass, type: "text", maxlength: "200", value: t.dmTitle, placeholder: "Title", "aria-label": "Decision maker title for " + t.company });
        var liIn = h("input", { class: fieldClass, type: "url", inputmode: "url", autocapitalize: "off", spellcheck: "false", value: t.dmLinkedin, placeholder: "https://www.linkedin.com/in/…",
          "aria-label": "Decision maker LinkedIn for " + t.company });
        var dmBtn = h("button", { type: "button", class: "sd-btn sd-btn-on shrink-0", text: "Save" });
        dmBtn.addEventListener("click", function () {
          var raw = liIn.value.trim();
          var r = raw ? normaliseLinkedIn(raw) : { ok: true, url: "" };
          if (!r.ok || (raw && r.url.indexOf("/in/") < 0)) { clear(box); box.appendChild(notice("error", r.ok ? "Use a linkedin.com/in/… profile link." : r.error)); return; }
          if (!raw && t.dmLinkedin && !window.confirm("Clear the decision maker LinkedIn (column N) for " + t.company + "?")) return;
          dmBtn.disabled = true;
          post(t, "decision-maker", { name: nameIn.value.trim(), title: titleIn.value.trim(), link: r.url }, box).then(null, function () { dmBtn.disabled = false; });
        });
        dmEdit = h("div", { class: "sd-t-dmform" }, nameIn, titleIn, liIn, dmBtn);
      }

      var copyBtn = h("button", { type: "button", class: "sd-btn-secondary sd-t-copy", text: "Copy" });
      copyBtn.addEventListener("click", function () { copyText(t.opener, copyBtn); });
      var statusTone = t.status === "New" ? "pink" : approved ? "ok" : "";
      var m = st.msg[t.key];
      return h("li", { class: "sd-t-card" + (t.status === "Rejected" ? " sd-t-rejected" : "") },
        h("div", { class: "flex flex-wrap items-start justify-between gap-2" },
          h("div", { class: "min-w-0" },
            h("h3", { class: "font-semibold leading-snug" }, t.company, t.domain ? h("span", { class: "sd-t-domain", text: t.domain }) : null),
            h("div", { class: "mt-1 flex flex-wrap items-center gap-1.5" },
              h("span", { class: "sd-t-type", text: t.type }),
              t.hot ? h("span", { class: "sd-t-hot", title: "Hiring signal for this company found on " + t.hot + " (last 14 days)", text: "🔥 Hot" }) : null,
              t.relevance ? chip("Relevance " + t.relevance, t.relevance === "High" ? "pink" : "") : null,
              t.confidence ? chip("Confidence " + t.confidence) : null)),
          chip(t.status, statusTone)),
        h("p", { class: "mt-2 text-sm text-white/90", text: t.summary }),
        h("p", { class: "mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-white/60" },
          src ? h("a", { href: src, target: "_blank", rel: "noopener noreferrer", class: "text-pink-soft hover:underline", text: "Source: " + (host || "link") + " ↗" }) : h("span", { text: "No source link" }),
          t.sourceDate ? h("span", { text: "Source date " + t.sourceDate }) : null,
          t.lag ? h("span", { text: "Lag " + t.lag + " weeks" }) : null,
          t.actBy ? h("span", { class: t.actSoon ? "sd-t-due" : "", text: "Act by " + t.actBy + (t.overdue ? " (past)" : t.actSoon ? " (within 7 days)" : "") }) : null),
        h("div", { class: "sd-t-dm" },
          h("p", { class: "text-sm" }, h("span", { class: "text-white/50", text: "Decision maker: " }),
            t.dmName || t.dmTitle ? h("span", { class: "text-white/90", text: [t.dmName, t.dmTitle].filter(Boolean).join(", ") }) : h("span", { class: "text-white/50", text: "not found yet" }),
            li ? h("a", { href: li, target: "_blank", rel: "noopener noreferrer", class: "sd-t-li text-pink-soft hover:underline", text: "LinkedIn ↗" }) : null),
          dmEdit),
        t.opener ? h("div", { class: "sd-t-opener" }, h("p", { class: "min-w-0 flex-1 whitespace-pre-line text-sm text-white/85", text: t.opener }), copyBtn) : null,
        t.notes ? h("p", { class: "mt-2 whitespace-pre-line text-xs text-white/60", text: "Notes: " + t.notes }) : null,
        m ? h("div", { class: "mt-2" }, notice(m.kind, m.text, function () { st.msg[t.key] = null; renderList(); })) : null,
        acts.childNodes.length ? h("div", { class: "mt-3" }, acts) : null,
        box,
        h("p", { class: "mt-2 text-xs text-white/40", text: "Found " + t.dateFound + " · row " + t.row + (t.reviewedBy ? " · " + t.status + " by " + t.reviewedBy + (t.reviewedAt ? " " + t.reviewedAt : "") : "") }));
    }
    function renderList() {
      clear(list);
      if (!st.v) return;
      var items = shown();
      if (!items.length) { list.appendChild(h("li", { class: "rounded-2xl border border-line bg-card/60 p-4 text-sm text-white/60",
        text: !st.v.items.length ? "No triggers yet." : V ? "No verified triggers match these filters." : "No new triggers match these filters. Verified ones are on Verified triggers." })); return; }
      items.forEach(function (t) { list.appendChild(card(t)); });
    }
    function render() { renderHeader(); renderMsgs(); renderTools(); renderList(); }
    render();
    load();
  }

  if (page === "signals") signalsPage();
  else if (page === "verified") verifiedPage();
  else if (page === "hr") verifiedPage(HR_CFG);
  else if (page === "triggers") triggersPage("new");
  else if (page === "vtriggers") triggersPage("verified");
  else if (page === "dashboard") outreachPage();
  else if (page === "calls" || page === "manual" || page === "inbox") callsPage(page);
  else if (page === "searches") sourcingSearchesPage();
  else if (page === "newsearch") sourcingNewPage();
  else if (page === "search") sourcingSearchPage();
  else if (page === "research") sourcingResearchPage();
  else if (page === "sourcingsettings") sourcingSettingsPage();
  if (page !== "calls" && page !== "manual" && page !== "inbox") refreshInboxBadge();
  refreshTriggerCount(); // BD sub-tab: New trigger signals
  (function () { // phone: the top tabs scroll sideways inside the bar; bring the active one into view (the page itself does not move)
    var nav = document.querySelector(".sd-top-nav"), on = nav && nav.querySelector(".sd-top-tab-on");
    if (nav && on && nav.scrollWidth > nav.clientWidth) { var r = on.getBoundingClientRect(), n = nav.getBoundingClientRect(); nav.scrollLeft += r.left - n.left - (nav.clientWidth - r.width) / 2; }
  })();
  liveStatus();
  setInterval(function () { liveStatus(); }, 10000);
})();
