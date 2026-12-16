/*
 * Flarum Serverless — Cloudflare Containers + Workers + D1 + R2 + KV Edition
 * Licensed under the MIT License. Based on Flarum (https://flarum.org/).
 */

import { DurableObject, WorkerEntrypoint } from "cloudflare:workers";
import { handleInternalUserSummary, timingSafeEquals } from "./userSummary";

interface GatewayProps {
  internalSecret?: string;
}

interface D1QueryPayload {
  sql: string;
  params?: unknown[];
}

interface D1BatchPayload {
  statements: D1QueryPayload[];
}

interface EmailSendPayload {
  from: string;
  to: string[];
  subject: string;
  text?: string;
  html?: string;
}

/**
 * Internal Cloudflare Resource Gateway invoked via Container outbound HTTP interception
 * (`http://cf-bindings.internal`). Gives PHP 8.5 zero-credential access to D1, R2, KV, and Email.
 */
export class ResourceGateway extends WorkerEntrypoint<Env, GatewayProps> {
  async fetch(request: Request): Promise<Response> {
    const expectedSecret = this.ctx.props?.internalSecret;
    if (expectedSecret) {
      const provided = request.headers.get("X-CF-Internal-Secret") ?? "";
      if (!(await timingSafeEquals(expectedSecret, provided))) {
        return Response.json({ success: false, error: "Unauthorized gateway call" }, { status: 403 });
      }
    }

    const url = new URL(request.url);
    const path = url.pathname;

    try {
      // --- Cloudflare D1 ---
      if (path === "/d1/query" && request.method === "POST") {
        const body = (await request.json()) as D1QueryPayload;
        const stmt = this.env.DB.prepare(body.sql).bind(...(body.params ?? []));
        const result = await stmt.all();
        return Response.json({
          success: result.success,
          results: result.results ?? [],
          meta: result.meta ?? {},
        });
      }

      if (path === "/d1/batch" && request.method === "POST") {
        const body = (await request.json()) as D1BatchPayload;
        const prepared = body.statements.map((s) =>
          this.env.DB.prepare(s.sql).bind(...(s.params ?? []))
        );
        const results = await this.env.DB.batch(prepared);
        return Response.json({
          success: true,
          results: results.map((r) => ({
            success: r.success,
            results: r.results ?? [],
            meta: r.meta ?? {},
          })),
        });
      }

      // --- Cloudflare KV ---
      if (path.startsWith("/kv/")) {
        const key = decodeURIComponent(path.slice(4));
        if (request.method === "GET") {
          const val = await this.env.KV.get(key);
          if (val === null) return new Response("Not Found", { status: 404 });
          return new Response(val, { status: 200 });
        }
        if (request.method === "PUT") {
          const ttlParam = url.searchParams.get("ttl");
          const ttl = ttlParam ? Math.max(60, Number.parseInt(ttlParam, 10)) : undefined;
          const value = await request.text();
          await this.env.KV.put(key, value, ttl ? { expirationTtl: ttl } : undefined);
          return new Response("OK", { status: 200 });
        }
        if (request.method === "DELETE") {
          await this.env.KV.delete(key);
          return new Response("OK", { status: 200 });
        }
      }

      if (path === "/kv-flush" && request.method === "POST") {
        const body = (await request.json()) as { prefix?: string };
        const prefix = body.prefix ?? "flarum:cache:";
        let cursor: string | undefined;
        do {
          const listed = await this.env.KV.list({ prefix, cursor });
          await Promise.all(listed.keys.map((k) => this.env.KV.delete(k.name)));
          cursor = listed.list_complete ? undefined : listed.cursor;
        } while (cursor);
        return Response.json({ success: true });
      }

      // --- Cloudflare R2 ---
      if (path === "/r2/list" && request.method === "GET") {
        const prefix = url.searchParams.get("prefix") ?? "";
        const objects: Array<{ key: string; size: number; uploaded: number; contentType: string }> = [];
        let cursor: string | undefined;
        do {
          const listed = await this.env.R2.list({ prefix, cursor });
          for (const obj of listed.objects) {
            objects.push({
              key: obj.key,
              size: obj.size,
              uploaded: Math.floor(obj.uploaded.getTime() / 1000),
              contentType: obj.httpMetadata?.contentType ?? "application/octet-stream",
            });
          }
          cursor = listed.truncated ? listed.cursor : undefined;
        } while (cursor);
        return Response.json({ success: true, objects });
      }

      if (path.startsWith("/r2/object/")) {
        const key = path
          .slice("/r2/object/".length)
          .split("/")
          .map(decodeURIComponent)
          .join("/");

        if (request.method === "HEAD") {
          const head = await this.env.R2.head(key);
          if (!head) return new Response(null, { status: 404 });
          return new Response(null, {
            status: 200,
            headers: {
              "Content-Length": String(head.size),
              "Content-Type": head.httpMetadata?.contentType ?? "application/octet-stream",
              "X-R2-Uploaded": String(Math.floor(head.uploaded.getTime() / 1000)),
            },
          });
        }

        if (request.method === "GET") {
          const obj = await this.env.R2.get(key);
          if (!obj) return new Response("Not Found", { status: 404 });
          return new Response(obj.body, {
            status: 200,
            headers: {
              "Content-Type": obj.httpMetadata?.contentType ?? "application/octet-stream",
            },
          });
        }

        if (request.method === "PUT") {
          const contentType = request.headers.get("Content-Type") ?? "application/octet-stream";
          await this.env.R2.put(key, request.body, {
            httpMetadata: { contentType },
          });
          return new Response("OK", { status: 200 });
        }

        if (request.method === "DELETE") {
          await this.env.R2.delete(key);
          return new Response("OK", { status: 200 });
        }
      }

      // --- Serverless Transactional Email (Native Cloudflare Email Sending) ---
      if (path === "/email/send" && request.method === "POST") {
        const payload = (await request.json()) as EmailSendPayload;
        const recipients = Array.isArray(payload.to)
          ? payload.to.map((r) => String(r).trim()).filter(Boolean)
          : [];
        if (recipients.length === 0) {
          return Response.json({ success: false, error: "No recipients specified" }, { status: 400 });
        }

        const defaultFrom = (this.env.FLARUM_MAIL_FROM ?? "").trim() || "community@noreply.vz.gay";
        const requestedFrom = (payload.from ?? "").trim();
        const from = requestedFrom.toLowerCase().endsWith("@noreply.vz.gay")
          ? requestedFrom
          : defaultFrom;
        const subject = (payload.subject ?? "").trim() || "Notifikasi VZ Forum";
        const html = (payload.html ?? "").trim();
        const rawText = (payload.text ?? "").trim();
        const text =
          rawText ||
          (html
            ? html
                .replace(/<[^>]+>/g, " ")
                .replace(/\s+/g, " ")
                .trim()
            : subject);

        if (this.env.SEND_EMAIL) {
          const sendRes = await this.env.SEND_EMAIL.send({
            from,
            to: recipients.length === 1 ? recipients[0] : recipients,
            subject,
            text,
            ...(html ? { html } : {}),
          });
          return Response.json({
            success: true,
            provider: "cloudflare-email",
            ...(sendRes && typeof sendRes === "object" && "messageId" in sendRes
              ? { messageId: sendRes.messageId }
              : {}),
          });
        }

        if (this.env.RESEND_API_KEY) {
          const resendRes = await fetch("https://api.resend.com/emails", {
            method: "POST",
            headers: {
              Authorization: `Bearer ${this.env.RESEND_API_KEY}`,
              "Content-Type": "application/json",
            },
            body: JSON.stringify({
              from,
              to: recipients,
              subject,
              html: html || undefined,
              text: text || undefined,
            }),
          });
          if (!resendRes.ok) {
            const errBody = await resendRes.text();
            console.error(JSON.stringify({ event: "email_send_failed", status: resendRes.status, errBody }));
            return Response.json({ success: false, error: errBody }, { status: 502 });
          }
          return Response.json({ success: true, provider: "resend" });
        }

        // Safe structured log fallback when SEND_EMAIL binding is unavailable (e.g. local dev).
        console.log(
          JSON.stringify({
            event: "flarum_email_logged",
            from,
            to: recipients,
            subject,
          })
        );
        return Response.json({ success: true, provider: "log" });
      }

      return Response.json({ success: false, error: `Unknown gateway route: ${path}` }, { status: 404 });
    } catch (err) {
      const message = err instanceof Error ? err.message : String(err);
      console.error(JSON.stringify({ event: "gateway_error", path, message }));
      return Response.json({ success: false, error: message }, { status: 500 });
    }
  }
}

