import { Hono } from "hono";
import { cors } from "hono/cors";
import { answer } from "./answer.ts";
import { body, origin } from "./api.ts";
import { fail, invalid } from "./errors.ts";
import { messageSchema } from "./schemas.ts";
import type { Store } from "./store.ts";

/**
 * API usate dal widget, che sta in jef-srl/concierge-chat. Provvisorie: manca il captcha.
 * Le conversazioni alimentano GET /v1/chats.
 */
export function chatApi(store: Store) {
  const api = new Hono();
  // L'origine si confronta con il sito della licenza dentro la richiesta.
  api.use(cors({ origin: "*", allowMethods: ["POST"], allowHeaders: ["Content-Type", "x-amz-content-sha256"] }));

  api.post("/messages", async (c) => {
    const parsed = messageSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_message", parsed.error);
    const { public_key, session_id, message, language } = parsed.data;

    const license = store.byPublicKey(public_key);
    if (license?.status !== "active") {
      return fail(c, 403, "chat_unavailable", "Chat is not available.");
    }
    if (!license.site || origin(c.req.header("Origin") ?? "") !== license.site) {
      return fail(c, 403, "origin_not_allowed", "Origin is not allowed.");
    }

    if (license.queries >= license.limits.queries) {
      return fail(c, 402, "quota_exceeded", "Monthly query limit reached.");
    }
    license.queries += 1;
    const chat = store.chat(license, session_id, language);
    const reply = answer(license, message);
    const created_at = new Date().toISOString();
    chat.messages.push(
      { role: "user", text: message, sources: [], created_at },
      { role: "assistant", text: reply.answer, sources: reply.sources, created_at },
    );
    return c.json({ session_id: chat.id, ...reply });
  });

  return api;
}
