import test from "node:test";
import assert from "node:assert/strict";
import {
  assertReadOnlySelectSql,
  buildCandidateIdentities,
  handleInternalUserSummary,
} from "../src/userSummary.ts";

function createMockDb({
  users = [],
  discussionsRow = { total: 0, last_at: null },
  repliesRow = { total: 0, last_at: null },
  missingTables = false,
} = {}) {
  const queries = [];
  return {
    queries,
    db: {
      prepare(sql) {
        return {
          bind(...params) {
            queries.push({ sql, params });
            return {
              async all() {
                if (missingTables) {
                  throw new Error("D1_ERROR: no such table: users");
                }
                if (sql.includes("FROM users")) {
                  return { results: users };
                }
                return { results: [] };
              },
              async first() {
                if (missingTables) {
                  throw new Error("D1_ERROR: no such table: discussions");
                }
                if (sql.includes("FROM discussions")) {
                  return discussionsRow;
                }
                if (sql.includes("FROM posts p")) {
                  return repliesRow;
                }
                return null;
              },
            };
          },
        };
      },
    },
  };
}

test("rejects non-GET requests with 405", async () => {
  const { db } = createMockDb();
  const req = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "POST",
    headers: { "X-VZ-Internal-Secret": "top-secret" },
  });
  const res = await handleInternalUserSummary(req, {
    DB: db,
    INTERNAL_RPC_SECRET: "top-secret",
  });
  assert.equal(res.status, 405);
  assert.deepEqual(await res.json(), { ok: false, error: "METHOD_NOT_ALLOWED" });
});

test("returns 503 when INTERNAL_RPC_SECRET is missing", async () => {
  const { db } = createMockDb();
  const req = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
    headers: { "X-VZ-Internal-Secret": "anything" },
  });
  const res = await handleInternalUserSummary(req, { DB: db });
  assert.equal(res.status, 503);
  assert.deepEqual(await res.json(), { ok: false, error: "INTERNAL_RPC_NOT_CONFIGURED" });
});

test("rejects invalid or missing X-VZ-Internal-Secret with 401", async () => {
  const { db } = createMockDb();
  const reqMissing = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
  });
  const resMissing = await handleInternalUserSummary(reqMissing, {
    DB: db,
    INTERNAL_RPC_SECRET: "expected-secret",
  });
  assert.equal(resMissing.status, 401);

  const reqWrong = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
    headers: { "X-VZ-Internal-Secret": "wrong-secret" },
  });
  const resWrong = await handleInternalUserSummary(reqWrong, {
    DB: db,
    INTERNAL_RPC_SECRET: "expected-secret",
  });
  assert.equal(resWrong.status, 401);
});

test("returns 400 when all identity headers are empty", async () => {
  const { db } = createMockDb();
  const req = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
    headers: { "X-VZ-Internal-Secret": "expected-secret" },
  });
  const res = await handleInternalUserSummary(req, {
    DB: db,
    INTERNAL_RPC_SECRET: "expected-secret",
  });
  assert.equal(res.status, 400);
  assert.deepEqual(await res.json(), { ok: false, error: "MISSING_USER_IDENTITY" });
});

test("returns exact contract JSON with read-only D1 counts and ISO timestamp", async () => {
  const { db, queries } = createMockDb({
    users: [{ id: 42, last_seen_at: "2026-12-15 08:00:00" }],
    discussionsRow: { total: 4, last_at: "2026-12-14 12:30:00" },
    repliesRow: { total: 19, last_at: "2026-12-16 09:45:00" },
  });

  const req = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
    headers: {
      "X-VZ-Internal-Secret": "expected-secret",
      "X-VZ-User-Sub": "vzu_123",
      "X-VZ-Legacy-Sub": "auth0|legacy-123",
      "X-VZ-User-Email": "User@Example.com",
      "X-VZ-Mail": "alice@imy.li",
    },
  });

  const res = await handleInternalUserSummary(req, {
    DB: db,
    INTERNAL_RPC_SECRET: "expected-secret",
  });
  assert.equal(res.status, 200);
  assert.equal(res.headers.get("Cache-Control"), "no-store");

  const payload = await res.json();
  assert.equal(payload.serviceId, "vzforum");
  assert.equal(payload.status, "active");
  assert.equal(payload.hasActivity, true);
  assert.equal(payload.headline, "4 diskusi & 19 balasan komunitas");
  assert.equal(payload.itemCount, 23);
  assert.equal(payload.lastActivityAt, "2026-12-16T09:45:00.000Z");
  assert.deepEqual(payload.highlights, [
    {
      label: "Diskusi dibuat",
      labelId: "Diskusi dibuat",
      labelEn: "Discussions started",
      value: "4",
    },
    {
      label: "Balasan forum",
      labelId: "Balasan forum",
      labelEn: "Forum replies",
      value: "19",
    },
  ]);

  assert.equal(queries.length, 3);
  for (const q of queries) {
    assert.doesNotThrow(() => assertReadOnlySelectSql(q.sql));
  }
  assert.ok(queries[0].params.includes("user@example.com"));
  assert.ok(queries[0].params.includes("alice@imy.li"));
  assert.ok(queries[0].params.includes("alice@vz.gay"));
  assert.ok(queries[0].params.includes("vzu_123"));
  assert.ok(queries[0].params.includes("auth0|legacy-123"));
});

test("returns zero counts gracefully when Flarum tables do not exist yet", async () => {
  const { db } = createMockDb({ missingTables: true });
  const req = new Request("https://forum.vz.gay/internal/v1/user-summary", {
    method: "GET",
    headers: {
      "X-VZ-Internal-Secret": "expected-secret",
      "X-VZ-User-Email": "member@vz.gay",
    },
  });

  const res = await handleInternalUserSummary(req, {
    DB: db,
    INTERNAL_RPC_SECRET: "expected-secret",
  });
  assert.equal(res.status, 200);
  const payload = await res.json();
  assert.equal(payload.serviceId, "vzforum");
  assert.equal(payload.status, "active");
  assert.equal(payload.hasActivity, false);
  assert.equal(payload.itemCount, 0);
  assert.equal(payload.lastActivityAt, null);
});

test("buildCandidateIdentities expands @vz.gay and @imy.li aliases", () => {
  const headers = new Headers({
    "X-VZ-User-Sub": "vzu_abc",
    "X-VZ-User-Email": "Admin@VZ.GAY",
    "X-VZ-Mail": "admin@imy.li",
  });
  const ids = buildCandidateIdentities(headers);
  assert.deepEqual(ids.subs, ["vzu_abc"]);
  assert.deepEqual(ids.emails, ["admin@vz.gay", "admin@imy.li"]);
});

test("assertReadOnlySelectSql blocks mutations, multi-statements, and unparameterized SQL", () => {
  assert.throws(() => assertReadOnlySelectSql("DELETE FROM users WHERE id = ?"));
  assert.throws(() => assertReadOnlySelectSql("SELECT * FROM users WHERE id = 1; DROP TABLE users"));
  assert.throws(() => assertReadOnlySelectSql("SELECT * FROM users"));
  assert.throws(() => assertReadOnlySelectSql("SELECT * FROM users WHERE id = 1"));
  assert.doesNotThrow(() => assertReadOnlySelectSql("SELECT id FROM users WHERE email = ?"));
});
