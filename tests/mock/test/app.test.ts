import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import document from '../examples/document.json' with { type: 'json' };
import taxonomies from '../examples/taxonomies.json' with { type: 'json' };
import { createApp } from '../src/app.ts';
import { Store } from '../src/store.ts';

const SITE = 'https://sito.example';
const doc = (id: string, text = 'La pittura murale asciuga in quattro ore.', version = 1) => ({
  id,
  version,
  type: 'product',
  type_label: 'Prodotto',
  status: 'publish',
  language: 'it',
  translation_group: id,
  url: `${SITE}/prodotti/${id}/`,
  title: `Prodotto ${id}`,
  name: `prodotto-${id}`,
  excerpt: '',
  published_at: '2026-12-01T10:00:00Z',
  modified_at: '2026-12-01T10:00:00Z',
  content: { html: `<p>${text}</p>`, text },
  taxonomies: [],
  fields: { orari_0_giorno: 'lunedì' },
});

interface Features {
  features: { id: string; enabled: boolean }[];
}

let app: ReturnType<typeof createApp>;
beforeEach(() => {
  app = createApp();
});

function call(method: string, path: string, body?: unknown, key = 'ACTIVE', site = SITE) {
  return app.request(path, {
    method,
    headers: {
      Authorization: `Bearer CONCIERGE-DEMO-${key}`,
      'X-Concierge-Site': site,
      'Content-Type': 'application/json',
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

async function reply(body: object) {
  const response = await chat(body);
  return (await response.json()) as { session_id: string; sources: unknown[] };
}

function chat(body: object, origin = SITE, key = 'pk_demo_active') {
  return app.request('/chat/v1/messages', {
    method: 'POST',
    headers: { Origin: origin, 'Content-Type': 'application/json' },
    body: JSON.stringify({ public_key: key, ...body }),
  });
}

describe('licenza', () => {
  it('rifiuta chiamate senza codice o con un codice sconosciuto', async () => {
    expect((await app.request('/v1/license')).status).toBe(401);
    expect((await call('GET', '/v1/license', undefined, 'NOPE')).status).toBe(401);
  });

  it('dà al plugin la chiave pubblica e lo script della chat', async () => {
    expect(await (await call('GET', '/v1/license')).json()).toMatchObject({
      widget: {
        public_key: 'pk_demo_active',
        script_url: 'http://localhost:8788/widget/v1/chat.js',
      },
    });
  });

  it('mostra lo stato di una licenza scaduta ma blocca la scrittura', async () => {
    const license = await call('GET', '/v1/license', undefined, 'EXPIRED');
    expect(await license.json()).toMatchObject({ status: 'expired' });
    const write = await call('PUT', '/v1/documents/1', doc('1'), 'EXPIRED');
    expect(write.status).toBe(403);
    expect(await write.json()).toMatchObject({ error: { code: 'license_expired' } });
  });

  it('elenca le funzioni attive e lascia leggere le statistiche anche da scaduta', async () => {
    const features = async (key: string) =>
      ((await (await call('GET', '/v1/license', undefined, key)).json()) as Features).features
        .filter((feature) => feature.enabled)
        .map((feature) => feature.id);
    expect(await features('ACTIVE')).toEqual(['chat_history']);
    expect(await features('PREMIUM')).toEqual(['chat_history', 'chat_insights']);
    expect((await call('GET', '/v1/stats', undefined, 'EXPIRED')).status).toBe(200);
  });

  it('lega la licenza al primo sito', async () => {
    await call('GET', '/v1/license');
    const other = await call('GET', '/v1/license', undefined, 'ACTIVE', 'https://altro.example');
    expect(other.status).toBe(403);
  });
});

describe('documenti', () => {
  it('crea, riconosce i contenuti invariati, conta ed elimina', async () => {
    expect((await call('PUT', '/v1/documents/1', doc('1'))).status).toBe(202);
    expect(await (await call('PUT', '/v1/documents/1', doc('1'))).json()).toMatchObject({
      id: '1',
      status: 'unchanged',
    });
    expect(await (await call('GET', '/v1/license')).json()).toMatchObject({
      usage: { analyses: { used: 1 } },
    });
    expect((await call('DELETE', '/v1/documents/1?version=1')).status).toBe(200);
    expect((await call('DELETE', '/v1/documents/1?version=1')).status).toBe(404);
  });

  it('accetta gli esempi pubblicati e conserva le tassonomie', async () => {
    expect((await call('PUT', '/v1/taxonomies', taxonomies)).status).toBe(200);
    expect(await (await call('GET', '/v1/taxonomies')).json()).toEqual(taxonomies);
    expect((await call('PUT', `/v1/documents/${document.id}`, document)).status).toBe(202);
    const saved = await (await call('GET', `/v1/documents/${document.id}`)).json();
    expect(saved).toMatchObject({ ...document, index: { status: 'indexed', error: null } });
    expect((await call('PUT', '/v1/taxonomies', { taxonomies: [{ name: 'x' }] })).status).toBe(422);
  });

  it('verifica con HEAD se un documento è caricato', async () => {
    expect((await call('HEAD', '/v1/documents/1')).status).toBe(404);
    await call('PUT', '/v1/documents/1', doc('1'));
    const found = await call('HEAD', '/v1/documents/1');
    expect(found.status).toBe(200);
    expect(found.headers.get('X-Concierge-Index-Status')).toBe('indexed');
    expect(await found.text()).toBe('');
  });

  it('elimina anche con la licenza scaduta e la chat non cita più il documento', async () => {
    const store = new Store();
    app = createApp(store);
    await call('PUT', '/v1/documents/1', doc('1'));
    expect((await reply({ message: 'pittura' })).sources).toHaveLength(1);
    const license = store.byKey('CONCIERGE-DEMO-ACTIVE');
    if (!license) throw new Error('Licenza di prova mancante');
    license.status = 'expired';
    expect((await call('PUT', '/v1/documents/2', doc('2'))).status).toBe(403);
    expect((await call('DELETE', '/v1/documents/1?version=1')).status).toBe(200);
    license.status = 'active';
    expect((await reply({ message: 'pittura' })).sources).toEqual([]);
  });

  it('riassume quantità e peso', async () => {
    await call('PUT', '/v1/documents/1', doc('1'));
    await call('PUT', '/v1/documents/2', { ...doc('2'), type: 'page' });
    const stats = (await (await call('GET', '/v1/stats')).json()) as {
      bytes: number;
      by_type: { type: string; bytes: number }[];
    };
    expect(stats).toMatchObject({ documents: 2, by_status: { indexed: 2, failed: 0 } });
    expect(stats.by_type.map((item) => item.type)).toEqual(['product', 'page']);
    expect(stats.by_type.reduce((sum, item) => sum + item.bytes, 0)).toBe(stats.bytes);
  });

  it('rifiuta documenti incompleti', async () => {
    expect((await call('PUT', '/v1/documents/1', { id: '1' })).status).toBe(422);
    expect((await call('PUT', '/v1/documents/2', doc('1'))).status).toBe(422);
  });

  it("scarta le versioni superate, anche dopo un'eliminazione", async () => {
    const put = async (text: string, version: number) =>
      (await (await call('PUT', '/v1/documents/1', doc('1', text, version))).json()) as object;
    await put('Nuovo', 5);
    expect(await put('Vecchio', 4)).toMatchObject({ status: 'superseded' });
    expect(await (await call('DELETE', '/v1/documents/1?version=4')).json()).toMatchObject({
      status: 'superseded',
    });
    // Un invio identico aggiorna comunque la versione.
    expect(await put('Nuovo', 7)).toMatchObject({ status: 'unchanged' });
    expect(await put('Vecchio', 6)).toMatchObject({ status: 'superseded' });
    expect((await call('DELETE', '/v1/documents/1?version=8')).status).toBe(200);
    expect(await put('Vecchio', 7)).toMatchObject({ status: 'superseded' });
    expect(await put('Ripubblicato', 9)).toMatchObject({ status: 'queued' });
    expect((await call('DELETE', '/v1/documents/1')).status).toBe(422);
    const future = Date.now() + 2 * 86_400_000;
    expect((await call('PUT', '/v1/documents/1', doc('1', 'a', future))).status).toBe(422);
  });

  it('limita i documenti presenti, non gli aggiornamenti', async () => {
    const put = async (id: string, text: string, version: number) =>
      (await call('PUT', `/v1/documents/${id}`, doc(id, text, version), 'QUOTA')).status;
    expect(await put('1', 'a', 1)).toBe(202);
    expect(await put('2', 'a', 1)).toBe(202);
    expect(await put('3', 'a', 1)).toBe(402);
    expect(await put('1', 'b', 2)).toBe(202);
    expect((await call('DELETE', '/v1/documents/2?version=2', undefined, 'QUOTA')).status).toBe(
      200,
    );
    expect(await put('3', 'a', 3)).toBe(202);
  });

  it('consuma le analisi del mese, poi il bonus, poi continua senza', async () => {
    const usage = async () =>
      (
        (await (await call('GET', '/v1/license', undefined, 'QUOTA')).json()) as {
          usage: { analyses: object };
        }
      ).usage.analyses;
    for (const [version, used, bonus] of [
      [1, 1, 2],
      [2, 1, 1],
      [3, 1, 0],
      [4, 1, 0],
    ] as const) {
      const body = doc('1', `Testo ${version}`, version);
      expect((await call('PUT', '/v1/documents/1', body, 'QUOTA')).status).toBe(202);
      expect(await usage()).toEqual({ used, limit: 1, bonus });
    }
  });
});

describe('valutazione', () => {
  const evaluate = (documents: object[]) =>
    call('POST', '/v1/evaluations', {
      type: 'product',
      prompt: 'I prodotti a catalogo',
      documents,
    });

  it('giudica e misura gli esempi', async () => {
    const documents = [
      { ...doc('1', ''), fields: {} },
      doc('2', 'parola '.repeat(100)),
      doc('3', 'parola '.repeat(5000)),
    ];
    const result = (await (await evaluate(documents)).json()) as {
      rating: string;
      samples: { tokens: number; issues: { code: string }[] }[];
    };
    expect(result.rating).toBe('poor');
    expect(result.samples.map((sample) => sample.issues.map((issue) => issue.code))).toEqual([
      ['empty'],
      [],
      ['too_long'],
    ]);
    expect(result.samples[2]?.tokens).toBeGreaterThan(result.samples[1]?.tokens ?? 0);
  });

  it('non salva gli esempi e ne accetta al massimo tre', async () => {
    await evaluate([doc('1')]);
    expect(await (await call('GET', '/v1/license')).json()).toMatchObject({
      usage: { analyses: { used: 0 } },
    });
    expect(await (await call('GET', '/v1/stats')).json()).toMatchObject({
      documents: 0,
      tokens: 0,
    });
    expect((await evaluate(['1', '2', '3', '4'].map((id) => doc(id)))).status).toBe(422);
  });
});

describe('configurazione del widget', () => {
  it('parte dai valori predefiniti, salva e rifiuta dati non validi', async () => {
    const initial = (await (await call('GET', '/v1/widget-config')).json()) as object;
    const changed = { ...initial, title: 'Chiedi a noi', suggested_questions: ['Quanto costa?'] };
    expect((await call('PUT', '/v1/widget-config', changed)).status).toBe(200);
    expect(await (await call('GET', '/v1/widget-config')).json()).toEqual(changed);
    const wrong = { ...changed, primary_color: 'rosso' };
    expect((await call('PUT', '/v1/widget-config', wrong)).status).toBe(422);
  });
});

describe('storico delle chat', () => {
  type List = { total: number; chats: { id: string }[]; next_cursor: string | null };
  const list = async (query = '') =>
    (await (await call('GET', `/v1/chats${query}`)).json()) as List;

  beforeEach(async () => {
    vi.useFakeTimers({ now: new Date('2026-12-01T10:00:00Z'), toFake: ['Date'] });
    await call('PUT', '/v1/documents/1', doc('1'));
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  it('elenca le chat a pagine e ne restituisce il testo completo', async () => {
    const first = await reply({ message: 'Quanto asciuga la pittura?', language: 'it' });
    await reply({ message: 'E la seconda mano?', session_id: first.session_id });
    vi.setSystemTime(new Date('2026-12-01T11:00:00Z'));
    const second = await reply({ message: 'Ciao' });

    const page = await list('?limit=1');
    expect(page).toMatchObject({ total: 2, chats: [{ id: second.session_id }] });
    const next = await list(`?limit=1&cursor=${page.next_cursor}`);
    expect(next).toMatchObject({
      chats: [{ id: first.session_id, message_count: 4, language: 'it' }],
      next_cursor: null,
    });
    const full = await (await call('GET', `/v1/chats/${first.session_id}`)).json();
    expect(full).toMatchObject({
      messages: [
        { role: 'user', text: 'Quanto asciuga la pittura?' },
        { role: 'assistant', sources: [{ id: '1' }] },
        { role: 'user', text: 'E la seconda mano?' },
        { role: 'assistant' },
      ],
    });
  });

  it('nasconde le chat oltre il periodo, anche chiedendo più giorni', async () => {
    const old = await reply({ message: 'Vecchia' });
    vi.setSystemTime(new Date('2026-12-11T10:00:00Z'));
    expect((await list('?days=5')).total).toBe(0);
    expect((await list()).total).toBe(1);
    vi.setSystemTime(new Date('2027-01-05T10:00:00Z'));
    expect((await list('?days=365')).total).toBe(0);
    expect((await call('GET', `/v1/chats/${old.session_id}`)).status).toBe(404);
    expect((await call('GET', '/v1/chats?days=0')).status).toBe(422);
    expect((await call('GET', '/v1/chats?cursor=boh')).status).toBe(422);
  });

  it('riassume domande e argomenti solo con la funzione premium', async () => {
    const denied = await call('GET', '/v1/insights');
    expect(denied.status).toBe(403);
    expect(await denied.json()).toMatchObject({ error: { code: 'feature_not_enabled' } });

    await call('PUT', '/v1/documents/1', doc('1'), 'PREMIUM');
    for (const message of ['Quanto asciuga?', 'quanto asciuga?', 'Ciao']) {
      expect((await chat({ message }, SITE, 'pk_demo_premium')).status).toBe(200);
    }
    const result = await call('GET', '/v1/insights?days=7', undefined, 'PREMIUM');
    expect(await result.json()).toEqual({
      days: 7,
      questions: [
        { text: 'quanto asciuga?', count: 2 },
        { text: 'ciao', count: 1 },
      ],
      topics: [{ name: 'Prodotto 1', count: 2 }],
    });
  });
});

describe('chat provvisoria', () => {
  it('risponde dai documenti e mantiene la sessione', async () => {
    await call('PUT', '/v1/documents/1', doc('1'));
    const first = await reply({ message: 'Quanto asciuga la pittura?' });
    expect(first.sources).toEqual([{ id: '1', title: 'Prodotto 1', url: `${SITE}/prodotti/1/` }]);
    const second = await reply({ message: 'Ciao', session_id: first.session_id });
    expect(second.session_id).toBe(first.session_id);
  });

  it('accetta solo il sito della licenza', async () => {
    await call('GET', '/v1/license');
    expect((await chat({ message: 'Ciao' }, 'https://altro.example')).status).toBe(403);
  });
});
