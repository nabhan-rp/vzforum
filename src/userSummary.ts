/*
 * Strictly READ-ONLY internal user summary endpoint for myaccount.vz.gay (`vzdashboard`).
 * Executes parameterized SELECT queries directly against D1 (`vz-forum-db`) at the edge
 * without waking `FlarumContainer` or mutating any database state.
 */

export interface ReadOnlyD1PreparedStatement {
  bind(...values: unknown[]): {
    first<T = Record<string, unknown>>(colName?: string): Promise<T | null>;
    all<T = Record<string, unknown>>(): Promise<{ results?: T[] }>;
  };
}

export interface ReadOnlyD1Database {
  prepare(query: string): ReadOnlyD1PreparedStatement;
}

export interface UserSummaryEnv {
  DB: ReadOnlyD1Database;
  INTERNAL_RPC_SECRET?: string;
}

const INTERNAL_HEADERS: Record<string, string> = {
  "Cache-Control": "no-store",
  "X-Robots-Tag": "noindex, nofollow, noarchive",
};

const FORBIDDEN_WRITE_SQL_PATTERN =
  /\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|CREATE|ATTACH|DETACH|PRAGMA|VACUUM|REINDEX|BEGIN|COMMIT|ROLLBACK|SAVEPOINT)\b/i;

/**
 * Constant-time string comparison via SHA-256 Web Crypto digest so differing lengths
 * never leak timing information.
 */
export async function timingSafeEquals(a: string, b: string): Promise<boolean> {
  const encoder = new TextEncoder();
  const [hashA, hashB] = await Promise.all([
    crypto.subtle.digest("SHA-256", encoder.encode(a)),
    crypto.subtle.digest("SHA-256", encoder.encode(b)),
  ]);
  const subtle = crypto.subtle as SubtleCrypto & {
    timingSafeEqual?: (a: BufferSource, b: BufferSource) => boolean;
  };
  if (typeof subtle.timingSafeEqual === "function") {
    return subtle.timingSafeEqual(hashA, hashB);
  }
  const viewA = new Uint8Array(hashA);
  const viewB = new Uint8Array(hashB);
  let diff = 0;
  for (let i = 0; i < viewA.length; i++) {
    diff |= viewA[i] ^ viewB[i];
  }
  return diff === 0;
}

/**
 * Enforces that every D1 query executed on the internal summary route is a single
 * parameterized SELECT statement with an explicit WHERE scope.
 */
export function assertReadOnlySelectSql(sql: string): void {
  const trimmed = sql.trim();
  if (!trimmed) {
    throw new Error("READ_ONLY_SQL_EMPTY");
  }
  if (trimmed.includes(";")) {
    throw new Error("READ_ONLY_SQL_MULTI_STATEMENT_BLOCKED");
  }
  if (!/^SELECT\s+/i.test(trimmed)) {
    throw new Error("READ_ONLY_SQL_ONLY_SELECT_ALLOWED");
  }
  if (FORBIDDEN_WRITE_SQL_PATTERN.test(trimmed)) {
    throw new Error("READ_ONLY_SQL_WRITE_KEYWORD_BLOCKED");
  }
  if (!/\bWHERE\b/i.test(trimmed)) {
    throw new Error("READ_ONLY_SQL_WHERE_REQUIRED");
  }
  if (!trimmed.includes("?")) {
    throw new Error("READ_ONLY_SQL_PARAMETER_REQUIRED");
  }
}

async function safeSelectAll<T>(
  db: ReadOnlyD1Database,
  sql: string,
  params: unknown[]
): Promise<T[]> {
  assertReadOnlySelectSql(sql);
  try {
    const res = await db.prepare(sql).bind(...params).all<T>();
    return Array.isArray(res?.results) ? res.results : [];
  } catch (err) {
    const msg = (err instanceof Error ? err.message : String(err)).toLowerCase();
    if (msg.includes("no such table")) {
      return [];
    }
    throw err;
  }
}

async function safeSelectFirst<T>(
  db: ReadOnlyD1Database,
  sql: string,
  params: unknown[]
): Promise<T | null> {
  assertReadOnlySelectSql(sql);
  try {
    return await db.prepare(sql).bind(...params).first<T>();
  } catch (err) {
    const msg = (err instanceof Error ? err.message : String(err)).toLowerCase();
    if (msg.includes("no such table")) {
      return null;
    }
    throw err;
  }
}

function buildPlaceholders(count: number): string {
  return Array.from({ length: count }, () => "?").join(", ");
}

