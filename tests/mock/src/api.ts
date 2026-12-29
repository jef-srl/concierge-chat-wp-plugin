import { isDeepStrictEqual } from "node:util";
import { type Context, Hono } from "hono";
import { fail, invalid } from "./errors.ts";
import { chats, insights } from "./history.ts";
import { assess, measure, worst } from "./measure.ts";
import {
  configSchema,
  documentSchema,
  evaluationSchema,
  removalSchema,
  taxonomiesSchema,
  widgetConfigSchema,
} from "./schemas.ts";
import type { License, Store, StoredDocument } from "./store.ts";

export type Env = { Variables: { license: License } };

/** Indirizzo dei file della chat, senza barra finale: il server locale del widget, se non è indicato. */
const WIDGET_URL = process.env.WIDGET_URL ?? "http://localhost:8788";

/** Modelli tra cui scegliere. Il primo è quello predefinito. */
const MODELS = [
  { id: "gpt-oss", name: "gpt-oss-120b", eu_only: true },
  { id: "claude", name: "Claude Haiku 5.5", eu_only: true },
  { id: "gpt-luna", name: "GPT-6 Luna", eu_only: false },
];

/** Legge il JSON senza lanciare: un corpo non valido diventa un errore 422. */
export async function body(c: Context): Promise<unknown> {
  return c.req.json().catch(() => null);
}

export function origin(url: string): string | null {
  return URL.canParse(url) ? new URL(url).origin : null;
}

function month() {
  const now = new Date();
  const at = (offset: number) => new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset, 1)).toISOString();
  return { period_start: at(0), period_end: at(1) };
}

/** Stato dell'indicizzazione. Nel mock è immediata, quindi non è mai queued o failed. */
function indexState({ indexedAt }: StoredDocument) {
  return { status: "indexed", indexed_at: indexedAt, error: null };
}

/** Quantità e peso di ciò che è davvero nella knowledge, per tipo e in totale. */
function stats(license: License) {
  const byType = new Map<string, { documents: number; tokens: number; bytes: number }>();
  const all = { documents: 0, tokens: 0, bytes: 0 };
  let last: string | null = null;
  for (const { doc, indexedAt } of license.documents.values()) {
    if (!last || indexedAt > last) last = indexedAt;
    const size = measure(doc);
    const type = byType.get(doc.type) ?? { documents: 0, tokens: 0, bytes: 0 };
    for (const sum of [type, all]) {
      sum.documents += 1;
      sum.tokens += size.tokens;
      sum.bytes += size.bytes;
    }
    byType.set(doc.type, type);
  }
  return {
    ...all,
    by_status: { queued: 0, indexed: all.documents, failed: 0 },
    by_type: [...byType].map(([type, sums]) => ({ type, ...sums })),
    last_indexed_at: last,
  };
}

