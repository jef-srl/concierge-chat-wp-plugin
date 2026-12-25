import { readFileSync } from 'node:fs';
import { Hono } from 'hono';
import { pluginApi } from './api.ts';
import { chatApi } from './chat.ts';
import { fail } from './errors.ts';
import { Store } from './store.ts';

const openapi = readFileSync(new URL('../openapi.yaml', import.meta.url), 'utf8');

export function createApp(store = new Store()) {
  const app = new Hono();
  app.route('/v1', pluginApi(store));
  app.route('/chat/v1', chatApi(store));

  app.get('/openapi.yaml', (c) => c.body(openapi, 200, { 'Content-Type': 'application/yaml' }));

  // Solo per i test: non fa parte del contratto.
  app.post('/_mock/reset', (c) => {
    store.reset();
    return c.body(null, 204);
  });

  app.notFound((c) => fail(c, 404, 'not_found', 'Unknown path or method.'));
  app.onError((error, c) => {
    console.error(error);
    return fail(c, 500, 'internal_error', 'Internal error.');
  });
  return app;
}
