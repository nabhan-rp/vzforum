# Flarum Serverless — Version 1: Cloudflare Containers + Workers + D1 + R2 + KV

> **Recommended for Production** — Full PHP 8.5 + FrankenPHP compatibility, dynamic LESS theme compilation, scale-to-zero container billing, Guest Edge Caching, and zero-credential D1/R2/KV bindings.

[![Deploy to Cloudflare](https://deploy.workers.cloudflare.com/button)](https://deploy.workers.cloudflare.com/?url=https://github.com/nabhan-rp/flarum-serverless/tree/main/versions/cloudflare-containers)

---

## Architecture Highlights

1. **Zero-Credential Cloudflare Bindings (`interceptOutboundHttp`):**
   PHP inside the container calls `http://cf-bindings.internal/{d1,r2,kv,email}` which Cloudflare's Durable Object intercepts and routes directly into `ResourceGateway` (`WorkerEntrypoint`). **No Cloudflare API tokens, Account IDs, or R2 S3 access keys required.**
2. **Scale-to-Zero (`CONTAINER_SLEEP_AFTER_SECONDS=120`):**
   The PHP container sleeps automatically after 2 minutes of idle time so you are **not** billed 24/7 when the forum is quiet.
3. **Edge R2 Asset Proxy + Guest Edge Cache:**
   - `/assets/*` (JS, CSS, FontAwesome, avatars) are served straight from **Cloudflare R2 + Edge Cache** without waking the container.
   - Public guest traffic (`GET` without `flarum_session` cookie) is cached at the edge (`GUEST_CACHE_TTL_SECONDS=30`) so bots and passive readers don't wake the container either.
4. **Smart Cron Trigger (`scheduled()`):**
   Every 5 minutes, the Worker checks `SELECT COUNT(*) FROM queue_jobs` directly in D1. If no background jobs are queued, it skips waking the container completely!
5. **1-Step Codeless Setup Wizard:**
   After clicking **Deploy to Cloudflare**, open your Worker URL and enter only your **Forum Title** & **Admin Account** — D1 migrations, default official Flarum 2.0 extensions, and R2 asset publishing run automatically.

---

## One-Click Deployment (Codeless)

1. Ensure your Cloudflare account is on the **Workers Paid plan (\$5/month)** (required for Cloudflare Containers; includes 25 GiB-hours RAM & 200 GB-hours disk free each month).
2. Click the **Deploy to Cloudflare** button above.
3. Cloudflare automatically forks this folder, provisions your **D1 Database**, **R2 Bucket**, and **KV Namespace**, builds the PHP 8.5 FrankenPHP container, and deploys your Worker.
4. Visit your `*.workers.dev` URL (or bind a custom domain) and complete the 1-step Forum Title + Admin form.

### Optional: 100% Zero-Click Auto-Install via Dashboard Variables
In Cloudflare Dashboard → Workers → Settings → Variables & Secrets:
- `FLARUM_AUTO_INSTALL` = `true`
- `FLARUM_TITLE` = `VZ Forum`
- `FLARUM_ADMIN_USER` = `admin`
- `FLARUM_ADMIN_EMAIL` = `admin@vz.gay`
- Secret `FLARUM_ADMIN_PASSWORD` = *(your strong password)*
- **Transactional Email:** Powered natively by Cloudflare Email Sending (`SEND_EMAIL` binding in `wrangler.jsonc`, sender `FLARUM_MAIL_FROM` = `community@noreply.vz.gay`) — zero third-party mail API secrets required.

### VZ Accounts OIDC (`accounts.vz.gay`) & `myaccount.vz.gay` Integration
- **OIDC Issuer & Discovery:** `https://accounts.vz.gay` (`/.well-known/openid-configuration`), `client_id` = `vzforum`, callbacks `https://forum.vz.gay/auth/callback` and `https://forum.vz.gay/auth/oidc`.
- **Optional Secret `VZ_OIDC_CLIENT_SECRET`**: confidential client secret matching `oauth_clients.client_secret_hash` in `vzaccounts`.
- **Secret `INTERNAL_RPC_SECRET`**: shared secret verified in constant time by `GET /internal/v1/user-summary` (`X-VZ-Internal-Secret`) for `myaccount.vz.gay` strictly read-only forum activity summaries.
- **Reference Helper:** See [`flarum_vz_oidc_provider.php.txt`](flarum_vz_oidc_provider.php.txt) for standalone PHP OIDC PKCE reference helpers.

---

## Local Development & Manual CLI Deploy

Requirements: Node.js 20+, Docker Desktop (or Colima/OrbStack).

```bash
npm install
npm run dev      # Runs Worker + local FrankenPHP container + local D1/R2/KV emulation
npm run deploy   # Applies bootstrap D1 migration, builds container, and deploys to Cloudflare
```

## Scaling & Tuning

Edit `wrangler.jsonc` if your community grows:
- Change `"instance_type": "lite"` (256 MiB RAM) to `"basic"` (1 GiB RAM) for heavy traffic or large extension packs.
- Adjust `CONTAINER_SLEEP_AFTER_SECONDS` (e.g. `"60"` for ultra-low cost, `"600"` for zero cold starts during active discussions).
- Adjust `GUEST_CACHE_TTL_SECONDS` (e.g. `"60"` or `"120"`) to keep the container asleep even longer under high crawler traffic.

## License

MIT License — preserves original Flarum copyright (Stichting Flarum / Toby Zerner). See root [LICENSE](../../LICENSE).