/**
 * Container-backed Durable Object managing Flarum's PHP 8.5 + FrankenPHP runtime.
 * Automatically sleeps after `CONTAINER_SLEEP_AFTER_SECONDS` of inactivity (scale-to-zero).
 */
export class FlarumContainer extends DurableObject<Env> {
  private internalSecret: string | null = null;
  private ready = false;
  private startupPromise: Promise<void> | null = null;

  constructor(ctx: DurableObjectState, env: Env) {
    super(ctx, env);
    const container = ctx.container;
    if (container?.running) {
      void ctx.blockConcurrencyWhile(async () => {
        const storedSecret = await ctx.storage.get<string>("internalSecret");
        if (storedSecret) {
          this.internalSecret = storedSecret;
        }
        await this.applyInactivityTimeout(container);
      });
    }
  }

  private getSleepAfterMs(): number {
    const raw = Number.parseInt(this.env.CONTAINER_SLEEP_AFTER_SECONDS ?? "120", 10);
    return Math.max(30, Number.isFinite(raw) ? raw : 120) * 1000;
  }

  private async applyInactivityTimeout(
    container: NonNullable<DurableObjectState["container"]>
  ): Promise<void> {
    if ("setInactivityTimeout" in container && typeof container.setInactivityTimeout === "function") {
      try {
        await (container as unknown as {
          setInactivityTimeout: (durationMs: number) => Promise<void>;
        }).setInactivityTimeout(this.getSleepAfterMs());
      } catch {
        if (!container.running) {
          this.ready = false;
        }
      }
    }
  }

