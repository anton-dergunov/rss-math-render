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
2. Copy the extension into the host directory mounted as `/var/www/FreshRSS/extensions`. The commands below use `nas` as the SSH host alias and the described Synology layout. Run them from the repository root on the workstation. The two-stage copy is intentional: it works when the Compose directory is writable only by `root`.

   ```sh
   cd /Users/anton/projects/tools/rss-math-render

   # Confirm that the mounted extensions directory exists.
   ssh nas 'test -d /volume1/docker/freshrss/extensions && echo "extensions directory exists"'

   # Upload to the NAS user's home directory.
   rsync -av --progress -e ssh \
     ./xExtension-MathRender/ \
     nas:~/xExtension-MathRender/

   # Install it into the FreshRSS extensions directory as root.
   ssh -t nas 'sudo mkdir -p /volume1/docker/freshrss/extensions/xExtension-MathRender && \
     sudo chmod 755 /volume1/docker/freshrss/extensions/xExtension-MathRender && \
     sudo rsync -a ~/xExtension-MathRender/ /volume1/docker/freshrss/extensions/xExtension-MathRender/'

   # Confirm the extension manifest is in the expected location.
   ssh nas 'test -f /volume1/docker/freshrss/extensions/xExtension-MathRender/metadata.json && \
     echo "Math Render extension uploaded successfully"'
   ```

   The resulting host path must be:

   ```text
   /volume1/docker/freshrss/extensions/xExtension-MathRender/metadata.json
   ```

   The extension directory must be traversable by the FreshRSS container. A mode of `755` on the extension directory, `755` on its `lib/` and `tests/` directories, and `644` on its files is sufficient. Ownership by `root` is acceptable when FreshRSS only needs to read the extension.

3. Copy the renderer next to the Compose file as `math-renderer/`. With the described layout, the Compose file is `/volume1/docker/freshrss/compose.yaml` and the build context must be `/volume1/docker/freshrss/math-renderer`.

   ```sh
   rsync -av --progress \
     --exclude node_modules \
     --exclude server.test.mjs \
     -e ssh \
     ./renderer/ \
     nas:~/math-renderer/

   ssh -t nas 'sudo mkdir -p /volume1/docker/freshrss/math-renderer && \
     sudo rsync -a ~/math-renderer/ /volume1/docker/freshrss/math-renderer/'

   ssh nas 'test -f /volume1/docker/freshrss/math-renderer/Dockerfile && \
     echo "Math renderer uploaded successfully"'
   ```

4. Back up and edit the existing Compose file on the NAS. Preserve the existing FreshRSS volumes, ports, image settings, and Tailscale configuration. Do not publish a host port for `math-renderer`.

   ```sh
   ssh -t nas 'sudo cp -p /volume1/docker/freshrss/compose.yaml \
     /volume1/docker/freshrss/compose.yaml.before-math-render'
   ssh -t nas 'sudo vi /volume1/docker/freshrss/compose.yaml'
   ```

   Add this entry under the existing `freshrss.environment` mapping:

   ```yaml
      MATH_RENDERER_URL: http://math-renderer:3000
   ```

   Add this service at the same indentation level as `freshrss`:

   ```yaml
     math-renderer:
       build:
         context: ./math-renderer
       restart: unless-stopped
       read_only: true
       tmpfs:
         - /tmp:size=16m,noexec,nosuid,nodev
       cap_drop:
         - ALL
       security_opt:
         - no-new-privileges:true
       expose:
         - "3000"
       healthcheck:
         test: ["CMD", "node", "-e", "fetch('http://127.0.0.1:3000/healthz').then(r=>{if(!r.ok)process.exit(1)}).catch(()=>process.exit(1))"]
         interval: 30s
         timeout: 3s
         start_period: 5s
         retries: 3
   ```

   FreshRSS is deliberately not startup-gated on renderer health. If the sidecar is down, FreshRSS must still start and use visible-TeX fallback.

5. Validate, build, and start the services from the FreshRSS Compose directory. On Synology, run these commands as `root`, or prefix the Docker commands with `sudo` when using a non-root SSH account.

   ```sh
   ssh -t nas 'cd /volume1/docker/freshrss && \
     docker compose config >/dev/null && echo "Compose configuration is valid"'

   ssh -t nas 'cd /volume1/docker/freshrss && \
     docker compose build math-renderer'

   ssh -t nas 'cd /volume1/docker/freshrss && \
     docker compose up -d'

   ssh -t nas 'cd /volume1/docker/freshrss && \
     docker compose ps'

   ssh -t nas 'cd /volume1/docker/freshrss && \
     docker compose exec -T math-renderer \
     node -e "fetch(\"http://127.0.0.1:3000/healthz\").then(async r=>{console.log(await r.text());process.exit(r.ok?0:1)}).catch(e=>{console.error(e);process.exit(1)})"'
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
