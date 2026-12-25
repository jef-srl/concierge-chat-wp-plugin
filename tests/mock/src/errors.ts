import type { Context } from 'hono';
import type { ContentfulStatusCode } from 'hono/utils/http-status';
import type { z } from 'zod';

/** Valore rifiutato: posizione nel corpo, codice da tradurre ed eventuale limite superato. */
export interface Detail {
  field: string;
  code: string;
  limit?: number;
}

/**
 * Forma unica degli errori: { "error": { "code", "message", "details"? } }.
 * Il codice è stabile e lo traduce il plugin. Il messaggio è tecnico, in inglese, e non si mostra.
 */
export function fail(
  c: Context,
  status: ContentfulStatusCode,
  code: string,
  message: string,
  details: Detail[] = [],
) {
  return c.json({ error: { code, message, ...(details.length > 0 && { details }) } }, status);
}

/** Posizione come nel backend: taxonomies[0].name */
function field(path: PropertyKey[]): string {
  return path
    .map((key) => (typeof key === 'number' ? `[${key}]` : `.${String(key)}`))
    .join('')
    .replace(/^\./, '');
}

/** Codice di un valore rifiutato, null se il JSON non ha la forma attesa. */
function detail(issue: z.core.$ZodIssue): Detail | null {
  const at = { field: field(issue.path) };
  switch (issue.code) {
    case 'too_small':
      return issue.origin === 'number'
        ? { ...at, code: 'invalid_version' }
        : { ...at, code: 'too_short', limit: Number(issue.minimum) };
    case 'too_big':
      return { ...at, code: 'too_long', limit: Number(issue.maximum) };
    case 'invalid_format': {
      const codes: Record<string, string> = { url: 'invalid_url', datetime: 'invalid_date' };
      return { ...at, code: codes[issue.format] ?? 'invalid_format' };
    }
    case 'custom':
      return { ...at, code: issue.message };
    default:
      return null;
  }
}

/** Risposta 422 per dati non validi. */
export function invalid(c: Context, code: string, error: z.ZodError) {
  const details = error.issues.map(detail);
  const known = details.filter((item) => item !== null);
  if (known.length < details.length) {
    const lines = error.issues.map((issue) => `${field(issue.path)}: ${issue.message}`);
    return fail(c, 422, code, lines.join('; '));
  }
  const lines = known.map((item) => {
    const limit = item.limit === undefined ? '' : ` (${item.limit})`;
    return `${item.field}: ${item.code}${limit}`;
  });
  return fail(c, 422, code, lines.join('; '), known);
}
