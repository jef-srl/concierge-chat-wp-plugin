import { Hono, type MiddlewareHandler } from "hono";
import type { Env } from "./api.ts";
import { fail, invalid } from "./errors.ts";
import { chatsSchema, periodSchema } from "./schemas.ts";
import type { Chat, Feature, License } from "./store.ts";

const DAY = 86_400_000;

/** Blocca le chiamate di una funzione che il piano non comprende. */
function requires(id: Feature["id"]): MiddlewareHandler<Env> {
  return async (c, next) => {
    const feature = c.get("license").features.find((item) => item.id === id);
    if (feature?.enabled) return next();
    return fail(c, 403, "feature_not_enabled", "The plan does not include this feature.");
  };
}

function lastAt(chat: Chat): string {
  return chat.messages.at(-1)?.created_at ?? "";
}

/** Chat del periodo, dalla più recente. Oltre il limite del piano non si leggono. */
function recent(license: License, days = license.retentionDays): Chat[] {
  const from = new Date(Date.now() - Math.min(days, license.retentionDays) * DAY).toISOString();
  return [...license.chats.values()]
    .filter((chat) => lastAt(chat) >= from)
    .sort((a, b) => lastAt(b).localeCompare(lastAt(a)));
}

function summary(chat: Chat) {
  return {
    id: chat.id,
    language: chat.language,
    started_at: chat.messages[0]?.created_at,
    last_message_at: lastAt(chat),
    message_count: chat.messages.length,
    first_question: chat.messages[0]?.text,
  };
}

/** Ultime chat e testo completo di ognuna. */
export function chats() {
  const api = new Hono<Env>();
  api.use(requires("chat_history"));

  api.get("/", (c) => {
    const parsed = chatsSchema.safeParse(c.req.query());
    if (!parsed.success) return invalid(c, "invalid_query", parsed.error);
    const { days, limit, cursor } = parsed.data;
    const license = c.get("license");
    const all = recent(license, days);
    const previous = all.findIndex((chat) => chat.id === cursor);
    if (cursor && previous < 0) return fail(c, 422, "invalid_query", "cursor: no longer valid");
    const page = all.slice(previous + 1, previous + 1 + limit);
    return c.json({
      retention_days: license.retentionDays,
      total: all.length,
      chats: page.map(summary),
      next_cursor: previous + 1 + limit < all.length ? page.at(-1)?.id : null,
    });
  });

  api.get("/:id", (c) => {
    const chat = recent(c.get("license")).find((item) => item.id === c.req.param("id"));
    if (!chat) return fail(c, 404, "chat_not_found", "Chat not found.");
    return c.json({ ...summary(chat), messages: chat.messages });
  });

  return api;
}

function ranking(values: string[]) {
  const counts = new Map<string, number>();
  for (const value of values) counts.set(value, (counts.get(value) ?? 0) + 1);
  return [...counts].sort((a, b) => b[1] - a[1]).slice(0, 10);
}

/**
 * Domande e argomenti più frequenti. Il mock raggruppa le domande scritte allo stesso modo e usa
 * come argomenti i titoli delle pagine citate; il backend reale raggruppa per significato.
 */
export function insights() {
  const api = new Hono<Env>();
  api.use(requires("chat_insights"));

  api.get("/", (c) => {
    const parsed = periodSchema.safeParse(c.req.query());
    if (!parsed.success) return invalid(c, "invalid_query", parsed.error);
    const license = c.get("license");
    const days = Math.min(parsed.data.days ?? license.retentionDays, license.retentionDays);
    const messages = recent(license, days).flatMap((chat) => chat.messages);
    const questions = messages.filter((item) => item.role === "user");
    const titles = messages.flatMap((item) => item.sources.map((source) => source.title));
    return c.json({
      days,
      questions: ranking(questions.map((item) => item.text.trim().toLowerCase())).map(([text, count]) => ({
        text,
        count,
      })),
      topics: ranking(titles).map(([name, count]) => ({ name, count })),
    });
  });

  return api;
}