/** API da server a server, chiamate dal plugin con il codice di licenza. */
export function pluginApi(store: Store) {
  const api = new Hono<Env>();

  api.use(async (c, next) => {
    // Come il backend: X-Concierge-License ha la precedenza, Bearer resta per le chiamate dirette.
    const key = c.req.header("X-Concierge-License") || c.req.header("Authorization")?.match(/^Bearer (.+)$/)?.[1];
    if (!key) return fail(c, 401, "license_missing", "License key is missing.");
    const license = store.byKey(key);
    if (!license) return fail(c, 401, "license_invalid", "License key does not exist.");

    const site = origin(c.req.header("X-Concierge-Site") ?? "");
    if (!site) return fail(c, 400, "site_missing", "Header X-Concierge-Site is missing or is not a URL.");
    license.site ??= site;
    if (license.site !== site) {
      return fail(c, 403, "site_mismatch", "License is already in use on another site.");
    }
    c.set("license", license);

    // Stato e statistiche si leggono sempre, così il plugin spiega perché la licenza non funziona.
    // Si può sempre anche eliminare: ciò che il sito depubblica non deve restare nella knowledge.
    const allowed = c.req.method === "DELETE" || /\/(license|stats)$/.test(c.req.path);
    if (license.status !== "active" && !allowed) {
      const message = license.status === "expired" ? "License has expired." : "License is suspended.";
      return fail(c, 403, `license_${license.status}`, message);
    }
    return next();
  });

  api.get("/license", (c) => {
    const license = c.get("license");
    return c.json({
      status: license.status,
      plan: license.plan,
      expires_at: license.expiresAt,
      site: license.site,
      usage: {
        ...month(),
        documents: { used: license.documents.size, limit: license.limits.documents },
        analyses: {
          used: license.analyses,
          limit: license.limits.analyses,
          bonus: license.bonus,
        },
        chat_queries: { used: license.queries, limit: license.limits.queries },
      },
      features: license.features,
      models: MODELS,
      // Provvisorio e fuori dal contratto: serve allo shortcode della demo.
      widget: {
        public_key: license.publicKey,
        script_url: `${WIDGET_URL}/widget/v1/chat.js`,
      },
    });
  });

  api.get("/stats", (c) => c.json(stats(c.get("license"))));

  api.put("/config", async (c) => {
    const parsed = configSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_config", parsed.error);
    c.get("license").config = parsed.data;
    return c.json(parsed.data);
  });

  api.get("/config", (c) => c.json(c.get("license").config));

  api.put("/widget-config", async (c) => {
    const parsed = widgetConfigSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_widget_config", parsed.error);
    c.get("license").widgetConfig = parsed.data;
    return c.json(parsed.data);
  });

  api.get("/widget-config", (c) => c.json(c.get("license").widgetConfig));

  // L'elenco inviato sostituisce per intero il precedente.
  api.put("/taxonomies", async (c) => {
    const parsed = taxonomiesSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_taxonomies", parsed.error);
    c.get("license").taxonomies = parsed.data.taxonomies;
    return c.json(parsed.data);
  });

  api.get("/taxonomies", (c) => c.json({ taxonomies: c.get("license").taxonomies }));

  api.route("/chats", chats());
  api.route("/insights", insights());

  // Valuta gli esempi senza salvarli e senza consumare il piano.
  api.post("/evaluations", async (c) => {
    const parsed = evaluationSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_evaluation", parsed.error);
    const { type, documents } = parsed.data;
    const samples = documents.map(assess);
    return c.json({ type, rating: worst(samples.map((sample) => sample.rating)), samples });
  });

  api.get("/documents", (c) => {
    const documents = [...c.get("license").documents.values()].map((stored) => {
      const { id, type, title, url, modified_at } = stored.doc;
      return { id, type, title, url, modified_at, index: indexState(stored) };
    });
    return c.json({ total: documents.length, documents });
  });

  // Hono usa la stessa funzione per HEAD, senza inviare il corpo.
  api.get("/documents/:id", (c) => {
    const found = c.get("license").documents.get(c.req.param("id"));
    if (!found) return fail(c, 404, "document_not_found", "Document not found.");
    const index = indexState(found);
    c.header("X-Concierge-Index-Status", index.status);
    return c.json({ ...found.doc, index });
  });

  api.put("/documents/:id", async (c) => {
    const license = c.get("license");
    const id = c.req.param("id");
    const parsed = documentSchema.safeParse(await body(c));
    if (!parsed.success) return invalid(c, "invalid_document", parsed.error);
    if (parsed.data.id !== id) {
      return fail(c, 422, "invalid_document", "id: mismatch", [{ field: "id", code: "mismatch" }]);
    }
    const { version } = parsed.data;
    const known = license.documents.get(id);
    if (version < (known?.doc.version ?? license.removed.get(id) ?? 0)) {
      return c.json({ id, status: "superseded", ...measure(parsed.data) });
    }
    if (known && isDeepStrictEqual({ ...known.doc, version }, parsed.data)) {
      known.doc.version = version;
      return c.json({ id, status: "unchanged", ...measure(parsed.data) });
    }
    if (!known && license.documents.size >= license.limits.documents) {
      return fail(c, 402, "quota_exceeded", "Plan document limit reached.");
    }
    license.documents.set(id, { doc: parsed.data, indexedAt: new Date().toISOString() });
    // Prima le analisi del mese, poi il bonus. Finite entrambe, il documento si aggiorna lo stesso.
    if (license.analyses < license.limits.analyses) license.analyses += 1;
    else if (license.bonus > 0) license.bonus -= 1;
    // 202: il backend reale indicizza in modo asincrono.
    return c.json({ id, status: "queued", ...measure(parsed.data) }, 202);
  });

  api.delete("/documents/:id", (c) => {
    const license = c.get("license");
    const id = c.req.param("id");
    const parsed = removalSchema.safeParse(c.req.query());
    if (!parsed.success) return invalid(c, "invalid_query", parsed.error);
    const { version } = parsed.data;
    const known = license.documents.get(id);
    if (known && version < known.doc.version) return c.json({ id, status: "superseded" });
    license.removed.set(id, Math.max(version, license.removed.get(id) ?? 0));
    return license.documents.delete(id)
      ? c.json({ id, status: "deleted" })
      : fail(c, 404, "document_not_found", "Document not found.");
  });

  return api;
}
