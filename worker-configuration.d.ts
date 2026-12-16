// Ambient Worker bindings declaration — regenerate with `npm run types` (`wrangler types`).
interface Env {
  FLARUM_CONTAINER: DurableObjectNamespace;
  DB: D1Database;
  R2: R2Bucket;
  KV: KVNamespace;
  SEND_EMAIL?: {
    send(message: {
      from: string;
      to: string | string[];
      subject: string;
      text?: string;
      html?: string;
      replyTo?: string;
    }): Promise<{ messageId?: string } | void>;
  };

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

  // VZ Accounts OIDC & ecosystem settings
  VZ_ACCOUNTS_ISSUER?: string;
  VZ_OIDC_CLIENT_ID?: string;
  VZ_OIDC_CLIENT_SECRET?: string;
  VZ_OIDC_SCOPES?: string;
  VZ_OIDC_AUTO_REGISTER?: string;
  VZ_OIDC_BUTTON_LABEL?: string;
  VZ_OIDC_REDIRECT_URI?: string;
  VZ_MYACCOUNT_URL?: string;

  // Legacy Auth0 / OIDC Single Sign-On compatibility settings
  AUTH0_DOMAIN?: string;
  AUTH0_CLIENT_ID?: string;
  AUTH0_CLIENT_SECRET?: string;
  AUTH0_BUTTON_LABEL?: string;
  AUTH0_AUTO_REGISTER?: string;
  AUTH0_SCOPES?: string;

  // Optional secrets set via `wrangler secret put`
  INTERNAL_RPC_SECRET?: string;
  FLARUM_ADMIN_PASSWORD?: string;
  RESEND_API_KEY?: string;
}
