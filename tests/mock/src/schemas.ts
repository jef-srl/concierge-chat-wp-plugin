import { z } from "zod";

const DAY = 86_400_000;

/**
 * Istante in millisecondi in cui il plugin ha iniziato a leggere il contenuto. Una data futura
 * bloccherebbe il documento: tutte le versioni successive risulterebbero più vecchie.
 */
const versionSchema = z
  .number()
  .int()
  .min(1)
  .refine((version) => version <= Date.now() + DAY, "clock_ahead");

/** Corpo di PUT /v1/documents/{id}: un contenuto WordPress già renderizzato. */
export const documentSchema = z.object({
  id: z.string().min(1).max(200),
  version: versionSchema,
  type: z.string().min(1),
  type_label: z.string(),
  status: z.string().min(1),
  language: z.string().min(2),
  /** Uguale per tutte le versioni in lingua dello stesso contenuto. */
  translation_group: z.string().min(1),
  url: z.url(),
  title: z.string(),
  name: z.string(),
  excerpt: z.string(),
  published_at: z.iso.datetime().nullable(),
  modified_at: z.iso.datetime().nullable(),
  /** Contenuto renderizzato. Il testo lo ricava il servizio. */
  content: z.object({ html: z.string() }),
  taxonomies: z.array(
    z.object({
      name: z.string(),
      label: z.string(),
      terms: z.array(
        z.object({
          id: z.number().int(),
          slug: z.string(),
          name: z.string(),
          parent: z.number().int().nullable(),
          /** Nomi dalla radice al termine: il termine padre può non essere assegnato al post. */
          path: z.array(z.string()).min(1),
        }),
      ),
    }),
  ),
  /** Custom field per nome. Un campo con più valori arriva come array. */
  fields: z.record(z.string(), z.unknown()),
});

/** Parametri di DELETE /v1/documents/{id}. */
export const removalSchema = z.object({ version: z.coerce.number().pipe(versionSchema) });

/** Corpo di PUT /v1/config. */
export const configSchema = z.object({
  prompts: z.object({ site: z.string(), answers: z.string() }),
  /** Tipi di contenuto nella knowledge, con il prompt che spiega cosa rappresentano. */
  content_types: z.array(z.object({ name: z.string(), label: z.string(), prompt: z.string() })),
  /** Modello che risponde. Se manca o non è disponibile, vale il primo di `models` nella licenza. */
  model: z.string().max(100).optional(),
});

/** Corpo di PUT /v1/taxonomies: definizioni delle tassonomie usate nei documenti. */
export const taxonomiesSchema = z.object({
  taxonomies: z.array(
    z.object({
      name: z.string().min(1),
      label: z.string(),
      singular_label: z.string(),
      description: z.string(),
      hierarchical: z.boolean(),
      content_types: z.array(z.string()),
    }),
  ),
});

/** Corpo di PUT /v1/widget-config. Campi provvisori, da definire con Aidapt. */
export const widgetConfigSchema = z.object({
  title: z.string().max(80),
  welcome_message: z.string().max(500),
  input_placeholder: z.string().max(80),
  primary_color: z.string().regex(/^#[0-9a-f]{6}$/i),
  suggested_questions: z.array(z.string().min(1).max(200)).max(5),
});

/** Parametri di GET /v1/chats e GET /v1/insights. */
export const periodSchema = z.object({ days: z.coerce.number().int().min(1).optional() });
export const chatsSchema = periodSchema.extend({
  limit: z.coerce.number().int().min(1).max(100).default(50),
  cursor: z.string().optional(),
});

/** Corpo di POST /v1/evaluations: pochi esempi di un tipo di contenuto. */
export const evaluationSchema = z.object({
  type: z.string().min(1),
  prompt: z.string(),
  documents: z.array(documentSchema).min(1).max(3),
});

/** Corpo di POST /chat/v1/messages. */
export const messageSchema = z.object({
  public_key: z.string().min(1).max(100),
  session_id: z.string().max(100).nullish(),
  message: z.string().trim().min(1).max(1000),
  language: z.string().max(20).nullish(),
});

export type KnowledgeDocument = z.infer<typeof documentSchema>;
export type SiteConfig = z.infer<typeof configSchema>;
export type Taxonomy = z.infer<typeof taxonomiesSchema>["taxonomies"][number];
export type WidgetConfig = z.infer<typeof widgetConfigSchema>;
