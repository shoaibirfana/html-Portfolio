const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1400, height: 900 } });
  const errs = []; p.on('pageerror', e => errs.push(e.message)); p.on('console', m => { if (m.type() === 'error') errs.push(m.text()); });
  await p.goto('http://127.0.0.1:8112/#dashboard'); await p.waitForTimeout(500);
  console.log('authBtn:', await p.textContent('#authBtn'), '| dash sample:', await p.textContent('#dashSample'));
  // register
  await p.click('#authBtn'); await p.click('#authSwitch'); await p.fill('#authName', 'Pw Seller'); await p.fill('#authEmail', 'pw' + Date.now() + '@x.com'); await p.fill('#authPass', 'password123'); await p.click('#authSubmit');
  await p.waitForFunction(() => document.querySelector('#authBtn').textContent.includes('Sign out')); console.log('signed in:', await p.textContent('#authBtn'));
  await p.waitForTimeout(400); console.log('dash kpis:', (await p.textContent('#dashKpis')).replace(/\s+/g, ' ').slice(0, 160));
  // chat
  await p.fill('#chatInput', 'hello there'); await p.press('#chatInput', 'Enter');
  await p.waitForFunction(() => document.querySelectorAll('#msgs .msg.ai').length >= 2); console.log('chat:', (await p.textContent('#msgs .msg.ai:last-child')).slice(0, 80));
  // ppc upload
  await p.goto('http://127.0.0.1:8112/#ppc'); await p.waitForTimeout(200);
  await p.setInputFiles('#ppcFile', ['/tmp/ecomify-test/Sponsored_Products_Search_term_report.xlsx', '/tmp/ecomify-test/bulk-a1b2c3.xlsx', '/tmp/ecomify-test/Placement.csv']);
  await p.waitForFunction(() => document.querySelector('#ppcSample').textContent.includes('Your reports')); 
  console.log('ppc files:', (await p.textContent('#ppcFiles')).replace(/\s+/g, ' '));
  console.log('ppc kpis:', (await p.textContent('#ppckpis')).replace(/\s+/g, ' '));
  console.log('issues:', (await p.$$eval('#ppcIssues li b', l => l.map(x => x.textContent))).join(' | '));
  await p.click('[data-atab="bids"]'); console.log('bids rows:', await p.$$eval('#bids tr', r => r.length));
  await p.click('[data-atab="place"]'); console.log('place:', (await p.textContent('#placeBody')).replace(/\s+/g, ' ').slice(0, 120));
  const [dl] = await Promise.all([p.waitForEvent('download'), p.click('#dlBulk')]); console.log('download:', dl.suggestedFilename());
  const [dl2] = await Promise.all([p.waitForEvent('download'), p.click('#dlCsv')]); console.log('download:', dl2.suggestedFilename());
  // listing
  await p.goto('http://127.0.0.1:8112/#listing'); await p.fill('#asin', 'https://www.amazon.com/dp/B0ABCDEF12'); await p.click('#lgo');
  await p.waitForFunction(() => document.querySelector('#lSample').textContent === 'Live audit'); console.log('listing score:', await p.textContent('#lscore'), '|', (await p.textContent('#lmeta2')).replace(/\s+/g, ' '), '| fixes:', await p.$$eval('#lfixes li', l => l.length));
  // fees
  await p.goto('http://127.0.0.1:8112/#profit'); await p.fill('#pcAsin', 'B0ABCDEF12'); await p.click('#pcFetch'); await p.waitForTimeout(600); console.log('fba fee field:', await p.inputValue('#a_fee'), '| toast:', await p.textContent('#toast'));
  // connect
  await p.goto('http://127.0.0.1:8112/#connect'); await p.waitForTimeout(200); console.log('sp pill:', await p.textContent('#spPill'));
  const nav = p.waitForURL(/sellercentral\.amazon\.com|about:blank|127\.0\.0\.1/, { timeout: 5000 }).catch(() => {});
  await p.route('**sellercentral.amazon.com/**', r => r.fulfill({ status: 200, body: 'AMAZON CONSENT PAGE ' + r.request().url() }));
  await p.click('#connectSp'); await p.waitForTimeout(1200); console.log('after connect url:', p.url().slice(0, 110));
  // dashboard after reload
  await p.goto('http://127.0.0.1:8112/#dashboard'); await p.waitForTimeout(600); console.log('dash fixes:', (await p.$$eval('#dashFixes li b', l => l.map(x => x.textContent))).join(' | '));
  await p.screenshot({ path: '/tmp/e2e-dash.png' });
  await p.goto('http://127.0.0.1:8112/#ppc'); await p.waitForTimeout(300); await p.screenshot({ path: '/tmp/e2e-ppc.png' });
  console.log('page errors:', errs);
  await b.close();
})().catch(e => { console.error('E2E FAIL', e); process.exit(1); });
