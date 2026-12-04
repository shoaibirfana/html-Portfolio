#!/usr/bin/env python3
"""Builds subdomain/app.html from prototype.html: adds ids/hooks and the live API layer (live.js)."""
import pathlib, re, sys

root = pathlib.Path(__file__).parent
src = (root / 'prototype.html').read_text()
live = (root / 'live.js').read_text()

def sub(old, new, count=1):
    global src
    n = src.count(old)
    if n != count:
        sys.exit(f'expected {count} match(es), found {n}: {old[:80]!r}')
    src = src.replace(old, new)

# ---- header: sign-in button instead of static avatar
sub('<div class="avatar" aria-label="Your account">YS</div>',
    '<button class="btn small" id="authBtn" type="button">Sign in</button>')

# ---- dashboard hooks
sub('<div class="view-head"><div><h1>Welcome back</h1><p>Your connected Amazon account at a glance, with fixes ranked by how much money each one is worth.</p></div><span class="sample">Sample data</span></div>\n    <div class="grid g4">',
    '<div class="view-head"><div><h1 id="dashTitle">Welcome</h1><p>Your connected Amazon account at a glance, with fixes ranked by how much money each one is worth.</p></div><span class="sample" id="dashSample">Sample data</span></div>\n    <div class="grid g4" id="dashKpis">')
sub('<div class="panel-head"><div><h2>Top fixes this week</h2><p>Approve a fix and Ecomify AI applies it in Amazon for you.</p></div><a class="btn small" href="#ppc">Open PPC audit</a></div>\n        <ul class="list">',
    '<div class="panel-head"><div><h2>Top fixes this week</h2><p>From your latest PPC audit. Upload reports in PPC Audit to refresh.</p></div><a class="btn small" href="#ppc">Open PPC audit</a></div>\n        <ul class="list" id="dashFixes">')

# ---- listing hooks
sub('<div class="view-head"><div><h1>Listing Audit</h1><p>Give us an ASIN or an Amazon link. Add your main keyword or a Seller Central report for a deeper audit.</p></div><span class="sample">Sample data</span></div>',
    '<div class="view-head"><div><h1>Listing Audit</h1><p>Give us an ASIN or an Amazon link, or paste your title and bullets. Add your main keyword for a sharper audit.</p></div><span class="sample" id="lSample">Sample data</span></div>')
sub('<div class="field"><label for="mainkw">Main keyword (optional)</label><input class="input" id="mainkw" value="garlic press"></div>\n      </div>',
    '<div class="field"><label for="mainkw">Main keyword (optional)</label><input class="input" id="mainkw" value="garlic press"></div>\n      </div>\n      <details class="fgroup"><summary>Or paste the listing text yourself</summary>\n        <div style="padding:0 14px 14px" class="stack">\n          <div class="field"><label for="ltitle">Title</label><input class="input" id="ltitle" placeholder="Paste your title"></div>\n          <div class="field"><label for="lbullets">Bullets (one per line)</label><textarea class="input" id="lbullets" rows="4" placeholder="One bullet per line"></textarea></div>\n          <div class="row"><div class="field"><label for="limages">Number of images</label><input class="input num" id="limages" type="number" min="0" max="20" placeholder="7"></div></div>\n        </div>\n      </details>')
sub('<span class="muted small">Stainless Steel Garlic Press, Rust Proof</span>\n            <span class="small">4.2★ · <b class="num">318</b> reviews · <b>5</b> images · conversion <b>9.8%</b></span>',
    '<span class="muted small" id="lmeta1">Stainless Steel Garlic Press, Rust Proof</span>\n            <span class="small" id="lmeta2">4.2★ · <b class="num">318</b> reviews · <b>5</b> images · conversion <b>9.8%</b></span>')
sub('<div class="panel-head"><h2>Fixes, most important first</h2><span class="pill bad">3 high</span></div>',
    '<div class="panel-head"><h2>Fixes, most important first</h2><span class="pill bad" id="lHighPill">3 high</span></div>')

# ---- PPC hooks
sub('<span class="sample">Sample reports</span></div>\n    <div class="grid g2">\n      <div class="drop loaded">',
    '<span class="sample" id="ppcSample">Sample reports</span></div>\n    <div class="grid g2">\n      <div class="drop loaded">')
src = re.sub(r'(<div class="panel" data-apane="place" hidden>\s*<h2>Placement performance</h2>\s*<div class="table-wrap"><table><thead>.*?</thead><tbody)>',
             r'\1 id="placeBody">', src, count=1, flags=re.S)
src = re.sub(r'(<div class="panel" data-apane="struct" hidden>\s*<h2>Account structure checks</h2>\s*<ul class="list)">',
             r'\1" id="structBody">', src, count=1)
sub('<button class="btn" type="button" data-toast="Bulk file downloaded: upload it in Seller Central › Bulk Operations">Download bulk file with fixes',
    '<button class="btn" type="button" id="dlCsv">Download action list (CSV)</button><button class="btn" type="button" id="dlBulk">Download bulk file with fixes')

# ---- connect hooks
sub('<span class="pill warn">Not connected</span>\n        <button class="btn primary" type="button" data-toast="Opens Amazon Seller Central to approve access (SP-API)">Connect Seller Central</button>',
    '<span class="pill warn" id="spPill">Not connected</span>\n        <button class="btn primary" type="button" id="connectSp">Connect Seller Central</button>')
sub('<span class="pill warn">Not connected</span>\n        <button class="btn primary" type="button" data-toast="Opens Login with Amazon to approve Amazon Ads access">Connect Amazon Ads</button>',
    '<span class="pill warn" id="adsPill">Not connected</span>\n        <button class="btn primary" type="button" id="connectAds">Connect Amazon Ads</button>')


