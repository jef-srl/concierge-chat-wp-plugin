# Concierge Chat, plugin WordPress

Leggi prima `README.md`: spiega avvio, flusso, filtri e limiti della bozza.

## Contesto

- JEF sviluppa e pubblica il plugin. Aidapt sviluppa il backend. "Concierge Chat" è un nome provvisorio.
- Il backend è in `jef-srl/concierge-chat`. I test e la demo usano quello simulato in `tests/mock`: non servono altri repository né token.
- Se cambia la forma di una chiamata, aggiorna insieme plugin, backend e mock (`src/schemas.ts`, `openapi.yaml` e test).
- Documentazione di progetto: pagina Quill "Descrizione del progetto", sotto "Plugin WordPress Aidapt".

## Vincoli

- PHP 8.0 e WordPress 6.2 come minimo. Nessuna dipendenza a runtime: lo zip per lo store usa l'autoloader in `concierge-chat.php`.
- Testi in inglese nel codice, italiano in `languages/`. Gli errori delle API sono codici: si traducono solo in `Messages` e si salvano come codici.
- Il codice di licenza resta sul server. Nella pagina va solo la chiave pubblica.
- Nel pannello non si nomina Aidapt. Il `readme.txt` invece deve dichiarare il servizio esterno.
- Niente rendering né chiamate alle API durante il salvataggio di un post: passano da `SyncQueue`.
- Un tipo di contenuto si invia solo dopo la conferma nel pannello (`Settings::is_eligible`).
- Le pagine sono sempre incluse (`Settings::ALWAYS_ON`).
- `$id` non va usato come variabile globale nei test: `setup_postdata()` la sovrascrive.

## Controlli prima di un commit

- `scripts/check.sh`: standard di codice, test su WordPress e coverage. Se alza `coverage.txt`, il file va nel commit. Non abbassarlo mai.
- `pnpm check` in `tests/mock`, se cambia il mock.

Commit in formato Conventional Commits, in italiano, senza righe di attribuzione.
Prima di aggiungere un pacchetto, verifica che la versione sia uscita da almeno un giorno; altrimenti chiedi conferma.
