import { knowledgeText, plainText } from "./measure.ts";
import type { License } from "./store.ts";

function words(text: string): string[] {
  return text.toLowerCase().match(/[\p{L}\p{N}]{3,}/gu) ?? [];
}

/**
 * Finta risposta: cerca le parole della domanda nei documenti.
 * Il backend reale usa la ricerca semantica e un modello linguistico.
 */
export function answer(license: License, question: string) {
  const asked = new Set(words(question));
  const matches = [...license.documents.values()]
    .map(({ doc }) => {
      const found = new Set(words(knowledgeText(doc)));
      return { doc, score: [...asked].filter((word) => found.has(word)).length };
    })
    .filter((match) => match.score > 0)
    .sort((a, b) => b.score - a.score)
    .slice(0, 3);

  const best = matches[0];
  return {
    answer: best
      ? `[mock] Ho trovato questo in "${best.doc.title}": ${plainText(best.doc.content.html).slice(0, 280)}`
      : "[mock] Non ho trovato una risposta nei contenuti del sito.",
    sources: matches.map(({ doc }) => ({ id: doc.id, title: doc.title, url: doc.url })),
  };
}
