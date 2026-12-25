/**
 * Contratto: ogni risposta deve rispettare openapi.yaml.
 *
 * Senza variabili prova il mock. Con CONTRACT_URL prova un altro server che abbia le stesse licenze
 * CONCIERGE-DEMO-*, per esempio il backend in locale. CONTRACT_SKIP elenca, separati da virgola,
 * i percorsi che quel server non ha ancora. CONTRACT_FILE sostituisce openapi.yaml, per esempio con
 * il contratto generato dal backend. CONTRACT_SITE è il sito a cui sono legate le licenze.
 */
import { readFileSync } from 'node:fs';
import { Ajv2020 } from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';
import { afterAll, describe, expect, it } from 'vitest';
import { parse } from 'yaml';
import example from '../examples/document.json' with { type: 'json' };
import taxonomies from '../examples/taxonomies.json' with { type: 'json' };
import { createApp } from '../src/app.ts';

interface Body {
  content?: Record<string, { schema: object }>;
}
interface Operation {
  requestBody?: Body;
  responses: Record<string, Body & { $ref?: string }>;
}

const file = process.env.CONTRACT_FILE ?? new URL('../openapi.yaml', import.meta.url);
const openapi = parse(readFileSync(file, 'utf8')) as {
  paths: Record<string, Record<string, Operation>>;
  components: { responses: Record<string, Body> };
};
const METHODS = ['get', 'head', 'post', 'put', 'delete'];
const server = process.env.CONTRACT_URL?.replace(/\/$/, '');
const site = process.env.CONTRACT_SITE ?? 'https://sito.example';
const skipped = (process.env.CONTRACT_SKIP ?? '').split(',').filter(Boolean);
const skip = (path: string) => skipped.some((item) => path.startsWith(item));

const ajv = new Ajv2020({ strict: false, allErrors: true });
addFormats.default(ajv);
ajv.addSchema({ ...openapi, $id: 'openapi' });

/** I riferimenti dentro lo schema partono dalla radice di openapi.yaml. */
function validate(schema: object, value: unknown, label: string) {
  const absolute = JSON.parse(
    JSON.stringify(schema).replaceAll('"$ref":"#/', '"$ref":"openapi#/'),
  ) as object;
  const check = ajv.compile(absolute);
  expect(check(value) ? '' : ajv.errorsText(check.errors), label).toBe('');
}

const app = createApp();
const called = new Set<string>();

/** Esegue la chiamata e la confronta con il contratto: stato previsto e forma del corpo. */
async function call(
  method: string,
  template: string,
  { id = '', query = '', body = undefined as unknown, key = 'ACTIVE', valid = true } = {},
) {
  const operation = openapi.paths[template]?.[method.toLowerCase()];
  if (!operation) throw new Error(`${method} ${template} non è nel contratto`);
  called.add(`${method.toLowerCase()} ${template}`);
  const label = `${method} ${template}`;
  const input = operation.requestBody?.content?.['application/json'];
  if (input && valid) validate(input.schema, body, `${label}, richiesta`);

  const path = template.replace('{id}', encodeURIComponent(id)) + query;
  const init: RequestInit = {
    method,
    headers: {
      Authorization: `Bearer CONCIERGE-DEMO-${key}`,
      'X-Concierge-Site': site,
      // Il browser lo aggiunge da solo alle domande dei visitatori.
      Origin: site,
      'Content-Type': 'application/json',
    },
  };
  if (body !== undefined) init.body = JSON.stringify(body);
  const response = await (server ? fetch(server + path, init) : app.request(path, init));

  const { status } = response;
  const expected = operation.responses[status];
  expect(expected, `${label} ha risposto ${status}, che non è nel contratto`).toBeDefined();
  const reference = expected?.$ref?.split('/').at(-1);
  const output = reference ? openapi.components.responses[reference] : expected;
  const schema = output?.content?.['application/json']?.schema;
  const text = await response.text();
  if (method === 'HEAD') expect(text).toBe('');
  const json = text ? JSON.parse(text) : undefined;
  if (schema) validate(schema, json, `${label}, risposta ${status}`);
  return { status, json, headers: response.headers };
}