# ---- Launch 1: research tools are a preview (sample data) on the live site
banner = lambda tool, eta: f'<div class="panel" style="border-color:var(--warn);background:var(--warn-soft)"><b>Preview with sample data.</b> {tool} launches in the next release ({eta}). Everything else in the app runs on your real data today. Want a heads-up? <a href="#assistant" data-ask="Tell me when {tool.lower()} goes live">Ask the assistant</a>.</div>\n    '
sub('<div class="view-head"><div><h1>Product Research</h1><p>Find products with real demand and beatable competition. Describe what you want, or set the filters yourself.</p></div><span class="sample">Sample data</span></div>',
    '<div class="view-head"><div><h1>Product Research</h1><p>Find products with real demand and beatable competition. Describe what you want, or set the filters yourself.</p></div><span class="sample">Coming soon · sample data</span></div>\n    ' + banner('Product Research', 'Phase 3'))
sub('<div class="view-head"><div><h1>Keyword Research</h1><p>Find the keywords shoppers really use, see which ones competitors win, and send your picks to a listing or a PPC campaign.</p></div><span class="sample">Sample data</span></div>',
    '<div class="view-head"><div><h1>Keyword Research</h1><p>Find the keywords shoppers really use, see which ones competitors win, and send your picks to a listing or a PPC campaign.</p></div><span class="sample">Coming soon · sample data</span></div>\n    ' + banner('Keyword Research', 'Phase 3'))

# ---- auth modal + live script
modal = '''
<div class="modal" id="authModal" hidden>
  <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="authTitle">
    <div class="panel-head"><h2 id="authTitle">Sign in</h2><button class="btn small ghost" type="button" id="authClose" aria-label="Close">✕</button></div>
    <p class="muted small" id="authHint">Free account. Saves your audits and lets you connect Seller Central and Amazon Ads.</p>
    <form id="authForm" class="stack" style="gap:10px">
      <div class="field" id="authNameWrap" hidden><label for="authName">Name</label><input class="input" id="authName" autocomplete="name"></div>
      <div class="field"><label for="authEmail">Email</label><input class="input" id="authEmail" type="email" required autocomplete="email"></div>
      <div class="field"><label for="authPass">Password</label><input class="input" id="authPass" type="password" required minlength="8" autocomplete="current-password"></div>
      <div class="small" id="authErr" style="color:var(--bad)"></div>
      <div class="row" style="justify-content:space-between;align-items:center"><button class="btn ghost small" type="button" id="authSwitch">Create an account</button><button class="btn primary" type="submit" id="authSubmit">Sign in</button></div>
    </form>
  </div>
</div>
<style>
.modal{position:fixed;inset:0;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;z-index:60;padding:16px}
.modal[hidden]{display:none}
.modal-card{background:var(--panel,#fff);color:inherit;border-radius:14px;padding:18px;max-width:420px;width:100%;box-shadow:0 20px 60px rgba(0,0,0,.3)}
.live-badge{background:var(--good);color:#06281E}
textarea.input{resize:vertical;font:inherit}
.msg.ai .md b{font-weight:700}
</style>
'''
sub('<div class="toast" id="toast" role="status" hidden></div>',
    modal + '<div class="toast" id="toast" role="status" hidden></div>')

# ---- expose hooks from the prototype IIFE
sub("  function ask(q){\n    if (!q.trim()) return;",
    "  function ask(q){ if (window.EcomifyLive) return EcomifyLive.ask(q); return demoAsk(q); }\n  function demoAsk(q){\n    if (!q.trim()) return;")
sub("  $('#lgo').addEventListener('click', () => { const v = $('#asin').value.trim();",
    "  $('#lgo').addEventListener('click', () => { if (window.EcomifyLive) return EcomifyLive.listing(); const v = $('#asin').value.trim();")
sub("  $('#ppcFile').addEventListener('change', e => { Array.from(e.target.files)",
    "  $('#ppcFile').addEventListener('change', e => { if (window.EcomifyLive) return EcomifyLive.ppcFiles(e); Array.from(e.target.files)")
sub("  $('#ppcgo').addEventListener('click', () => { renderPPC(); say('PPC audit updated'); });",
    "  $('#ppcgo').addEventListener('click', () => { if (window.EcomifyLive && EcomifyLive.hasFiles()) return EcomifyLive.ppcRun(); renderPPC(); say('PPC audit updated'); });")
sub("  ['#tacos','#minspend','#minorders'].forEach(s=>$(s).addEventListener('input', renderPPC));",
    "  ['#tacos','#minspend','#minorders'].forEach(s=>$(s).addEventListener('input', () => { if (!(window.EcomifyLive && EcomifyLive.hasFiles())) renderPPC(); }));")
sub("  $('#pcFetch').addEventListener('click', () => {",
    "  $('#pcFetch').addEventListener('click', () => { if (window.EcomifyLive) return EcomifyLive.fees();")
# export helpers at the end of the IIFE
sub("\n})();\n</script>",
    "\n  window.EcomifyUI = { $, $$, say, add, msgs, fmt, fmt2, pct, setPanel, wide, calc, renderPPC, demoAsk, reply };\n})();\n</script>\n<script>\n" + live + "\n</script>")

out = root / 'subdomain' / 'app.html'
out.write_text(src)
(root / 'plugin' / 'public').mkdir(exist_ok=True)
(root / 'plugin' / 'public' / 'app.html').write_text(src)
print('wrote', out, len(src), 'bytes')
