# Concierge Chat per WordPress

Plugin che aggiunge al sito un chatbot basato sui contenuti di WordPress. Invia i contenuti scelti al backend sviluppato da Aidapt e mostra la chat con uno shortcode.

Prima bozza: il backend reale non esiste ancora, si sviluppa con [concierge-chat-api-mock](https://github.com/jef-srl/concierge-chat-api-mock), che contiene anche il contratto delle API.

## Avvio in locale

1. Avvia il mock: `HOST=0.0.0.0 npm start` nel suo repository.
2. Avvia WordPress con `npx @wordpress/env start` (serve Docker). In un'installazione esistente aggiungi a `wp-config.php`:

   ```php
   define( 'WP_ENVIRONMENT_TYPE', 'local' );
   define( 'CONCIERGE_CHAT_API_URL', 'http://127.0.0.1:8787' );
   ```

3. In **Concierge Chat → Licenza e shortcode** inserisci `CONCIERGE-DEMO-ACTIVE`.
4. In **Knowledge** abilita i tipi di contenuto e salva. Dopo qualche secondo ricarica la pagina, leggi la valutazione e premi **Conferma e sincronizza**.
5. Inserisci `[concierge_chat]` in una pagina.

Con `wp-env` il browser non raggiunge `host.docker.internal` su tutti i sistemi: se la chat non si carica, aggiungi quel nome al file hosts, puntandolo a `127.0.0.1`.

## Configurazione da wp-config.php

| Costante | A cosa serve |
|---|---|
| `CONCIERGE_CHAT_API_URL` | Sostituisce l'indirizzo delle API scritto nel codice |
| `CONCIERGE_CHAT_LICENSE_KEY` | Sostituisce il codice di licenza salvato nel pannello |

L'indirizzo predefinito è `ApiClient::DEFAULT_URL`. Ora è un segnaposto e va cambiato quando Aidapt comunica quello di produzione.

## Valutazione e conferma

Quando si salva la knowledge, `Evaluator` manda ad Aidapt fino a tre esempi per tipo: uno corto, uno medio e uno lungo. Il pannello mostra il giudizio di qualità, i token e il peso stimati per ogni tipo e in totale. Nessun contenuto entra nella knowledge finché il suo tipo non è confermato.

Aidapt misura gli esempi e il plugin proietta il peso su tutto il tipo, usando la lunghezza media dei post. I custom field molto diversi da un contenuto all'altro restano fuori dal calcolo. Il peso reale, dopo la sincronizzazione, è nella scheda **Abbonamento**.

## Lingue

Per ora si invia solo la lingua principale. Ogni documento ha già un `translation_group`, l'ID del post nella lingua principale: quando arriveranno le traduzioni, ogni lingua sarà un documento a sé con lo stesso gruppo.

## Come funziona

1. `PostWatcher` ascolta `wp_after_insert_post` e `before_delete_post`. Scarta revisioni e salvataggi automatici.
2. `SyncQueue` crea un evento WP-Cron una tantum e lo avvia a fine richiesta.
3. `Syncer` rilegge il post e decide: lo invia, lo salta se è invariato, o lo toglie dalla knowledge.
4. `DocumentBuilder` unisce il contenuto renderizzato da `Renderer`, le tassonomie e i custom field scelti.
5. `ApiClient` chiama Aidapt. Con errori temporanei la coda riprova dopo 1, 5, 25 e 125 minuti.

Il rendering avviene come visitatore anonimo, quindi i contenuti riservati agli iscritti non finiscono nella knowledge. I post protetti da password sono esclusi.

Il codice di licenza resta sul server. Nella pagina va solo la chiave pubblica che arriva da `GET /v1/license`.

Se il sito usa `DISABLE_WP_CRON`, gli invii partono con il cron di sistema.

## Punti di estensione

| Filtro | A cosa serve |
|---|---|
| `concierge_chat_api_url` | Cambia l'indirizzo delle API |
| `concierge_chat_available_types` | Cambia i tipi di contenuto proposti nel pannello |
| `concierge_chat_is_eligible` | Include o esclude un singolo post |
| `concierge_chat_rendered_html` | Modifica l'HTML prima dell'invio |
| `concierge_chat_document` | Modifica il documento completo |

## Controlli

- `composer install && composer lint` applica gli standard di codice di WordPress.
- `WP_LOAD=/percorso/wp-load.php php tests/integration.php` prova il plugin su un WordPress locale collegato al mock. Azzera le impostazioni del plugin.

## Limiti della bozza

- Il rendering di Elementor e WPBakery usa le loro API ma non è ancora stato provato con i plugin installati.
- Lo stesso vale per il riconoscimento della lingua con WPML e Polylang.
- Una modifica ai soli custom field, fatta senza salvare il post, non genera un invio.
- La sincronizzazione completa lavora per circa 20 secondi alla volta. Su siti grandi riprende alla visita successiva o con il cron di sistema.
- I testi del pannello sono in italiano. Per lo store conviene passare all'inglese e tradurli.