const DOCUMENT = '/v1/documents/{id}';
const prefix = `contratto-${Date.now()}`;
let clock = Date.now();
const version = () => ++clock;
const document = (id: string, changes: object = {}) => ({
  ...example,
  id,
  version: version(),
  ...changes,
});

/** Il backend indicizza in background: si aspetta che finisca. */
async function indexed(id: string, key = 'ACTIVE') {
  await expect
    .poll(
      async () =>
        (await call('HEAD', DOCUMENT, { id, key })).headers.get('X-Concierge-Index-Status'),
      {
        timeout: 20_000,
        interval: 200,
      },
    )
    .toBe('indexed');
}

describe('contratto', () => {
  it('licenza, anche scaduta, sospesa o sconosciuta', async () => {
    for (const [key, status] of [
      ['ACTIVE', 'active'],
      ['EXPIRED', 'expired'],
      ['SUSPENDED', 'suspended'],
    ] as const) {
      const { json } = await call('GET', '/v1/license', { key });
      expect(json.status).toBe(status);
    }
    expect((await call('GET', '/v1/license', { key: 'NESSUNA' })).status).toBe(401);
  });

  it('configurazione, widget e tassonomie', async () => {
    const values = {
      '/v1/config': {
        prompts: { site: 'Colori per la casa', answers: 'Sii breve' },
        content_types: [{ name: 'product', label: 'Prodotto', prompt: 'Pitture' }],
      },
      '/v1/widget-config': {
        title: 'Chiedi a noi',
        welcome_message: 'Ciao',
        input_placeholder: '',
        primary_color: '#ABCDEF',
        suggested_questions: ['Quanto asciuga?'],
      },
      '/v1/taxonomies': taxonomies,
    };
    for (const [path, body] of Object.entries(values)) {
      expect((await call('PUT', path, { body })).status).toBe(200);
      expect((await call('GET', path)).json).toEqual(body);
    }
    for (const path of ['/v1/config', '/v1/taxonomies']) {
      expect((await call('PUT', path, { body: {}, valid: false })).status).toBe(422);
    }
    // I valori rifiutati hanno posizione e codice, così il plugin può tradurli.
    const body = { ...values['/v1/widget-config'], title: 'x'.repeat(81), primary_color: 'rosso' };
    const { error } = (await call('PUT', '/v1/widget-config', { body, valid: false })).json;
    expect(error.code).toBe('invalid_widget_config');
    expect(error.details).toHaveLength(2);
    expect(error.details).toContainEqual({ field: 'title', code: 'too_long', limit: 80 });
    expect(error.details).toContainEqual({ field: 'primary_color', code: 'invalid_format' });
  });

  it('ciclo di vita di un documento', { timeout: 60_000 }, async () => {
    const id = `${prefix}-ciclo`;
    const first = document(id);
    const sent = await call('PUT', DOCUMENT, { id, body: first });
    expect([sent.status, sent.json.status]).toEqual([202, 'queued']);
    await indexed(id);

    const same = await call('PUT', DOCUMENT, { id, body: { ...first, version: version() } });
    expect([same.status, same.json.status]).toEqual([200, 'unchanged']);
    const old = await call('PUT', DOCUMENT, { id, body: { ...first, title: 'Vecchio' } });
    expect([old.status, old.json.status]).toEqual([200, 'superseded']);

    const { index, ...stored } = (await call('GET', DOCUMENT, { id })).json;
    expect(index.status).toBe('indexed');
    // La versione può restare quella del primo invio: conta solo per l'ordine.
    expect({ ...stored, version: 0 }).toEqual({ ...first, version: 0 });

    const list = (await call('GET', '/v1/documents')).json;
    expect(list.documents.map((item: { id: string }) => item.id)).toContain(id);
    const stats = (await call('GET', '/v1/stats')).json;
    expect(stats.documents).toBe(list.total);

    const removal = version();
    const late = await call('DELETE', DOCUMENT, { id, query: '?version=1' });
    expect(late.json.status).toBe('superseded');
    const gone = await call('DELETE', DOCUMENT, { id, query: `?version=${removal}` });
    expect(gone.json.status).toBe('deleted');
    const again = await call('DELETE', DOCUMENT, { id, query: `?version=${removal}` });
    expect(again.status).toBe(404);
    expect((await call('GET', DOCUMENT, { id })).status).toBe(404);
    expect((await call('HEAD', DOCUMENT, { id })).status).toBe(404);
    const back = await call('PUT', DOCUMENT, { id, body: first });
    expect(back.json.status).toBe('superseded');
  });

  it('documenti non validi e limiti del piano', async () => {
    const id = `${prefix}-limite`;
    const wrong = { ...document('altro'), url: 'non è un indirizzo' };
    expect((await call('PUT', DOCUMENT, { id, body: wrong, valid: false })).status).toBe(422);
    expect((await call('PUT', DOCUMENT, { id, body: document('altro') })).status).toBe(422);
    expect((await call('DELETE', DOCUMENT, { id })).status).toBe(422);
    const expired = await call('PUT', DOCUMENT, { id, body: document(id), key: 'EXPIRED' });
    expect(expired.json.error.code).toBe('license_expired');

    const statuses = [];
    for (const name of [`${id}-1`, `${id}-2`, `${id}-3`]) {
      const body = document(name);
      statuses.push((await call('PUT', DOCUMENT, { id: name, body, key: 'QUOTA' })).status);
    }
    expect(statuses).toEqual([202, 202, 402]);
    for (const name of [`${id}-1`, `${id}-2`]) {
      await call('DELETE', DOCUMENT, { id: name, query: `?version=${version()}`, key: 'QUOTA' });
    }
  });

  it('valutazione', async () => {
    const body = { type: 'product', prompt: '', documents: [document('1')] };
    const { json } = await call('POST', '/v1/evaluations', { body });
    expect(json.samples).toHaveLength(1);
    const empty = { ...body, documents: [] };
    expect((await call('POST', '/v1/evaluations', { body: empty, valid: false })).status).toBe(422);
  });

  it('chat, dalla domanda allo storico', { timeout: 60_000 }, async () => {
    const id = `${prefix}-chat`;
    await call('PUT', DOCUMENT, { id, body: document(id, { title: 'Pitture zafferano' }) });
    await indexed(id);
    const { public_key } = (await call('GET', '/v1/license')).json.widget;
    const ask = async (changes: object, valid = true) => {
      const body = { public_key, message: 'Avete pitture zafferano?', language: 'it', ...changes };
      return call('POST', '/chat/v1/messages', { body, valid });
    };

    const first = await ask({});
    expect(first.status).toBe(200);
    expect(first.json.sources.map((source: { id: string }) => source.id)).toContain(id);
    const { session_id } = first.json;
    expect((await ask({ session_id, message: 'E poi?' })).json.session_id).toBe(session_id);

    const list = (await call('GET', '/v1/chats', { query: '?limit=1' })).json;
    expect(list.chats[0]).toMatchObject({ id: session_id, language: 'it', message_count: 4 });
    const chat = (await call('GET', '/v1/chats/{id}', { id: session_id })).json;
    expect(chat.messages.map((message: { role: string }) => message.role)).toEqual([
      'user',
      'assistant',
      'user',
      'assistant',
    ]);

    expect((await ask({ message: ' ' }, false)).json.error.code).toBe('invalid_message');
    expect((await ask({ message: 'x'.repeat(1001) }, false)).status).toBe(422);
    expect((await ask({ public_key: 'pk_nessuna' })).json.error.code).toBe('chat_unavailable');
    expect((await call('GET', '/v1/chats', { query: '?limit=0' })).status).toBe(422);
    expect((await call('GET', '/v1/chats/{id}', { id: 'nessuna' })).status).toBe(404);
    await call('DELETE', DOCUMENT, { id, query: `?version=${version()}` });
  });

  it.skipIf(skip('/v1/insights'))('domande frequenti', async () => {
    expect((await call('GET', '/v1/insights')).status).toBe(403);
    expect((await call('GET', '/v1/insights', { key: 'PREMIUM' })).status).toBe(200);
  });

  afterAll(() => {
    const missing = Object.entries(openapi.paths)
      .flatMap(([path, methods]) =>
        METHODS.filter((name) => name in methods).map((name) => `${name} ${path}`),
      )
      .filter((name) => !called.has(name) && !skip(name.split(' ')[1] ?? ''));
    expect(missing, 'chiamate del contratto senza una prova').toEqual([]);
  });
});
