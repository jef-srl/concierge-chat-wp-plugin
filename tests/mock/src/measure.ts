import type { KnowledgeDocument } from "./schemas.ts";

export type Rating = "good" | "fair" | "poor";

export interface Issue {
  code: "empty" | "too_short" | "too_long";
  /** Descrizione tecnica in inglese, da non mostrare. */
  message: string;
}

/** Soglie indicative: quelle vere dipendono dal modello e dal vector store. */
const SHORT_TOKENS = 50;
const LONG_TOKENS = 4000;

/** Testo del contenuto. Qui basta togliere i tag: il backend conserva titoli, elenchi e tabelle. */
export function plainText(html: string): string {
  return html
    .replace(/<[^>]*>/g, " ")
    .replace(/\s+/g, " ")
    .trim();
}

/** Testo che finisce nella knowledge: titolo, contenuto, termini e campi. */
export function knowledgeText(doc: KnowledgeDocument): string {
  const terms = doc.taxonomies.flatMap((taxonomy) => taxonomy.terms.map((term) => term.name));
  const fields = Object.entries(doc.fields).map(([key, value]) => `${key}: ${JSON.stringify(value)}`);
  return [doc.title, doc.excerpt, plainText(doc.content.html), ...terms, ...fields].filter(Boolean).join("\n");
}

/** Il mock approssima i token con quattro caratteri l'uno. Il backend usa il suo tokenizer. */
export function measure(doc: KnowledgeDocument) {
  const text = knowledgeText(doc);
  return { tokens: Math.ceil(text.length / 4), bytes: Buffer.byteLength(text) };
}

export function assess(doc: KnowledgeDocument) {
  const size = measure(doc);
  const issues: Issue[] = [];
  let rating: Rating = "good";

  if (size.tokens < SHORT_TOKENS) {
    const empty = plainText(doc.content.html) === "" && Object.keys(doc.fields).length === 0;
    rating = empty ? "poor" : "fair";
    issues.push(
      empty
        ? { code: "empty", message: "No text and no custom fields." }
        : { code: "too_short", message: "Little text." },
    );
  } else if (size.tokens > LONG_TOKENS) {
    rating = "fair";
    issues.push({ code: "too_long", message: "Very long text." });
  }
  return { id: doc.id, title: doc.title, ...size, rating, issues };
}

/** Giudizio del tipo: il peggiore tra gli esempi. */
export function worst(ratings: Rating[]): Rating {
  return (["poor", "fair"] as const).find((rating) => ratings.includes(rating)) ?? "good";
}
