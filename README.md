# FreshRSS Math Render

FreshRSS Math Render recovers TeX that publishers leave in otherwise empty feed placeholders and converts it to native MathML before reader applications receive the article. It is designed for FreshRSS's Google Reader-compatible API and requires no changes to NetNewsWire, Capy Reader, or other clients.

The project has two independently packaged runtime pieces:

- `xExtension-MathRender/` is a per-user FreshRSS extension.
- `renderer/` is a small private Temml 0.13.4 HTTP sidecar.

The renderer uses no CDN and returns no JavaScript. Once an article has synchronized, its MathML works offline like the rest of its HTML.

## Supported content

- Substack `.latex-rendered[data-attrs]` placeholders containing `persistentExpression` or `expression`, including FreshRSS's `data-sanitized-class` form.
- Inline `\(...\)`.
- Display `\[...\]` and `$$...$$`.
- Existing MathML is retained and never re-rendered.

The extension deliberately ignores single-dollar notation, `pre`, `code`, `textarea`, `script`, and `style`. A single `$` is too ambiguous in news articles because prices are common.

Reader features that fetch the public article URL themselves do not pass through FreshRSS. In NetNewsWire or Capy Reader, select the feed/article-content view to use this fix. App-managed full-article extraction is deferred and documented in `docs/`.

## How it works

FreshRSS 1.29.1 invokes `entry_before_add` and `entry_before_update` after optional complete-content retrieval, so those hooks persist the final corrected content. `entry_before_display` also runs before Google Reader and Fever API serialization, allowing old entries and transient renderer failures to be repaired without a database migration.

Each article produces at most one renderer request. The request contains no more than 64 expressions, each at most 4,096 bytes, with a 256 KiB body limit. The extension rejects malformed or unsafe renderer output and limits rewritten content to protect FreshRSS's 500,000-byte Google Reader compatibility ceiling.

If the renderer is unavailable, a blank placeholder becomes visible delimited TeX. Transient fallbacks retain encoded retry metadata, so a later `entry_before_display` call can replace them with MathML. Parse errors remain visible but are not retried on every API request. Near the API size ceiling, visible source takes priority and the extension omits the extra retry copy.

## Synology deployment

The included `compose.example.yaml` mirrors the existing design: FreshRSS stays bound to `127.0.0.1:8080`, while Tailscale Serve remains the only remote entry point. The renderer has no published host port.

1. Pin FreshRSS to `freshrss/freshrss:1.29.1` while validating the extension. Back up the existing FreshRSS data directory using the normal NAS procedure.
2. Copy `xExtension-MathRender` into the directory mounted as `/var/www/FreshRSS/extensions`. With the described layout, the resulting host path is:

   ```text
   /volume1/docker/freshrss/extensions/xExtension-MathRender
   ```

3. Copy `renderer/` next to the Compose file as `math-renderer/`.
4. Merge the `math-renderer` service and `MATH_RENDERER_URL` from `compose.example.yaml` into the existing Compose file. Keep the existing FreshRSS volumes and Tailscale configuration. FreshRSS is deliberately not startup-gated on renderer health: if the sidecar is down, feeds and APIs must still start and use visible-TeX fallback.
5. Build and start the services from the FreshRSS Compose directory:

   ```sh
   docker compose build math-renderer
   docker compose up -d
   ```

6. In FreshRSS, open **Configuration → Extensions** as user `anton` and enable **Math Render**. It is a user extension, so enabling it for another account is an explicit choice.

## Verification

Check the sidecar from inside the private Compose network:

```sh
docker compose exec math-renderer \
  node -e "fetch('http://127.0.0.1:3000/healthz').then(async r=>{console.log(await r.text());process.exit(r.ok?0:1)})"
```

The expected response is:

```json
{"status":"ok","version":"0.13.4"}
```

Refresh the ML Frontiers feed in FreshRSS and open the reference article in feed-content mode. For an item already cached by NetNewsWire or Capy Reader, refresh the feed first; if the client does not request the content again, remove and re-add the FreshRSS account or feed. Confirm the two Bradley–Terry formulas in light and dark themes, portrait and landscape, and after reopening offline.

The FreshRSS log emits one aggregate warning per affected article when a category such as `renderer_unavailable`, `parse_error`, or `output_size_limit` occurs. Logs contain entry/feed identifiers but never formula text.

## Rollback

Disable **Math Render** in FreshRSS. Then remove `MATH_RENDERER_URL` and the `math-renderer` service from Compose and redeploy. Previously stored MathML remains valid HTML; no schema or database migration needs reverting. The extension directory can remain installed but disabled.

## Development and tests

Requirements are Node 22+, npm, and Docker for PHP/FreshRSS compatibility tests.

```sh
cd renderer && npm ci && npm test
cd ../browser-tests && npm ci && npx playwright install chromium webkit && npm test
cd .. && make test-php
make test-integration
```

`make test-integration` creates a disposable Compose project named `rss-math-render-test`. It validates FreshRSS 1.29.1 old-entry display repair, final-hook persistence while the renderer is later offline, Google Reader API output, visible fallback during an outage, and automatic repair after restart. It removes only that disposable project's volume when finished.

Tests use committed fixtures and never depend on live Substack content.

## Runtime interface

The private renderer exposes:

- `GET /healthz` → `{"status":"ok","version":"0.13.4"}`.
- `POST /v1/render` with `{"expressions":[{"tex":"...","display":true}]}`.
- A positional `results` array containing either `{"ok":true,"mathml":"<math ...>"}` or `{"ok":false,"error":"parse_error"}`.

Malformed requests return `400`, oversized bodies return `413`, and unsupported methods return `405`. A syntactically valid batch returns `200` even when individual formulas fail.

## Licenses

Runtime conversion uses [Temml 0.13.4](https://github.com/ronkok/Temml), licensed under MIT. Playwright is used only by the development smoke tests and is licensed under Apache-2.0. Dependency versions and integrity hashes are locked by the committed npm lockfiles.