  private async registerGatewayIntercept(
    container: NonNullable<DurableObjectState["container"]>,
    internalSecret: string
  ): Promise<void> {
    const exportsMap = (this.ctx as unknown as {
      exports?: { ResourceGateway?: (opts: { props: GatewayProps }) => unknown };
    }).exports;

    if (exportsMap?.ResourceGateway && "interceptOutboundHttp" in container) {
      await (container as unknown as {
        interceptOutboundHttp: (host: string, entrypoint: unknown) => Promise<void>;
      }).interceptOutboundHttp(
        "cf-bindings.internal",
        exportsMap.ResourceGateway({ props: { internalSecret } })
      );
    }
  }

  private async ensureRunning(): Promise<string> {
    const container = this.ctx.container;
    if (!container) {
      throw new Error("Cloudflare Container runtime is not attached to this Durable Object.");
    }

    if (!container.running || !this.ready || !this.internalSecret) {
      if (!this.startupPromise) {
        this.startupPromise = this.bootAndWait(container).finally(() => {
          this.startupPromise = null;
        });
      }
      await this.startupPromise;
    }

    const sleepAfterMs = this.getSleepAfterMs();
    await Promise.all([
      this.applyInactivityTimeout(container),
      this.ctx.storage.setAlarm(Date.now() + sleepAfterMs),
    ]);

    return this.internalSecret!;
  }

