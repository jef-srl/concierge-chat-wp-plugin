import { randomUUID } from "node:crypto";
import type { KnowledgeDocument, SiteConfig, Taxonomy, WidgetConfig } from "./schemas.ts";

export type LicenseStatus = "active" | "expired" | "suspended";

/** Funzione del servizio, attiva o no secondo il piano. */
export interface Feature {
  id: "chat_history" | "chat_insights";
  name: string;
  premium: boolean;
  enabled: boolean;
}

export interface StoredDocument {
  doc: KnowledgeDocument;
  indexedAt: string;
}

export interface Source {
  id: string;
  title: string;
  url: string;
}

export interface Chat {
  id: string;
  language: string | null;
  messages: { role: "user" | "assistant"; text: string; sources: Source[]; created_at: string }[];
}

export interface License {
  key: string;
  publicKey: string;
  status: LicenseStatus;
  plan: { id: string; name: string };
  expiresAt: string;
  limits: { documents: number; analyses: number; queries: number };
  features: Feature[];
  /** Per quanti giorni si possono rileggere le chat. */
  retentionDays: number;
  /** Origine del sito, fissata dalla prima chiamata. */
  site: string | null;
  documents: Map<string, StoredDocument>;
  config: SiteConfig;
  widgetConfig: WidgetConfig;
  taxonomies: Taxonomy[];
  /** Versione dei documenti eliminati: un invio in ritardo non li fa ricomparire. */
  removed: Map<string, number>;
  /** Consumi del mese in corso. */
  analyses: number;
  queries: number;
  /** Analisi del bonus iniziale ancora disponibili. Non si azzera a fine mese. */
  bonus: number;
  chats: Map<string, Chat>;
}

const DAY = 86_400_000;

function license(
  name: string,
  status: LicenseStatus,
  days: number,
  documents: number,
  premium = false,
  analyses = 1000,
): License {
  return {
    key: `CONCIERGE-DEMO-${name}`,
    publicKey: `pk_demo_${name.toLowerCase()}`,
    status,
    plan: premium ? { id: "premium", name: "Premium" } : { id: "demo", name: "Demo" },
    expiresAt: new Date(Date.now() + days * DAY).toISOString(),
    limits: { documents, analyses, queries: 1000 },
    features: [
      { id: "chat_history", name: "Chat history", premium: false, enabled: true },
      { id: "chat_insights", name: "Questions and topics", premium: true, enabled: premium },
    ],
    retentionDays: 30,
    site: null,
    documents: new Map(),
    config: { prompts: { site: "", answers: "" }, content_types: [] },
    widgetConfig: {
      title: "Assistente",
      welcome_message: "Ciao, come posso aiutarti?",
      input_placeholder: "Scrivi una domanda",
      primary_color: "#1d4ed8",
      suggested_questions: [],
    },
    taxonomies: [],
    removed: new Map(),
    analyses: 0,
    queries: 0,
    // Pari alla capienza: un sito che rientra nel piano si acquisisce per intero.
    bonus: documents,
    chats: new Map(),
  };
}

/** Archivio in memoria: si azzera a ogni riavvio. */
export class Store {
  private licenses: License[] = [];

  constructor() {
    this.reset();
  }

  reset(): void {
    this.licenses = [
      license("ACTIVE", "active", 365, 5000),
      license("EXPIRED", "expired", -1, 5000),
      license("SUSPENDED", "suspended", 365, 5000),
      // Per provare i limiti: due documenti, un'analisi al mese e due di bonus.
      license("QUOTA", "active", 365, 2, false, 1),
      // Con le funzioni premium attive.
      license("PREMIUM", "active", 365, 5000, true),
    ];
  }

  byKey(key: string): License | undefined {
    return this.licenses.find((item) => item.key === key);
  }

  byPublicKey(publicKey: string): License | undefined {
    return this.licenses.find((item) => item.publicKey === publicKey);
  }

  /** Chat già aperta, o una nuova se l'ID manca o non esiste. */
  chat(item: License, id?: string | null, language?: string | null): Chat {
    const known = id && item.chats.get(id);
    if (known) return known;
    const chat: Chat = { id: randomUUID(), language: language ?? null, messages: [] };
    item.chats.set(chat.id, chat);
    return chat;
  }
}