function addEmailWithVzAliases(target: Set<string>, raw: string | null): void {
  const clean = (raw ?? "").trim().toLowerCase();
  if (!clean || !clean.includes("@")) return;
  target.add(clean);
  const atIndex = clean.lastIndexOf("@");
  const local = clean.slice(0, atIndex);
  const domain = clean.slice(atIndex + 1);
  if (local && (domain === "vz.gay" || domain === "imy.li")) {
    target.add(`${local}@vz.gay`);
    target.add(`${local}@imy.li`);
  }
}

export function buildCandidateIdentities(headers: Headers): {
  subs: string[];
  emails: string[];
} {
  const subSet = new Set<string>();
  const vzSub = (headers.get("X-VZ-User-Sub") ?? "").trim();
  const legacySub = (headers.get("X-VZ-Legacy-Sub") ?? "").trim();
  if (vzSub) subSet.add(vzSub);
  if (legacySub) subSet.add(legacySub);

  const emailSet = new Set<string>();
  addEmailWithVzAliases(emailSet, headers.get("X-VZ-User-Email"));
  addEmailWithVzAliases(emailSet, headers.get("X-VZ-Mail"));
  addEmailWithVzAliases(emailSet, headers.get("X-VZ-User-VzMail"));

  return {
    subs: Array.from(subSet),
    emails: Array.from(emailSet),
  };
}

export function toUtcIsoTimestamp(raw: unknown): string | null {
  if (typeof raw === "number" && Number.isFinite(raw) && raw > 0) {
    const ms = raw < 1_000_000_000_000 ? raw * 1000 : raw;
    const d = new Date(ms);
    return Number.isFinite(d.getTime()) ? d.toISOString() : null;
  }
  if (typeof raw !== "string") return null;
  const trimmed = raw.trim();
  if (!trimmed) return null;

  if (/^\d+$/.test(trimmed)) {
    const num = Number(trimmed);
    if (!Number.isFinite(num) || num <= 0) return null;
    const ms = num < 1_000_000_000_000 ? num * 1000 : num;
    const d = new Date(ms);
    return Number.isFinite(d.getTime()) ? d.toISOString() : null;
  }

  // SQLite / Laravel Carbon stores UTC timestamps like "2026-12-16 10:00:00"
  const normalized = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/.test(trimmed)
    ? `${trimmed.replace(" ", "T")}Z`
    : trimmed;

  const ms = Date.parse(normalized);
  if (!Number.isFinite(ms)) return null;
  return new Date(ms).toISOString();
}

export function latestIsoTimestamp(candidates: unknown[]): string | null {
  let latestMs = -Infinity;
  let latestIso: string | null = null;
  for (const candidate of candidates) {
    const iso = toUtcIsoTimestamp(candidate);
    if (!iso) continue;
    const ms = Date.parse(iso);
    if (Number.isFinite(ms) && ms > latestMs) {
      latestMs = ms;
      latestIso = iso;
    }
  }
  return latestIso;
}

interface MatchedForumUserRow {
  id: number | string;
  last_seen_at?: string | number | null;
}

interface CountActivityRow {
  total: number | string | null;
  last_at: string | number | null;
}

async function resolveMatchedForumUsers(
  db: ReadOnlyD1Database,
  subs: string[],
  emails: string[]
): Promise<MatchedForumUserRow[]> {
  if (emails.length > 0 && subs.length > 0) {
    const emailPlaceholders = buildPlaceholders(emails.length);
    const subPlaceholders = buildPlaceholders(subs.length);
    return safeSelectAll<MatchedForumUserRow>(
      db,
      `SELECT DISTINCT u.id AS id, u.last_seen_at AS last_seen_at
       FROM users u
       LEFT JOIN login_providers lp ON lp.user_id = u.id
       WHERE LOWER(u.email) IN (${emailPlaceholders})
          OR lp.identifier IN (${subPlaceholders})`,
      [...emails, ...subs]
    );
  }

  if (emails.length > 0) {
    const emailPlaceholders = buildPlaceholders(emails.length);
    return safeSelectAll<MatchedForumUserRow>(
      db,
      `SELECT id, last_seen_at
       FROM users
       WHERE LOWER(email) IN (${emailPlaceholders})`,
      emails
    );
  }

  if (subs.length > 0) {
    const subPlaceholders = buildPlaceholders(subs.length);
    return safeSelectAll<MatchedForumUserRow>(
      db,
      `SELECT DISTINCT u.id AS id, u.last_seen_at AS last_seen_at
       FROM users u
       INNER JOIN login_providers lp ON lp.user_id = u.id
       WHERE lp.identifier IN (${subPlaceholders})`,
      subs
    );
  }

  return [];
}

/**
 * Handles `GET /internal/v1/user-summary` for `myaccount.vz.gay`.
 */