  private buildRuntimeEnv(internalSecret: string): Record<string, string> {
    const containerEnv: Record<string, string> = {
      CF_BINDINGS_MODE: "gateway",
      CF_BINDINGS_GATEWAY_URL: "http://cf-bindings.internal",
      CF_INTERNAL_SECRET: internalSecret,
      FLARUM_DEBUG: this.env.FLARUM_DEBUG ?? "false",
      FLARUM_AUTO_INSTALL: this.env.FLARUM_AUTO_INSTALL ?? "false",
    };

    if (this.env.FLARUM_URL) containerEnv.FLARUM_URL = this.env.FLARUM_URL;
    if (this.env.FLARUM_TITLE) containerEnv.FLARUM_TITLE = this.env.FLARUM_TITLE;
    if (this.env.FLARUM_ADMIN_USER) containerEnv.FLARUM_ADMIN_USER = this.env.FLARUM_ADMIN_USER;
    if (this.env.FLARUM_ADMIN_EMAIL) containerEnv.FLARUM_ADMIN_EMAIL = this.env.FLARUM_ADMIN_EMAIL;
    if (this.env.FLARUM_ADMIN_PASSWORD) containerEnv.FLARUM_ADMIN_PASSWORD = this.env.FLARUM_ADMIN_PASSWORD;
    if (this.env.FLARUM_MAIL_FROM) containerEnv.FLARUM_MAIL_FROM = this.env.FLARUM_MAIL_FROM;
    if (this.env.CF_R2_PUBLIC_URL) containerEnv.CF_R2_PUBLIC_URL = this.env.CF_R2_PUBLIC_URL;
    if (this.env.VZ_ACCOUNTS_ISSUER) containerEnv.VZ_ACCOUNTS_ISSUER = this.env.VZ_ACCOUNTS_ISSUER;
    if (this.env.VZ_OIDC_CLIENT_ID) containerEnv.VZ_OIDC_CLIENT_ID = this.env.VZ_OIDC_CLIENT_ID;
    if (this.env.VZ_OIDC_CLIENT_SECRET) containerEnv.VZ_OIDC_CLIENT_SECRET = this.env.VZ_OIDC_CLIENT_SECRET;
    if (this.env.VZ_OIDC_SCOPES) containerEnv.VZ_OIDC_SCOPES = this.env.VZ_OIDC_SCOPES;
    if (this.env.VZ_OIDC_AUTO_REGISTER) containerEnv.VZ_OIDC_AUTO_REGISTER = this.env.VZ_OIDC_AUTO_REGISTER;
    if (this.env.VZ_OIDC_BUTTON_LABEL) containerEnv.VZ_OIDC_BUTTON_LABEL = this.env.VZ_OIDC_BUTTON_LABEL;
    if (this.env.VZ_OIDC_REDIRECT_URI) containerEnv.VZ_OIDC_REDIRECT_URI = this.env.VZ_OIDC_REDIRECT_URI;
    if (this.env.VZ_MYACCOUNT_URL) containerEnv.VZ_MYACCOUNT_URL = this.env.VZ_MYACCOUNT_URL;
    if (this.env.AUTH0_DOMAIN) containerEnv.AUTH0_DOMAIN = this.env.AUTH0_DOMAIN;
    if (this.env.AUTH0_CLIENT_ID) containerEnv.AUTH0_CLIENT_ID = this.env.AUTH0_CLIENT_ID;
    const issuerRaw = (this.env.VZ_ACCOUNTS_ISSUER ?? this.env.AUTH0_DOMAIN ?? "accounts.vz.gay").toLowerCase();
    const isVzAccounts = issuerRaw.includes("accounts.vz.gay");
    if (!isVzAccounts && this.env.AUTH0_CLIENT_SECRET) {
      containerEnv.AUTH0_CLIENT_SECRET = this.env.AUTH0_CLIENT_SECRET;
    }
    if (this.env.AUTH0_BUTTON_LABEL) containerEnv.AUTH0_BUTTON_LABEL = this.env.AUTH0_BUTTON_LABEL;
    if (this.env.AUTH0_AUTO_REGISTER) containerEnv.AUTH0_AUTO_REGISTER = this.env.AUTH0_AUTO_REGISTER;
    if (this.env.AUTH0_SCOPES) containerEnv.AUTH0_SCOPES = this.env.AUTH0_SCOPES;

    return containerEnv;
  }

