# Ecomify AI app (app.teamecomify.com)

Free Amazon seller toolkit by Team Ecomify. PHP backend runs as a WordPress plugin on the
existing Hostinger site; the frontend is a single HTML file served from the `app` subdomain.

```
plugin/            WordPress plugin "Ecomify AI App"  → wp-content/plugins/ecomify-ai-app/
  ecomify-ai-app.php         bootstrap + ecomify_app_serve_api()
  includes/class-settings.php   wp-admin → Settings → Ecomify AI App (keys stored encrypted)
  includes/class-api.php        JSON API router (/api/*), bearer-token auth, rate limits
  includes/class-assistant.php  Claude assistant with a manual tool loop (Anthropic PHP SDK)
  includes/class-amazon.php     SP-API + Amazon Ads OAuth, token refresh, small API clients
  includes/class-report-reader.php  CSV/TSV/XLSX reader + report type detection
  includes/class-ppc-audit.php      PPC audit engine (negatives, harvest, bids, placements…)
  includes/class-xlsx-writer.php    bulk-upload XLSX writer
  vendor/                      composer deps, not committed: `composer install --no-dev --prefer-dist`
subdomain/         document root of app.teamecomify.com
  index.php        /api/* → wp-load.php + plugin; everything else → app.html
  .htaccess        rewrite + pass Authorization header
  app.html         built from ../prototype.html + ../live.js by build-app.py
prototype.html, live.js, build-app.py
tests/             local harness: WP stubs, mock Claude/Amazon server, PHPUnit-free scripts, Playwright e2e
```

## Local test
```
cd ecomify-ai-app/tests
php test-ppc.php                       # audit engine on synthetic reports
php -S 127.0.0.1:8111 mock-server.php &  # mock Anthropic + Amazon
ECOMIFY_ANTHROPIC_BASE_URL=http://127.0.0.1:8111 ECOMIFY_TEST_AMAZON=http://127.0.0.1:8111 php -S 127.0.0.1:8112 app-server.php &
node e2e.js                            # Playwright: register → chat → PPC upload → listing → fees → connect
```

## Deploy (Hostinger)
1. Upload `plugin/` to `public_html/wp-content/plugins/ecomify-ai-app/` and activate it.
2. Create subdomain `app.teamecomify.com` with document root e.g. `domains/teamecomify.com/app`
   and upload `subdomain/*` there. `index.php` expects WordPress at `../public_html` (or set
   `ECOMIFY_WP_ROOT`).
3. wp-admin → Settings → Ecomify AI App: App URL, Anthropic API key, SP-API app id / LWA
   client id + secret, Ads client id + secret, optional Keepa key, Team Ecomify's own SP-API
   refresh token (for public ASIN lookups).
4. Register the two redirect URIs shown on that page in Seller Central (Develop Apps) and in the
   Login with Amazon security profile used for the Ads API.
