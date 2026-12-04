/* Ecomify AI — live API layer. Replaces the prototype's demo handlers with real calls to /api. */
(function(){
  const UI = window.EcomifyUI; const { $, $$, say, add, msgs, fmt, fmt2, pct, setPanel } = UI;
  const API = (location.pathname.replace(/\/(index\.html)?$/, '').replace(/\/api$/, '')) + '/api'; // /api on the subdomain, /app/api on the main site
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let token = null; try { token = localStorage.getItem('ecomify_token'); } catch(e){}
  let me = null;

  async function api(path, opts = {}) {
    const headers = Object.assign({}, opts.headers || {});
    if (token) headers.Authorization = 'Bearer ' + token;
    if (opts.json !== undefined) { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(opts.json); }
    const r = await fetch(API + path, { method: opts.method || (opts.body ? 'POST' : 'GET'), headers, body: opts.body });
    let data = null; try { data = await r.json(); } catch(e){}
    if (!r.ok) { if (r.status === 401 && token) { setToken(null); } throw new Error((data && data.error) || ('Request failed (' + r.status + ')')); }
    return data;
  }
  function setToken(t){ token = t; try { t ? localStorage.setItem('ecomify_token', t) : localStorage.removeItem('ecomify_token'); } catch(e){} }

  /* ---------- auth ---------- */
  const modal = $('#authModal'); let mode = 'login';
  function openAuth(m){ mode = m || 'login'; modal.hidden = false; $('#authErr').textContent = '';
    $('#authTitle').textContent = mode === 'login' ? 'Sign in' : 'Create your free account';
    $('#authSubmit').textContent = mode === 'login' ? 'Sign in' : 'Create account';
    $('#authSwitch').textContent = mode === 'login' ? 'Create an account' : 'I already have an account';
    $('#authNameWrap').hidden = mode === 'login'; setTimeout(() => $('#authEmail').focus(), 30); }
  function closeAuth(){ modal.hidden = true; }
  $('#authClose').addEventListener('click', closeAuth);
  modal.addEventListener('click', e => { if (e.target === modal) closeAuth(); });
  $('#authSwitch').addEventListener('click', () => openAuth(mode === 'login' ? 'register' : 'login'));
  $('#authForm').addEventListener('submit', async e => {
    e.preventDefault(); $('#authErr').textContent = ''; $('#authSubmit').disabled = true;
    try {
      const body = { email: $('#authEmail').value.trim(), password: $('#authPass').value };
      if (mode === 'register') body.name = $('#authName').value.trim();
      const r = await api('/auth/' + mode, { json: body });
      setToken(r.token); me = r.user; closeAuth(); renderUser(); say(mode === 'login' ? 'Signed in' : 'Account created'); loadDashboard(); renderConnections(me.amazon);
      if (pendingAfterAuth) { const f = pendingAfterAuth; pendingAfterAuth = null; f(); }
    } catch (err) { $('#authErr').textContent = err.message; }
    finally { $('#authSubmit').disabled = false; }
  });
  let pendingAfterAuth = null;
  function requireAuth(then){ if (me) return then(); pendingAfterAuth = then; openAuth('register'); }
  function renderUser(){
    const b = $('#authBtn');
    if (me) { b.textContent = (me.name || me.email).split(' ')[0] + ' · Sign out'; b.onclick = async () => { try { await api('/auth/logout', { method: 'POST' }); } catch(e){} setToken(null); me = null; renderUser(); renderConnections(null); loadDashboard(); say('Signed out'); }; }
    else { b.textContent = 'Sign in'; b.onclick = () => openAuth('login'); }
  }

  /* ---------- dashboard ---------- */
  async function loadDashboard(){
    const kp = $('#dashKpis'), fx = $('#dashFixes'), sample = $('#dashSample');
    if (!me) { $('#dashTitle').textContent = 'Welcome'; sample.textContent = 'Sample data · sign in to see yours'; return; }
    $('#dashTitle').textContent = 'Welcome back, ' + esc((me.name || '').split(' ')[0] || 'seller');
    try {
      const d = await api('/dashboard');
      const s = d.sales, p = d.ppc;
      const cards = [];
      if (s && !s.error) cards.push(['Sales (30d)', fmt(s.sales), s.change_pct == null ? '' : `<span class="delta ${s.change_pct >= 0 ? 'up' : 'down'}">${s.change_pct >= 0 ? '▲' : '▼'} ${Math.abs(s.change_pct)}% vs previous 30d</span>`], ['Orders (30d)', s.orders.toLocaleString(), `<span class="delta">${s.units.toLocaleString()} units</span>`]);
      else cards.push(['Sales (30d)', '—', `<span class="delta"><a href="#connect">Connect Seller Central</a></span>`]);
      if (p && p.kpis) cards.push(['Ad spend (audit)', fmt(p.kpis.spend), `<span class="delta">${p.kpis.period_days} days of reports</span>`], ['ACoS', pct(p.kpis.acos), `<span class="delta ${p.kpis.acos > p.kpis.target_acos ? 'down' : 'up'}">Target ${p.kpis.target_acos}%</span>`], ['Money found', fmt(p.total_monthly_impact) + '/mo', `<span class="delta up">${p.issues.length} fixes ready</span>`]);
      else cards.push(['Ad spend', '—', `<span class="delta"><a href="#ppc">Upload PPC reports</a></span>`]);
      kp.innerHTML = cards.slice(0, 4).map(c => `<div class="kpi"><span class="label">${c[0]}</span><span class="value num">${c[1]}</span>${c[2]}</div>`).join('');
      fx.innerHTML = p && p.issues.length ? p.issues.map(i => `<li class="fix"><span class="sev ${esc(i.severity)}"></span><div><b>${esc(i.title)}</b><p>${esc(i.detail)}</p></div><span class="impact up">${i.monthly_impact ? '+' + fmt(i.monthly_impact) + '/mo' : ''}</span></li>`).join('')
        : '<li class="fix"><span class="sev low"></span><div><b>No audit yet</b><p>Upload a search term report in PPC Audit and your fixes appear here.</p></div></li>';
      sample.textContent = (s && !s.error) ? 'Live data' : 'Your data'; sample.classList.add('live-badge');
    } catch (e) { say(e.message); }
  }

  /* ---------- connections ---------- */
  function renderConnections(a){
    const sp = $('#spPill'), ads = $('#adsPill');
    const set = (pill, btn, kind, c) => {
      if (c && c.connected) { pill.className = 'pill good'; pill.textContent = '● Connected' + (c.seller_id ? ' · ' + c.seller_id : c.profiles && c.profiles.length ? ' · ' + c.profiles.map(p => p.country).join(', ') : ''); btn.textContent = 'Disconnect'; btn.className = 'btn'; btn.onclick = () => disconnect(kind); }
      else { pill.className = 'pill warn'; pill.textContent = 'Not connected'; btn.textContent = kind === 'sp' ? 'Connect Seller Central' : 'Connect Amazon Ads'; btn.className = 'btn primary'; btn.onclick = () => connect(kind); }
    };
    set(sp, $('#connectSp'), 'sp', a && a.sp); set(ads, $('#connectAds'), 'ads', a && a.ads);
  }
  function connect(kind){ requireAuth(async () => { try { const r = await api('/amazon/' + kind + '/connect'); say('Opening Amazon…'); location.href = r.url; } catch (e) { say(e.message); } }); }
  async function disconnect(kind){ try { await api('/amazon/' + kind + '/disconnect', { method: 'POST' }); me.amazon[kind] = { connected: false }; renderConnections(me.amazon); say('Disconnected'); loadDashboard(); } catch (e) { say(e.message); } }
  // Back from Amazon: #connect?connected=sp  or  #connect?error=...&kind=sp
  (function(){ const m = location.hash.match(/^#connect\?(.*)$/); if (!m) return; const q = new URLSearchParams(m[1]); history.replaceState(null, '', '#connect');
    if (q.get('connected')) setTimeout(() => say((q.get('connected') === 'sp' ? 'Seller Central' : 'Amazon Ads') + ' connected'), 400);
    if (q.get('error')) setTimeout(() => say('Could not connect: ' + q.get('error')), 400); })();

  /* ---------- assistant ---------- */
  const history = [];
  async function ask(q){
    q = (q || '').trim(); if (!q) return;
    if (location.hash.slice(1) !== 'assistant') setPanel(true);
    add('user', q); history.push({ role: 'user', text: q });
    const t = document.createElement('div'); t.className = 'typing'; t.textContent = 'Ecomify AI is working…'; msgs.appendChild(t); msgs.scrollTop = msgs.scrollHeight;
    try {
      const r = await api('/chat', { json: { message: q, history: history.slice(0, -1).slice(-12) } });
      t.remove(); add('ai', r.text || '…', r.tools_used); history.push({ role: 'assistant', text: r.text });
    } catch (e) {
      t.remove();
      if (/not configured|Request failed \(5|Failed to fetch/i.test(e.message)) { const [tools, text] = UI.reply(q); add('ai', text + '\n\n(Demo answer: the live assistant is not available right now.)', tools); }
      else add('ai', e.message);
    }
    $('#waLink').href = 'https://wa.me/19413050102?text=' + encodeURIComponent('Hi Team Ecomify, I need help. My question: ' + q);
  }

  /* ---------- listing audit ---------- */
  async function listing(){
    const asin = $('#asin').value.trim(), title = $('#ltitle').value.trim();
    const body = { main_keyword: $('#mainkw').value.trim() };
    if (title) { body.title = title; body.bullets = $('#lbullets').value.split('\n').map(s => s.trim()).filter(Boolean); if ($('#limages').value) body.image_count = +$('#limages').value; }
    if (asin && !/B0SAMPLE01/i.test(asin)) body.asin = asin;
    if (!body.asin && !body.title) return say('Enter a real ASIN or paste your listing title.');
    const btn = $('#lgo'); btn.disabled = true; btn.textContent = 'Auditing…';
    try {
      const r = await api('/listing/audit', { json: body });
      const score = (r.report.match(/score:\s*(\d+)/i) || [])[1];
      if (score) { $('#lscore').textContent = score; $('#lring').style.setProperty('--p', score); }
      const fixes = [...r.report.matchAll(/^\d+\.\s+(.*)$/gm)].map(m => m[1]);
      $('#lfixes').innerHTML = fixes.length ? fixes.map((f, i) => `<li class="fix"><span class="sev ${i < 2 ? 'high' : i < 4 ? 'med' : 'low'}"></span><div><b>${esc(f)}</b></div></li>`).join('') : `<li class="fix"><div><p>${esc(r.report)}</p></div></li>`;
      $('#lHighPill').textContent = Math.min(2, fixes.length) + ' high';
      const L = r.listing || {};
      $('#lmeta1').textContent = L.title || title;
      $('#lmeta2').innerHTML = `${L.brand ? esc(L.brand) + ' · ' : ''}<b>${(L.bullets || body.bullets || []).length}</b> bullets · <b>${L.image_count ?? body.image_count ?? '?'}</b> images${L.bsr && L.bsr.rank ? ` · BSR #${Number(L.bsr.rank).toLocaleString()} in ${esc(L.bsr.category)}` : ''}`;
      $('#lSample').textContent = 'Live audit'; $('#lSample').classList.add('live-badge');
      say('Audit complete' + (r.asin ? ' for ' + r.asin : ''));
    } catch (e) { say(e.message); }
    finally { btn.disabled = false; btn.textContent = 'Run audit'; }
  }

  /* ---------- PPC audit ---------- */
  let files = [], lastResult = null;
  const guess = n => { n = n.toLowerCase(); if (/bulk/.test(n)) return 'Bulk file'; if (/search.?term/.test(n)) return 'Search term report'; if (/placement/.test(n)) return 'Placement report'; if (/target/.test(n)) return 'Targeting report'; if (/advertised/.test(n)) return 'Advertised product report'; if (/business/.test(n)) return 'Business report'; return 'Report'; };
  function renderFiles(res){
    $('#ppcFiles').innerHTML = files.map(f => { const d = res && res.files.find(x => x.name.replace(/[^A-Za-z0-9._-]/g, '-') === f.name.replace(/[^A-Za-z0-9._-]/g, '-')); return `<div class="file"><span>${esc(f.name)}</span><span class="pill ${d && d.type === 'unknown' ? 'warn' : 'brand'}">${esc(d ? d.label : guess(f.name))}</span></div>`; }).join('') || '<span class="muted small">No reports yet. Add a search term report to start.</span>';
  }
  function ppcFiles(e){ Array.from(e.target.files).forEach(f => { if (!files.some(x => x.name === f.name && x.size === f.size)) files.push(f); }); files = files.slice(-8); e.target.value = ''; renderFiles(); ppcRun(); }
  async function ppcRun(){
    if (!files.length) return say('Add at least one report first.');
    const fd = new FormData(); files.forEach(f => fd.append('files[]', f, f.name));
    fd.append('target_acos', $('#tacos').value || 25); fd.append('min_spend', $('#minspend').value || 15); fd.append('min_orders', $('#minorders').value || 2);
    const btn = $('#ppcgo'); btn.disabled = true; btn.textContent = 'Auditing…'; say('Reading your reports…');
    try { lastResult = await api('/ppc/audit', { method: 'POST', body: fd }); renderFiles(lastResult); renderResult(lastResult); say('PPC audit complete: ' + fmt(lastResult.total_monthly_impact) + '/mo found'); if (me) loadDashboard(); }
    catch (e) { say(e.message); }
    finally { btn.disabled = false; btn.textContent = 'Run audit'; }
  }
  function renderResult(r){
    const k = r.kpis;
    $('#ppckpis').innerHTML = [['Ad spend', fmt(k.spend), ''], ['ACoS', pct(k.acos), k.acos > k.target_acos ? 'down' : 'up'], ['Conversion', pct(k.cvr), ''], ['Money found', fmt(r.total_monthly_impact) + '/mo', 'up']]
      .map(c => `<div class="kpi"><span class="label">${c[0]}</span><span class="value num ${c[2]}">${c[1]}</span></div>`).join('');
    $('#ppcIssues').innerHTML = r.issues.map(i => `<li class="fix"><span class="sev ${esc(i.severity)}"></span><div><b>${esc(i.title)}</b><p>${esc(i.detail)}</p></div><span class="impact up">${i.monthly_impact ? '+' + fmt(i.monthly_impact) + '/mo' : ''}</span></li>`).join('') || '<li class="fix"><div><b>Nothing major found</b><p>Your campaigns look healthy for the period in these reports.</p></div></li>';
    const waste = r.negatives.reduce((a, n) => a + (n.spend || 0), 0);
    $('#negs').innerHTML = r.negatives.map(n => `<tr><td><input type="checkbox" checked aria-label="Select ${esc(n.term)}"></td><td>${esc(n.term)}${n.action === 'Negative product target' ? ' <span class="pill brand">ASIN</span>' : ''}</td><td class="muted">${esc(n.campaign)}</td><td class="r num">${n.clicks ?? ''}</td><td class="r num">${fmt2(n.spend || 0)}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">No wasted-spend terms above your threshold.</td></tr>';
    $('#wastePill').textContent = r.negatives.length + ' terms · ' + fmt(waste);
    $('#wins').innerHTML = r.harvest.map(h => `<tr><td><input type="checkbox" checked aria-label="Select ${esc(h.term)}"></td><td>${esc(h.term)}</td><td class="r num">${h.orders}</td><td class="r num">${pct(h.acos)}</td><td class="r num">${fmt2(h.suggested_bid || 0)}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">No harvest candidates yet (needs orders in auto/broad/phrase).</td></tr>';
    $('#winPill').textContent = r.harvest.length + ' terms';
    $('#bids').innerHTML = r.bids.map(b => { const ch = b.current_bid ? (b.new_bid - b.current_bid) / b.current_bid * 100 : 0; return `<tr><td>${esc(b.target)}<div class="muted small">${esc(b.campaign || '')}</div></td><td>${esc(b.match || '')}</td><td class="r num">${b.acos == null ? 'no sales' : pct(b.acos)}</td><td class="r num">${fmt2(b.current_bid)}</td><td class="r num"><b>${fmt2(b.new_bid)}</b></td><td class="r num ${ch < 0 ? 'down' : 'up'}">${ch > 0 ? '+' : ''}${ch.toFixed(0)}%</td></tr>`; }).join('') || '<tr><td colspan="6" class="muted">No bid changes needed.</td></tr>';
    $('#placeBody').innerHTML = r.placements.map(p => `<tr><td>${esc(p.placement)}</td><td class="r num">${fmt(p.spend)}</td><td class="r num">${fmt(p.sales)}</td><td class="r num">${p.acos == null ? '—' : pct(p.acos)}</td><td class="r num">${p.cvr == null ? '—' : pct(p.cvr)}</td><td><span class="pill ${/raise/i.test(p.suggestion) ? 'good' : /lower|move/i.test(p.suggestion) ? 'warn' : 'brand'}">${esc(p.suggestion || 'Keep')}</span></td></tr>`).join('') || '<tr><td colspan="6" class="muted">Add a placement report to see this.</td></tr>';
    $('#structBody').innerHTML = r.structure.map(s => `<li class="fix"><span class="sev ${esc(s.severity)}"></span><div><b>${esc(s.title)}</b><p>${esc(s.detail)}</p></div></li>`).join('') || '<li class="fix"><span class="sev low"></span><div><b>Structure looks fine</b><p>Add a bulk file for campaign-level checks.</p></div></li>';
    $('#ppcSample').textContent = 'Your reports · ' + k.period_days + ' days'; $('#ppcSample').classList.add('live-badge');
    $('#dlBulk').disabled = !r.can_build_bulk; $('#dlBulk').title = r.can_build_bulk ? '' : 'Add your bulk file to get an uploadable file with campaign IDs';
  }
  function download(kind){
    if (!lastResult) return say('Run an audit first.');
    const url = API + '/ppc/download?id=' + lastResult.download_id + '&kind=' + kind;
    if (!token) { location.href = url; return; }
    fetch(url, { headers: { Authorization: 'Bearer ' + token } }).then(async r => { if (!r.ok) throw new Error((await r.json()).error); return r.blob(); })
      .then(b => { const a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = kind === 'bulk' ? 'ecomify-negatives-bulk-upload.xlsx' : 'ecomify-ppc-actions.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); })
      .catch(e => say(e.message));
  }
  $('#dlCsv').addEventListener('click', () => download('actions'));
  $('#dlBulk').addEventListener('click', () => download('bulk'));

  /* ---------- fees ---------- */
  async function fees(){
    const m = ($('#pcAsin').value || '').match(/(B0[A-Z0-9]{8})/i);
    if (!m) return say('Enter an ASIN to fetch Amazon\'s fees.');
    const btn = $('#pcFetch'); btn.disabled = true;
    try {
      const r = await api('/profit/fees', { json: { asin: m[1].toUpperCase(), price: parseFloat($('#pcPrice').value) || 0 } });
      if (r.fba && r.fba.fba != null) $('#a_fee').value = r.fba.fba;
      const ref = (r.fba && r.fba.referral) || (r.fbm && r.fbm.referral);
      if (ref) { const price = parseFloat($('#pcPrice').value) || 1; const p = Math.round(ref / price * 100); const sel = $('#pcCat'); const opt = [...sel.options].find(o => Math.abs(parseFloat(o.value) - p) < 0.5); if (opt) sel.value = opt.value; }
      UI.calc(); say('Fees filled from Amazon for ' + m[1].toUpperCase());
    } catch (e) { say(e.message); }
    finally { btn.disabled = false; }
  }

  /* ---------- boot ---------- */
  (async () => {
    // Demo mode when no backend answers (e.g. the preview artifact): keep the prototype's sample behaviour.
    let health = null; try { health = await api('/health'); } catch (e) {}
    if (!health || !health.ok) { $('#authBtn').textContent = 'Demo'; $('#authBtn').onclick = () => say('Preview with sample data. The live app at teamecomify.com/app saves your audits and connects Amazon.'); say('Preview mode: sample data, no account needed.'); return; }
    window.EcomifyLive = { ask, listing, ppcFiles, ppcRun, hasFiles: () => files.length > 0, fees };
    renderFiles(); renderUser(); renderConnections(null);
    if (!token) return loadDashboard();
    try { me = (await api('/auth/me')).user; renderUser(); renderConnections(me.amazon); } catch(e){ me = null; renderUser(); }
    loadDashboard();
  })();
})();