  private async computeEnvFingerprint(): Promise<string> {
    const sample = this.buildRuntimeEnv("fingerprint");
    const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(JSON.stringify(sample)));
    return Array.from(new Uint8Array(digest))
      .map((b) => b.toString(16).padStart(2, "0"))
      .join("");
  }

  private async bootAndWait(
    container: NonNullable<DurableObjectState["container"]>
  ): Promise<void> {
    const desiredFingerprint = await this.computeEnvFingerprint();

    if (container.running) {
      const [storedSecret, storedFingerprint] = await Promise.all([
        this.internalSecret ? Promise.resolve(this.internalSecret) : this.ctx.storage.get<string>("internalSecret"),
        this.ctx.storage.get<string>("envFingerprint"),
      ]);

      // Restart container automatically if Worker vars/secrets (e.g. AUTH0_CLIENT_SECRET) changed!
      if (!storedSecret || storedFingerprint !== desiredFingerprint) {
        this.ready = false;
        this.internalSecret = null;
        await container.destroy();
      } else {
        this.internalSecret = storedSecret;
      }
    }

    if (!container.running) {
      this.ready = false;
      const internalSecret = crypto.randomUUID();
      this.internalSecret = internalSecret;
      await Promise.all([
        this.ctx.storage.put("internalSecret", internalSecret),
        this.ctx.storage.put("envFingerprint", desiredFingerprint),
      ]);

      // Intercept outbound HTTP requests from PHP to `http://cf-bindings.internal`
      // and route them securely into ResourceGateway with zero API tokens!
      await this.registerGatewayIntercept(container, internalSecret);

      const containerEnv = this.buildRuntimeEnv(internalSecret);

      container.start({
        enableInternet: true,
        env: containerEnv,
      });

      await this.applyInactivityTimeout(container);

      console.log(JSON.stringify({ event: "container_starting", sleepAfterMs: this.getSleepAfterMs() }));
    } else if (this.internalSecret) {
      await this.registerGatewayIntercept(container, this.internalSecret);
      await this.applyInactivityTimeout(container);
    }

    if (!this.ready) {
      try {
        await this.waitForHealth(container);
        this.ready = true;
      } catch (err) {
        this.ready = false;
        try {
          await container.destroy();
        } catch {
          // Ignore destroy failure during recovery.
        }
        throw err;
      }
    }
  }

  private async waitForHealth(container: NonNullable<DurableObjectState["container"]>): Promise<void> {
    const port = container.getTcpPort(8080);
    for (let attempt = 0; attempt < 60; attempt++) {
      try {
        const res = await port.fetch("http://127.0.0.1:8080/_cf_internal/health", {
          signal: AbortSignal.timeout(1500),
        });
        await res.body?.cancel();
        if (res.ok) return;
      } catch {
        // Container HTTP server is still booting.
      }
      await new Promise((resolve) => setTimeout(resolve, 250));
    }
    throw new Error("Timed out waiting for Flarum container on port 8080.");
  }

  async alarm(): Promise<void> {
    const container = this.ctx.container;
    if (container && container.running) {
      console.log(JSON.stringify({ event: "container_sleeping_idle" }));
      this.ready = false;
      await container.destroy();
    }
  }

  private isTransientContainerStopError(err: unknown): boolean {
    const msg = (err instanceof Error ? err.message : String(err)).toLowerCase();
    return (
      msg.includes("not running") ||
      msg.includes("just exited") ||
      msg.includes("container exited") ||
      msg.includes("connection refused") ||
      msg.includes("network connection lost") ||
      msg.includes("disconnected")
    );
  }

  private buildContainerRequest(
    request: Request,
    url: URL,
    originalHost: string,
    originalProto: string,
    secret: string
  ): Request {
    const headers = new Headers(request.headers);
    headers.set("Host", originalHost);
    headers.set("X-Forwarded-Host", originalHost);
    headers.set("X-Forwarded-Proto", originalProto);
    if (url.pathname === "/_cf_internal/cron") {
      headers.set("X-CF-Internal-Secret", secret);
    }

    // Cloudflare Containers require plain `http:` when proxying over `getTcpPort()`;
    // original HTTPS scheme and hostname are preserved via X-Forwarded-* headers.
    const containerUrl = new URL(request.url);
    containerUrl.protocol = "http:";

    return new Request(containerUrl.toString(), {
      method: request.method,
      headers,
      body: request.method === "GET" || request.method === "HEAD" ? undefined : request.body,
      redirect: "manual",
    });
  }

  async fetch(request: Request): Promise<Response> {
    const url = new URL(request.url);
    const originalProto = (request.headers.get("X-Forwarded-Proto") || url.protocol.replace(":", "")).toLowerCase();
    const originalHost = request.headers.get("X-Forwarded-Host") || url.host;
    const isIdempotentNoBody = request.method === "GET" || request.method === "HEAD";

    for (let attempt = 0; attempt < 2; attempt++) {
      let bodySent = false;
      try {
        const secret = await this.ensureRunning();
        const forwardReq = this.buildContainerRequest(request, url, originalHost, originalProto, secret);
        bodySent = !isIdempotentNoBody;
        const port = this.ctx.container!.getTcpPort(8080);
        return await port.fetch(forwardReq);
      } catch (err) {
        this.ready = false;
        if (attempt === 0 && !bodySent && this.isTransientContainerStopError(err)) {
          await new Promise((resolve) => setTimeout(resolve, 250));
          continue;
        }
        const message = err instanceof Error ? err.message : String(err);
        const stack = err instanceof Error ? err.stack : undefined;
        console.error(
          JSON.stringify({
            event: "container_fetch_error",
            path: url.pathname,
            host: originalHost,
            message,
            stack,
          })
        );
        throw err;
      }
    }

    throw new Error("Unreachable container retry loop");
  }
}

