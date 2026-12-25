# Concierge Chat per WordPress

Plugin che aggiunge al sito un chatbot basato sui contenuti di WordPress. Invia i contenuti scelti al backend sviluppato da Aidapt e mostra la chat con uno shortcode.

Prima bozza: il backend reale non esiste ancora, si sviluppa con [concierge-chat-api-mock](https://github.com/jef-srl/concierge-chat-api-mock), che contiene anche il contratto delle API.

## Avvio in locale

### Demo pronta all'uso

Serve solo Docker. Clona questo repository, `concierge-chat-api-mock` e [`concierge-chat`](https://github.com/jef-srl/concierge-chat), che contiene il widget, nella stessa cartella. Poi da qui:

```bash
docker compose -f demo/compose.yaml up
```

Il primo avvio richiede qualche minuto. Quando compare "Demo pronta" apri:

- il sito: <http://localhost:8888>
- il pannello: <http://localhost:8888/wp-admin/admin.php?page=concierge-chat>, con utente `admin` e password `admin`

La demo è il sito di una scuola inventata, con corsi e campi ACF, pagine Elementor, articoli e la chat in home. Licenza e impostazioni ci sono già: nel pannello premi **Conferma e invia tutto** e poi fai una domanda alla chat, per esempio "calce".

| Comando | Effetto |
|---|---|
| `docker compose -f demo/compose.yaml stop` | Ferma la demo e conserva i dati |
| `docker compose -f demo/compose.yaml down -v` | Cancella tutto: al prossimo avvio si riparte da zero |

Usa le porte 8888, 8787 e 8788, aperte solo sul proprio computer. Se il mock o il widget sono in un'altra cartella, indicala con `MOCK_DIR` o `WIDGET_DIR`. Dopo una modifica al widget: `docker compose -f demo/compose.yaml restart widget`.

### WordPress esistente

1. Avvia il mock, con `npm start` nel suo repository, e il widget, con `npm run preview` nella cartella `widget` di `concierge-chat`.
2. Aggiungi a `wp-config.php`:

   ```php
   define( 'WP_ENVIRONMENT_TYPE', 'local' );
   define( 'CONCIERGE_CHAT_API_URL', 'http://127.0.0.1:8787' );
   ```

3. In **Concierge Chat → Licenza e shortcode** inserisci `CONCIERGE-DEMO-ACTIVE`.
4. In **Knowledge** abilita i tipi di contenuto e salva. Dopo qualche secondo ricarica la pagina, leggi test e stima e premi **Conferma e invia**.
5. Inserisci `[concierge_chat]` in una pagina.

## Configurazione da wp-config.php

| Costante | A cosa serve |
|---|---|
| `CONCIERGE_CHAT_API_URL` | Sostituisce l'indirizzo delle API scritto nel codice |
| `CONCIERGE_CHAT_LICENSE_KEY` | Sostituisce il codice di licenza salvato nel pannello |

L'indirizzo predefinito è `ApiClient::DEFAULT_URL`. Ora è un segnaposto e va cambiato quando Aidapt comunica quello di produzione.

## Valutazione e conferma

Quando si salva la knowledge, `Evaluator` manda ad Aidapt fino a tre esempi per tipo: uno corto, uno medio e uno lungo. Il pannello mostra il giudizio di qualità, i token e il peso stimati per ogni tipo e in totale. Nessun contenuto entra nella knowledge finché il suo tipo non è confermato.

Aidapt misura gli esempi e il plugin proietta il peso su tutto il tipo, usando la lunghezza media dei post. I custom field molto diversi da un contenuto all'altro restano fuori dal calcolo. Il peso reale, dopo la sincronizzazione, è nella scheda **Abbonamento**.

## Invio massivo

Ogni tipo ha i suoi pulsanti; il riepilogo in fondo alla scheda li ripete per tutti i tipi insieme.

| Pulsante | Effetto |
|---|---|
| **Ripeti il test** | Renderizza di nuovo gli esempi e aggiorna giudizio e stima |
| **Invia nuovi e modificati** | Invio differenziale: rilegge tutti i contenuti e manda solo quelli mai inviati o cambiati |
| **Reinvia tutti** | Manda tutto, anche ciò che non è cambiato |

Ogni invio e ogni eliminazione portano un numero di versione: l'ora, in millisecondi, presa prima di leggere il post. Se due invii si incrociano il servizio tiene il più recente, qualunque sia l'ordine di arrivo.

Per ogni post inviato `Syncer` salva l'impronta del documento, la data e l'eventuale errore. L'invio differenziale confronta le impronte, quindi si accorge anche di un campo aggiunto nel pannello o di uno shortcode che dà un risultato diverso. I conteggi del pannello usano invece la data di modifica del post, più veloce da leggere. Cambiando licenza le impronte si cancellano, perché la nuova knowledge è vuota.

## Lingue

Per ora si invia solo la lingua principale. Ogni documento ha già un `translation_group`, l'ID del post nella lingua principale: quando arriveranno le traduzioni, ogni lingua sarà un documento a sé con lo stesso gruppo.

## Come funziona

1. `PostWatcher` ascolta `wp_after_insert_post` e `before_delete_post`. Scarta revisioni e salvataggi automatici.
2. `SyncQueue` crea un evento WP-Cron una tantum e lo avvia a fine richiesta.
3. `Syncer` rilegge il post e decide: lo invia, lo salta se è invariato, o lo toglie dalla knowledge.
4. `DocumentBuilder` unisce il contenuto renderizzato da `Renderer`, le tassonomie e i custom field scelti.
5. `ApiClient` chiama Aidapt. Con errori temporanei la coda riprova dopo 1, 5, 25 e 125 minuti.

Prima dell'invio `Html` toglie script, stili, file incorporati come `data:` e gli shortcode di plugin non più attivi. Nel testo semplice le celle delle tabelle sono separate da `|`.

I campi ACF che collegano altri contenuti arrivano con nome e indirizzo invece dell'ID. I collegamenti a contenuti inesistenti, non pubblicati o protetti da password si omettono. Di un utente si invia solo il nome pubblico, e niente se coincide con il nome di accesso o è un'email. Le definizioni di ACF si leggono solo in `Acf`.

Il rendering avviene come visitatore anonimo, quindi i contenuti riservati agli iscritti non finiscono nella knowledge. I post protetti da password sono esclusi.

Insieme ai prompt, `SyncQueue` invia le definizioni delle tassonomie scelte. Ogni documento contiene poi i termini assegnati, con il percorso dalla radice.

Il codice di licenza resta sul server. Nella pagina va solo la chiave pubblica, che arriva con `GET /v1/license` insieme all'indirizzo dello script. Lo shortcode li usa per inserire `<concierge-chat>`, il web component della chat: si aggiorna dalla CDN, senza una nuova versione del plugin. Il plugin rilegge questi dati all'apertura del pannello, se hanno più di 15 minuti.

Se il sito usa `DISABLE_WP_CRON`, gli invii partono con il cron di sistema.

## Punti di estensione

| Filtro | A cosa serve |
|---|---|
| `concierge_chat_api_url` | Cambia l'indirizzo delle API |
| `concierge_chat_available_types` | Cambia i tipi di contenuto proposti nel pannello |
| `concierge_chat_is_eligible` | Include o esclude un singolo post |
| `concierge_chat_rendered_html` | Modifica l'HTML prima dell'invio |
| `concierge_chat_document` | Modifica il documento completo |

## Testi e traduzioni

Le API restituiscono codici, per esempio `license_expired`. Il messaggio che li accompagna è tecnico, in inglese, e non si mostra. `Messages` trasforma i codici in testi: un codice nuovo va aggiunto lì. Il plugin salva i codici e non i testi, così ognuno vede il pannello nella propria lingua.

I testi nel codice sono in inglese. La traduzione italiana è in `languages/`. Dopo aver cambiato un testo:

1. aggiorna i file con `docker compose -f demo/compose.yaml run --rm i18n`;
2. scrivi la traduzione in `languages/concierge-chat-it_IT.po`;
3. ripeti il primo comando.

I test falliscono se manca una traduzione o se un codice conosciuto non ha un testo.

## Controlli

`scripts/check.sh` esegue gli standard di codice, i test di integrazione e il controllo della coverage. È lo stesso comando della pipeline. I singoli passi:

- `composer install && composer lint` applica gli standard di codice di WordPress, scritti in `phpcs.xml.dist`. `composer fix` corregge la formattazione.
- `docker compose -f demo/compose.yaml run --rm test` esegue i test di integrazione su un sito separato dalla demo, con ACF ed Elementor attivi.
- `TEST_API_URL=http://host.docker.internal:8790 docker compose -f demo/compose.yaml run --rm test` esegue gli stessi test con il [backend](https://github.com/jef-srl/concierge-chat) in locale al posto del mock. Il suo README spiega come avviarlo.
- Dal repository del backend, `docker compose -f compose.site.yaml run --rm plugin` avvia tutto ed esegue gli stessi test.
- `WP_LOAD=/percorso/wp-load.php php tests/integration.php` prova il plugin su un WordPress locale collegato al mock. Azzera le impostazioni del plugin. La prova delle pagine Elementor parte solo se Elementor è attivo.

### Coverage

Il minimo è in `coverage.txt` e può solo salire. In locale si alza da solo quando i test migliorano: il file va nel commit. La pipeline si ferma se la coverage scende o se il minimo è stato abbassato.

## Rilascio

1. Scrivi la stessa versione in `concierge-chat.php` (due punti) e in `readme.txt`.
2. Pubblica il tag, per esempio `v0.2.0`.

La pipeline esegue tutti i test. Solo se passano crea `concierge-chat.zip`, che si può creare anche a mano con `scripts/build.sh`. Il caricamento sullo store è ancora manuale.

Il mock è in un repository privato: nelle impostazioni di GitHub serve il segreto `MOCK_READ_TOKEN`, con la sola lettura di `concierge-chat-api-mock`.

## Limiti della bozza

- Il rendering di Elementor è provato con la versione 4.4.4. Quello di WPBakery usa le sue API ma non è ancora stato provato con il plugin installato.
- Lo stesso vale per il riconoscimento della lingua con WPML e Polylang.
- Una modifica ai soli custom field, fatta senza salvare il post, non genera un invio. Lo stesso vale per un termine rinominato o spostato e per un contenuto collegato che cambia titolo o non è più pubblico: se ne accorge l'invio differenziale.
- La sincronizzazione completa lavora per circa 20 secondi alla volta. Su siti grandi riprende alla visita successiva o con il cron di sistema.
- Nel testo semplice una cella che occupa più righe compare solo nella prima. L'HTML conserva la struttura completa.
- I campi ACF con immagini e file arrivano ancora come ID.
