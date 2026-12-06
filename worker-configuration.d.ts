// Ambient Worker bindings declaration — regenerate with `npm run types` (`wrangler types`).
interface Env {
  FLARUM_CONTAINER: DurableObjectNamespace;
  DB: D1Database;
  R2: R2Bucket;
  KV: KVNamespace;

  // Non-secret vars from wrangler.jsonc
  CONTAINER_SLEEP_AFTER_SECONDS?: string;
  GUEST_CACHE_TTL_SECONDS?: string;
  FLARUM_DEBUG?: string;
  FLARUM_URL?: string;
  FLARUM_AUTO_INSTALL?: string;
  FLARUM_TITLE?: string;
  FLARUM_ADMIN_USER?: string;
  FLARUM_ADMIN_EMAIL?: string;
  FLARUM_MAIL_FROM?: string;
  CF_R2_PUBLIC_URL?: string;

  // Optional Auth0 / OIDC Single Sign-On settings
  AUTH0_DOMAIN?: string;
  AUTH0_CLIENT_ID?: string;
  AUTH0_CLIENT_SECRET?: string;
  AUTH0_BUTTON_LABEL?: string;
  AUTH0_AUTO_REGISTER?: string;
  AUTH0_SCOPES?: string;

  // Optional secrets set via `wrangler secret put`
  FLARUM_ADMIN_PASSWORD?: string;
  RESEND_API_KEY?: string;
}