/**
 * Serve `/assets/*` directly from Cloudflare R2 + Edge Cache without waking up the Container.
 */
async function tryServeAssetFromR2(
  request: Request,
  env: Env,
  ctx: ExecutionContext
): Promise<Response | null> {
  if (request.method !== "GET" && request.method !== "HEAD") return null;

  const url = new URL(request.url);
  if (!url.pathname.startsWith("/assets/")) return null;

  const cache = caches.default;
  try {
    const cached = await cache.match(request);
    if (cached) return cached;
  } catch {
    // Ignore Cache API lookup errors on unsupported preview contexts.
  }

  const key = decodeURIComponent(url.pathname.slice(1)); // e.g. "assets/forum-abc.js"
  const object = await env.R2.get(key);
  if (!object) return null;

  const isVersioned = url.searchParams.has("v") || /-[a-f0-9]{8}\.(js|css)$/.test(url.pathname);
  const headers = new Headers();
  object.writeHttpMetadata(headers);
  headers.set("ETag", object.httpEtag);
  headers.set(
    "Cache-Control",
    isVersioned ? "public, max-age=31536000, immutable" : "public, max-age=3600, stale-while-revalidate=86400"
  );
  headers.set("X-Forum-Cache", "asset-cache");

  const response = new Response(request.method === "HEAD" ? null : object.body, {
    status: 200,
    headers,
  });

  ctx.waitUntil(cache.put(request, response.clone()).catch(() => {}));
  return response;
}

function isGuestCacheable(request: Request, url: URL): boolean {
  if (request.method !== "GET") return false;
  if (
    url.pathname.startsWith("/admin") ||
    url.pathname.startsWith("/auth/") ||
    url.pathname.startsWith("/internal/") ||
    url.pathname.startsWith("/_cf_internal")
  ) {
    return false;
  }
  if (
    url.searchParams.has("_flarum_auth") ||
    url.searchParams.has("_flarum_linked") ||
    url.searchParams.has("_sso_error") ||
    url.searchParams.has("_auth0_error")
  ) {
    return false;
  }
  const cookie = request.headers.get("Cookie") ?? "";
  if (cookie.includes("flarum_session=") || cookie.includes("flarum_remember=")) return false;
  if (request.headers.has("Authorization")) return false;
  return true;
}