export async function handleInternalUserSummary(
  request: Request,
  env: UserSummaryEnv
): Promise<Response> {
  if (request.method !== "GET") {
    return Response.json(
      { ok: false, error: "METHOD_NOT_ALLOWED" },
      { status: 405, headers: INTERNAL_HEADERS }
    );
  }

  const expectedSecret = (env.INTERNAL_RPC_SECRET ?? "").trim();
  if (!expectedSecret) {
    return Response.json(
      { ok: false, error: "INTERNAL_RPC_NOT_CONFIGURED" },
      { status: 503, headers: INTERNAL_HEADERS }
    );
  }

  const providedSecret = (request.headers.get("X-VZ-Internal-Secret") ?? "").trim();
  if (!providedSecret || !(await timingSafeEquals(expectedSecret, providedSecret))) {
    return Response.json(
      { ok: false, error: "UNAUTHORIZED" },
      { status: 401, headers: INTERNAL_HEADERS }
    );
  }

  const { subs, emails } = buildCandidateIdentities(request.headers);
  if (subs.length === 0 && emails.length === 0) {
    return Response.json(
      { ok: false, error: "MISSING_USER_IDENTITY" },
      { status: 400, headers: INTERNAL_HEADERS }
    );
  }

  const matchedUsers = await resolveMatchedForumUsers(env.DB, subs, emails);
  const userIds = Array.from(
    new Set(
      matchedUsers
        .map((row) => Number(row.id))
        .filter((id) => Number.isFinite(id) && id > 0)
    )
  );

  let discussionsCount = 0;
  let repliesCount = 0;
  let discLastAt: string | number | null = null;
  let replyLastAt: string | number | null = null;

  if (userIds.length > 0) {
    const idPlaceholders = buildPlaceholders(userIds.length);
    const [discRow, replyRow] = await Promise.all([
      safeSelectFirst<CountActivityRow>(
        env.DB,
        `SELECT COUNT(*) AS total, MAX(created_at) AS last_at
         FROM discussions
         WHERE user_id IN (${idPlaceholders}) AND hidden_at IS NULL`,
        userIds
      ),
      safeSelectFirst<CountActivityRow>(
        env.DB,
        `SELECT COUNT(*) AS total, MAX(COALESCE(p.edited_at, p.created_at)) AS last_at
         FROM posts p
         LEFT JOIN discussions d ON d.id = p.discussion_id
         WHERE p.user_id IN (${idPlaceholders})
           AND p.type = 'comment'
           AND p.hidden_at IS NULL
           AND (d.id IS NULL OR d.hidden_at IS NULL)
           AND COALESCE(p.number, 0) != 1
           AND (d.first_post_id IS NULL OR p.id != d.first_post_id)`,
        userIds
      ),
    ]);

    discussionsCount = Math.max(0, Number(discRow?.total ?? 0) || 0);
    repliesCount = Math.max(0, Number(replyRow?.total ?? 0) || 0);
    discLastAt = discRow?.last_at ?? null;
    replyLastAt = replyRow?.last_at ?? null;
  }

  const itemCount = discussionsCount + repliesCount;
  const lastActivityAt = latestIsoTimestamp([
    discLastAt,
    replyLastAt,
    ...matchedUsers.map((u) => u.last_seen_at),
  ]);

  let headline: string;
  let summaryEn: string;
  if (discussionsCount > 0 && repliesCount > 0) {
    headline = `${discussionsCount} diskusi & ${repliesCount} balasan komunitas`;
    summaryEn = `${discussionsCount} discussions & ${repliesCount} community replies`;
  } else if (discussionsCount > 0) {
    headline = `${discussionsCount} diskusi dibuat di komunitas`;
    summaryEn = `${discussionsCount} discussions started in community`;
  } else if (repliesCount > 0) {
    headline = `${repliesCount} balasan diskusi komunitas`;
    summaryEn = `${repliesCount} community forum replies`;
  } else if (userIds.length > 0) {
    headline = "Akun terhubung · belum ada diskusi atau balasan";
    summaryEn = "Account linked · no discussions or replies yet";
  } else {
    headline = "Belum ada diskusi atau balasan di komunitas";
    summaryEn = "No forum discussions or replies yet";
  }

  return Response.json(
    {
      serviceId: "vzforum",
      status: "active",
      hasActivity: itemCount > 0,
      headline,
      summaryId: headline,
      summaryEn,
      itemCount,
      lastActivityAt,
      highlights: [
        {
          label: "Diskusi dibuat",
          labelId: "Diskusi dibuat",
          labelEn: "Discussions started",
          value: String(discussionsCount),
        },
        {
          label: "Balasan forum",
          labelId: "Balasan forum",
          labelEn: "Forum replies",
          value: String(repliesCount),
        },
      ],
    },
    {
      status: 200,
      headers: INTERNAL_HEADERS,
    }
  );
}
