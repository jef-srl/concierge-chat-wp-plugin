# Concierge Chat per WordPress

Plugin che aggiunge al sito un chatbot basato sui contenuti di WordPress. Invia i contenuti scelti al backend sviluppato da Aidapt e mostra la chat con uno shortcode o con un pulsante flottante.

Il backend è in [concierge-chat](https://github.com/jef-srl/concierge-chat). I test e la demo ne usano uno simulato, in [`tests/mock`](tests/mock): non serve altro per controllare e rilasciare il plugin.

## Avvio in locale

### Demo pronta all'uso

Serve solo Docker. Per vedere anche la chat, clona accanto a questo repository [`concierge-chat`](https://github.com/jef-srl/concierge-chat), che contiene il widget. Poi da qui:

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

Usa le porte 8888, 8787 e 8788, aperte solo sul proprio computer. Se il widget è in un'altra cartella, indicala con `WIDGET_DIR`. Dopo una modifica al widget: `docker compose -f demo/compose.yaml restart widget`.

### WordPress esistente

1. Avvia il mock, con `pnpm install` e `pnpm start` in `tests/mock`, e il widget, con `pnpm preview` nella cartella `widget` di `concierge-chat`.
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

L'indirizzo predefinito è `ApiClient::DEFAULT_URL`, cioè la produzione.

## Aspetto della chat

La scheda **Aspetto** decide dove si vede la chat e con quali testi. Le scelte stanno nell'opzione `concierge_chat_appearance`.

| Scelta | Effetto |
|---|---|
| **Dove mostrare la chat** | Solo dove c'è lo shortcode, oppure anche un pulsante flottante in tutte le pagine del sito |
| **Posizione del pulsante** | In basso a destra o a sinistra |
| **Titolo**, **Messaggio di benvenuto** | Se vuoti valgono quelli del widget, nella lingua della pagina |
| **Colore principale** | Se vuoto vale quello del widget, oppure `--concierge-chat-accent` nel CSS del sito |

Titolo, saluto e colore valgono anche per lo shortcode. Una pagina con lo shortcode non mostra anche il pulsante. La modalità flottante richiede il widget 0.2.0 o successivo.

La conversazione continua cambiando pagina, finché il visitatore non preme **Nuova conversazione** o chiude la scheda. Se ne occupa il widget, che conserva codice e messaggi nel browser.

## Prova della chat

La scheda **Prova** mostra nel pannello la stessa chat dei visitatori: usa lo shortcode, quindi le impostazioni salvate e i contenuti già inviati. Le domande contano nel limite mensile del piano.

**Azzera la conversazione** preme il pulsante **Nuova conversazione** del widget, l'unico nella sua intestazione quando la chat sta nella pagina: se il widget cambia, va controllato anche questo.

Il servizio accetta le domande solo dal sito legato alla licenza. Se il pannello ha un dominio diverso dal sito, la chat di prova risponde che non è disponibile.

## Modello di IA

La scheda **Risposte** permette di scegliere il modello che risponde ai visitatori. L'elenco arriva da `GET /v1/license` (`Account::models`), con il predefinito al primo posto: se il servizio ne offre uno solo la scelta non compare. Accanto ai modelli che possono elaborare i dati fuori dall'Unione europea c'è un avviso.

La scelta sta nell'opzione `concierge_chat_prompts` e parte con `PUT /v1/config`, nel campo `model`. Vale solo per le risposte: non serve inviare di nuovo i contenuti. Se il modello salvato non c'è più, il servizio usa il predefinito e il pannello mostra quello.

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

Si invia solo la lingua principale di WPML o Polylang, qualunque sia la lingua scelta nel pannello. I tipi di contenuto che non si traducono e i contenuti senza lingua partono sempre. Un contenuto che esiste solo in un'altra lingua non parte.

`Language` usa gli hook di WPML, che Polylang offre uguali. Un sito con Polylang che li ha spenti (`PLL_WPML_COMPAT` a `false`) invierebbe tutte le lingue.

Ogni documento ha già un `translation_group`, l'ID del post nella lingua principale: quando arriveranno le traduzioni, ogni lingua sarà un documento a sé con lo stesso gruppo.

## Come funziona

1. `PostWatcher` ascolta `wp_after_insert_post` e `before_delete_post`. Scarta revisioni e salvataggi automatici.
2. `SyncQueue` crea un evento WP-Cron una tantum e lo avvia a fine richiesta.
3. `Syncer` rilegge il post e decide: lo invia, lo salta se è invariato, o lo toglie dalla knowledge.
4. `DocumentBuilder` unisce il contenuto renderizzato da `Renderer`, le tassonomie e i custom field scelti.
5. `ApiClient` chiama Aidapt. Con errori temporanei la coda riprova dopo 1, 5, 25 e 125 minuti.

Prima dell'invio `Html` toglie script, stili, file incorporati come `data:` e gli shortcode di plugin non più attivi. Il resto parte come lo mostra WordPress, custom field compresi: il documento contiene solo HTML e il testo lo ricava il servizio.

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

`scripts/check.sh` esegue gli standard di codice, i test di integrazione e il controllo della coverage. È lo stesso comando della pipeline, che controlla anche il mock con `pnpm check` in `tests/mock`. I singoli passi:

- `composer install && composer lint` applica gli standard di codice di WordPress, scritti in `phpcs.xml.dist`. `composer fix` corregge la formattazione.
- `docker compose -f demo/compose.yaml run --rm test` esegue i test di integrazione su un sito separato dalla demo, con ACF ed Elementor attivi, poi li ripete con Polylang.
- `TEST_API_URL=http://host.docker.internal:8790 docker compose -f demo/compose.yaml run --rm test` esegue gli stessi test con il [backend](https://github.com/jef-srl/concierge-chat) in locale al posto del mock. Il suo README spiega come avviarlo.
- Dal repository del backend, `docker compose -f compose.site.yaml run --rm plugin` avvia tutto ed esegue gli stessi test.
- `WP_LOAD=/percorso/wp-load.php php tests/integration.php` prova il plugin su un WordPress locale collegato al mock. Azzera le impostazioni del plugin. La prova delle pagine Elementor parte solo se Elementor è attivo.

### Coverage

Il minimo è in `coverage.txt` e può solo salire. In locale si alza da solo quando i test migliorano: il file va nel commit. La pipeline si ferma se la coverage scende o se il minimo è stato abbassato.

## Rilascio

1. Scrivi la nuova versione in `concierge-chat.php` (due punti) e in `readme.txt`, dove vanno aggiunte anche le novità.
2. Porta la modifica su `main`.

A ogni modifica su `main` la pipeline esegue tutti i test. Se la versione non è ancora pubblicata crea il tag e il [rilascio](https://github.com/jef-srl/concierge-chat-wp-plugin/releases), con `concierge-chat.zip` e `info.json`. Se la versione non cambia non pubblica nulla.

Per provare un rilascio usa una versione con il trattino, per esempio `0.3.0-beta`: i siti non la vedono. `scripts/build.sh` crea gli stessi file in `dist/`, anche in locale.

### Aggiornamenti dei siti

WordPress controlla circa ogni 12 ore `info.json` dell'ultimo rilascio e installa da solo la nuova versione. Se ne occupa `Updates`, che attiva gli aggiornamenti automatici del plugin alla prima apertura della bacheca, una volta sola: chi li spegne dalla pagina **Plugin** li ritrova spenti.

Un rilascio arriva quindi su tutti i siti senza altre conferme. Dove gli aggiornamenti automatici sono vietati, per esempio con `DISALLOW_FILE_MODS` o `AUTOMATIC_UPDATER_DISABLED`, la nuova versione si installa a mano. **Il repository deve restare pubblico**: altrimenti i siti non vedono i rilasci.

Lo store di WordPress.org non ammette aggiornamenti da altre fonti: prima di caricarci il plugin vanno tolti `src/Updates.php`, la sua riga in `Plugin.php`, i suoi test e `Update URI`.

## Limiti della bozza

- Il rendering di Elementor è provato con la versione 4.4.4. Quello di WPBakery usa le sue API ma non è ancora stato provato con il plugin installato.
- La scelta della lingua è provata con Polylang 3.9.3. Di WPML, che è a pagamento, i test simulano gli hook documentati.
- Una modifica ai soli custom field, fatta senza salvare il post, non genera un invio. Lo stesso vale per un termine rinominato o spostato e per un contenuto collegato che cambia titolo o non è più pubblico: se ne accorge l'invio differenziale.
- La sincronizzazione completa lavora per circa 20 secondi alla volta. Su siti grandi riprende alla visita successiva o con il cron di sistema.
- I campi ACF con immagini e file arrivano ancora come ID.