export default {
  async fetch(request: Request, env: Env, ctx: ExecutionContext): Promise<Response> {
    const url = new URL(request.url);

    // Block external calls to internal container endpoints.
    if (url.pathname.startsWith("/_cf_internal/")) {
      return new Response("Forbidden", { status: 403 });
    }

    // Strictly read-only internal summary endpoint for myaccount.vz.gay (0 container wake-up).
    if (url.pathname === "/internal/v1/user-summary") {
      return handleInternalUserSummary(request, env);
    }

    try {
      // 1. Serve assets & avatars directly from Cloudflare R2 at the edge (0 container wake-up!).
      const r2Asset = await tryServeAssetFromR2(request, env, ctx);
      if (r2Asset) return r2Asset;

      // 2. Serve unauthenticated guest reads from Cloudflare Edge Cache to keep Container asleep!
      const guestTtl = Math.max(0, Number.parseInt(env.GUEST_CACHE_TTL_SECONDS ?? "30", 10) || 0);
      const cacheable = guestTtl > 0 && isGuestCacheable(request, url);

      if (cacheable) {
        try {
          const cached = await caches.default.match(request);
          if (cached) {
            const hitHeaders = new Headers(cached.headers);
            hitHeaders.set("X-Forum-Cache", "edge-cache");
            return new Response(cached.body, { status: cached.status, headers: hitHeaders });
          }
        } catch {
          // Ignore Cache API lookup errors on unsupported preview contexts.
        }
      }

      // 3. Forward dynamic / authenticated request to the scale-to-zero Flarum Container DO.
      const id = env.FLARUM_CONTAINER.idFromName("flarum-primary");
      const stub = env.FLARUM_CONTAINER.get(id);
      const response = await stub.fetch(request);

      // Cache public 200 guest responses that do not set cookies or cache-control: no-store.
      if (
        cacheable &&
        response.status === 200 &&
        !response.headers.has("Set-Cookie") &&
        !(response.headers.get("Cache-Control") ?? "").includes("no-store")
      ) {
        const headers = new Headers(response.headers);
        headers.set("Cache-Control", `public, s-maxage=${guestTtl}, stale-while-revalidate=${guestTtl * 2}`);
        headers.set("X-Forum-Cache", "origin");
        const toCache = new Response(response.body, { status: response.status, headers });
        ctx.waitUntil(caches.default.put(request, toCache.clone()).catch(() => {}));
        return toCache;
      }

      return response;
    } catch (err) {
      const message = err instanceof Error ? err.message : String(err);
      const stack = err instanceof Error ? err.stack : undefined;
      const rayId = request.headers.get("cf-ray") ?? undefined;
      console.error(
        JSON.stringify({
          event: "worker_fetch_error",
          method: request.method,
          url: request.url,
          rayId,
          message,
          stack,
        })
      );
      const accept = (request.headers.get("Accept") ?? "").toLowerCase();
      const friendlyMessage =
        "Layanan VZ Forum sedang sibuk atau dalam pemeliharaan. Silakan muat ulang beberapa saat lagi.";
      if (accept.includes("text/html")) {
        return new Response(
          `<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VZ Forum</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:#0f172a;padding:24px}.card{max-width:440px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:28px;text-align:center;box-shadow:0 8px 30px rgba(15,23,42,.06)}h1{margin:0 0 8px;font-size:20px}p{margin:0 0 18px;color:#475569;line-height:1.5;font-size:14px}a{display:inline-block;padding:10px 18px;border-radius:10px;background:#2563eb;color:#fff;text-decoration:none;font-weight:600;font-size:14px}</style></head><body><main class="card"><h1>VZ Forum</h1><p>${friendlyMessage}</p><a href="">Muat Ulang</a></main></body></html>`,
          {
            status: 502,
            headers: {
              "Content-Type": "text/html; charset=utf-8",
              "Cache-Control": "no-store",
            },
          }
        );
      }
      return Response.json(
        {
          error: friendlyMessage,
        },
        {
          status: 502,
          headers: { "Cache-Control": "no-store" },
        }
      );
    }
  },

  /**
   * Smart Cron Trigger: inspects D1 `queue_jobs` directly in the Worker first.
   * Only wakes the Container if there are pending jobs OR on the top of each hour for scheduled maintenance.
   */
  async scheduled(controller: ScheduledController, env: Env): Promise<void> {
    let pendingJobs = 0;
    try {
      const row = await env.DB.prepare(
        "SELECT COUNT(*) AS pending FROM queue_jobs WHERE available_at <= unixepoch()"
      ).first<{ pending: number }>();
      pendingJobs = Number(row?.pending ?? 0);
    } catch {
      // Forum not installed yet (queue_jobs table does not exist) — do NOT wake container.
      return;
    }

    const scheduledMinute = new Date(controller.scheduledTime).getUTCMinutes();
    const isHourlyMaintenance = scheduledMinute === 0;

    if (pendingJobs === 0 && !isHourlyMaintenance) {
      console.log(JSON.stringify({ event: "cron_skipped_idle", pendingJobs }));
      return;
    }

    try {
      console.log(JSON.stringify({ event: "cron_waking_container", pendingJobs, isHourlyMaintenance }));
      const id = env.FLARUM_CONTAINER.idFromName("flarum-primary");
      const stub = env.FLARUM_CONTAINER.get(id);
      const res = await stub.fetch("http://flarum.internal/_cf_internal/cron", { method: "POST" });
      console.log(JSON.stringify({ event: "cron_completed", status: res.status }));
    } catch (err) {
      const message = err instanceof Error ? err.message : String(err);
      console.error(JSON.stringify({ event: "cron_error", message }));
    }
  },
} satisfies ExportedHandler<Env>;
