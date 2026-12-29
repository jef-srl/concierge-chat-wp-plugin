# Backend simulato

Risponde alle chiamate del plugin nei test e nella demo, senza database né modelli. Non è un prodotto a sé: il backend vero è in [concierge-chat](https://github.com/jef-srl/concierge-chat). `demo/compose.yaml` lo avvia da solo; a mano, con [pnpm](https://pnpm.io/installation), che scarica anche Node.js:

```bash
pnpm install
pnpm start
```

Risponde su `http://127.0.0.1:8787`; `PORT`, `HOST` e `WIDGET_URL` cambiano porta, indirizzo e origine del widget. I dati stanno in memoria e si azzerano a ogni riavvio, o con `POST /_mock/reset`.

## Licenze di prova

| Codice | Comportamento |
|---|---|
| `CONCIERGE-DEMO-ACTIVE` | Attiva |
| `CONCIERGE-DEMO-EXPIRED` | Scaduta: si leggono stato e statistiche e si eliminano documenti, il resto risponde 403 |
| `CONCIERGE-DEMO-SUSPENDED` | Sospesa, come sopra |
| `CONCIERGE-DEMO-QUOTA` | Attiva, con due documenti, un'analisi al mese e due di bonus |
| `CONCIERGE-DEMO-PREMIUM` | Attiva, con le funzioni premium (`chat_insights`) |

La prima chiamata lega la licenza al sito indicato in `X-Concierge-Site`. Un altro sito riceve 403.

## Cosa è finto

- La risposta della chat riporta un estratto dei documenti che contengono le parole della domanda, e ignora i prompt e il modello scelto.
- Domande e argomenti frequenti raggruppano solo le domande scritte allo stesso modo.
- L'indicizzazione è immediata, anche se la risposta è `202`.
- I token sono stimati a quattro caratteri l'uno.
- I limiti non si azzerano a fine mese e non c'è quello di domande per visitatore, che nel backend risponde `429`.

## Contratto

`test/contract.test.ts` controlla che ogni risposta rispetti `openapi.yaml`. Gli stessi casi provano anche il backend, con il contratto generato dal suo codice: dal repository `concierge-chat`, `docker compose -f compose.site.yaml run --rm contract`. Così il mock e il backend restano allineati.

Se cambia una chiamata, si aggiornano insieme `src/schemas.ts`, `openapi.yaml`, i test, il plugin e il backend. `pnpm check` esegue linter, tipi e test.
