# Implementation plan - Bot Telegram

Fonte dei requisiti: `analisi-botTelegram.md` (21/11/2026). Questo piano dice **come** si realizza; le regole di dominio non cambiano.

Stato: **eseguito: fasi A, B e C scritte (2026-12-04)**. Restano le verifiche a mano della sezione 7.

## 1. Stato di partenza (analizzato)

- Nel repository non esiste `.agent/rules/`: nessuna regola di progetto specifica oltre al flusso descritto nel README.
- Le regole del calendario stanno in `CalendarScheduler` e `SessionSwapService`; i controller (`EventController`, `SessionSwapController`) le richiamano. `SessionSwapService::request()` autorizza già con `Gate::forUser($by)`.
- Il log delle modifiche (`EventObserver`) usa `Auth::id() ?? $event->created_by` come autore. **Fuori da una richiesta web (bot) non c'è un utente autenticato**: senza accorgimenti ogni modifica fatta dal bot risulterebbe scritta dal creatore originale della sessione. Il bot deve quindi impostare l'utente collegato con `Auth::setUser()` per la durata di ogni aggiornamento (requisito 8 dell'analisi: «utente collegato come autore»).
- Gli eventi (creazione, spostamento, eliminazione) passano sempre da transazioni (`CalendarScheduler::withLock`). Un messaggio non deve partire se la transazione viene annullata: serve `DB::afterCommit`.
- Uno scambio muove due sessioni con due `save()` successivi nella stessa transazione, con `logContext` (`reason = swap`, `swap_with_event_id`, `request_ids`): da qui si ricava **un solo messaggio** per scambio.
- `AuthController::login` usa già `redirect()->intended()`; `register` no (va al calendario): serve per completare il collegamento dopo la registrazione dal link del bot.
- Code: `QUEUE_CONNECTION=database` con il worker già in produzione; nei test `sync`, cache `array`.
- `ImportOptions` ha già gli orari predefiniti 21:30–00:00 (riusati dal bot nella fase B).

## 2. Assunzioni (i punti della sezione 13 dell'analisi non hanno avuto correzioni)

| Punto | Assunzione |
|---|---|
| 3. Suono | Con suono: creazione e annullamento. **Senza suono** (`disable_notification`): spostamenti, richieste in attesa, riepilogo import. |
| 6. Canale personale | Predefinito «entrambe» (fase C). |
| 7. «Offri scambio» | Incluso (fase B). È un solo pulsante: si toglie in un punto. |
| 8. Ordine | A → B → C come proposto. |
| Libreria | **Scrittura a mano** con `Http` di Laravel, nessun pacchetto nuovo. Motivo: da questo ambiente non si può eseguire `composer require` né aggiornare `composer.lock` (il `Dockerfile` installa dal lock), quindi `nutgram/nutgram` non è installabile in modo verificabile. Il client è piccolo e isolato (`TelegramClient`), sostituibile in futuro. |
| Azioni condivise (`App\Actions\*`) | Spostate dalla fase A alla **fase B**: servono solo quando il bot scrive sulle sessioni. Estrarle ora sarebbe un refactoring senza utilizzatore e senza poter lanciare i test. |

## 3. Decisioni tecniche

- **Trasporto**: webhook `POST /telegram/webhook` con header `X-Telegram-Bot-Api-Secret-Token` confrontato con `hash_equals`; se il segreto non è configurato la rotta risponde sempre 403. Rotta senza CSRF né sessione. Risponde sempre 200 (errori in `report()`), duplicati scartati per `update_id` (cache). In sviluppo: `php artisan telegram:poll` (long polling, stesso `BotHandler`). In produzione: `php artisan telegram:set-webhook` (una volta, dopo il deploy).
- **Autenticazione in privato**: `telegram_links.telegram_user_id` (non falsificabile) → utente del sito. Nessuna password su Telegram.
- **Collegamento**: token casuale mostrato una sola volta, salvato come `sha256`, monouso, scadenza 10 minuti.
  - Da bot: `/collega` → link `…/telegram/link/{token}` → pagina (ospite: Accedi / Registrati, poi ritorno alla pagina; loggato: «Collega» con conferma) → bot scrive «Collegato come …».
  - Dal sito: Profilo → «Collega Telegram» → `https://t.me/<bot>?start=link_<token>` → il bot completa il collegamento.
  - Un Telegram = un account del sito e viceversa; conflitti con messaggio chiaro.
- **Notifiche**: osservatori `EventTelegramObserver` e `SessionSwapRequestTelegramObserver`, **separati** da `EventObserver` (che resta com'è). Il testo del messaggio si costruisce nell'osservatore (istantanea dei dati) e si invia con `DB::afterCommit` → job `SendTelegramMessage` in coda (retry con backoff, rispetto di `retry_after` di Telegram; se il topic non esiste più lo azzera e avvisa in privato i CD collegati; il sito non dipende mai da Telegram).
  - Scambio: il primo `updated` viene tenuto in memoria, il secondo compone il messaggio unico.
  - Import: `TelegramNotifier::muted()` attorno al commit e un solo riepilogo alla fine.
  - Solo titolo/descrizione: nessun messaggio.
- **Pulsanti URL**: omessi se l'URL è `localhost`/loopback (Telegram rifiuta l'intero messaggio).
- **Dati**: `telegram_links`, `telegram_link_tokens`, `telegram_settings` (chiave/valore: `group_chat_id`, `topic_id`) in fase A; `telegram_conversations` in fase B; colonna `notification_channel` in fase C.

## 4. Fase A (scritta il 2026-12-01)

### 4.1 Database e configurazione
- [x] Migrazioni `telegram_links`, `telegram_link_tokens`, `telegram_settings`.
- [x] Modelli `TelegramLink`, `TelegramLinkToken`, `TelegramSetting`; relazione `User::telegramLink()`.
- [x] `config/services.php` (`telegram.token`, `.bot_username`, `.webhook_secret`) e `.env.example`.

### 4.2 Client, messaggi, notifiche
- [x] `App\Services\Telegram\TelegramClient` + `TelegramException`.
- [x] `MessageFormatter` (HTML, date in italiano, pulsanti, suddivisione in messaggi ≤ 4000 caratteri).
- [x] `TelegramNotifier` (destinazione, mute, riepilogo import, avviso topic mancante).
- [x] Job `SendTelegramMessage`.
- [x] `EventTelegramObserver` (creata, spostata, annullata, scambio unico) e `SessionSwapRequestTelegramObserver` (richiesta in attesa); registrazione in `Event` / `SessionSwapRequest`.
- [x] `CalendarImportService::commit`: notifiche silenziate + un riepilogo.

### 4.3 Bot
- [x] `TelegramLinker` (token, collegamento da bot e da sito, scollegamento).
- [x] `App\Telegram\Context`, `BotHandler` (parsing comandi e callback, gruppo non autorizzato, `Auth::setUser` per ogni update), comandi `start`, `aiuto`, `collega`, `scollega`, `settimana`, `imposta_topic` (+ callback `topic:set`, `unlink:yes`).
- [x] `WeekSchedule` (settimana lunedì-domenica, filtro «mie»).
- [x] `TelegramWebhookController` + rotta; comandi Artisan `telegram:set-webhook`, `telegram:poll`.

### 4.4 Sito
- [x] `TelegramLinkController` (pagina del link, conferma, avvio dal profilo, scollegamento) + vista `telegram/link.blade.php`.
- [x] Sezione «Telegram» in `profile/edit.blade.php`.
- [x] `AuthController::register` → `redirect()->intended()`.

### 4.5 Test (scritti, da lanciare a mano)
- [x] `tests/Concerns/FakesTelegram.php` (config, payload di esempio, `Http::fake`).
- [x] `TelegramWebhookTest`, `TelegramLinkingTest`, `TelegramNotificationsTest`, `TelegramWeekCommandTest`, `TelegramSetTopicTest`.

### 4.6 Documentazione
- [x] README: sezione «Bot Telegram» (configurazione BotFather, variabili, webhook, polling, comandi, mappa del codice, test).
- [x] `todo.md` (Fase 34) allineato.

## 5. Fase B (scritta)

- `App\Actions\{CreateEvent, UpdateEvent, CancelEvent}`: logica oggi in `EventController::store/update/destroy` (incluso `fulfillWaiting` dopo spostamento/annullamento); i controller le richiamano, comportamento invariato; autorizzazione con `Gate::forUser($by)` dentro l'azione; test esistenti verdi.
- Tabella `telegram_conversations` (utente, flusso, passo, dati JSON, scadenza) per i flussi a passi e il testo libero.
- Comandi `/nuova`, `/sposta`, `/annulla`, `/modifica`, `/richieste`, riepilogo + conferma prima di ogni azione che scrive; giorni proposti con i posti liberi (`CalendarScheduler::dayAvailability`), orario predefinito 21:30–00:00.
- Deep link dai messaggi del gruppo: «Proponi una sessione per questo giorno» (`start=new_<data>`) e «Offri scambio» (`start=swap_<id>`).
- Test per ogni comando (permessi, errori di regola con gli stessi messaggi del sito, autore nel log).

## 6. Fase C (scritta)

- `/assemblea` e `/evento` (solo staff), `/modifica` e `/annulla` anche per loro.
- Canale `TelegramChannel` per le notifiche Laravel; `SessionMoved` e `SessionSwapped` con `toTelegram`; colonna `telegram_links.notification_channel` (email / telegram / entrambe, predefinito entrambe) e selettore nel Profilo.
- `/profilo` e pulsanti «Apri nel browser» (profilo; gruppi, stanze, utenti, import, log secondo il ruolo).

## 7. Cosa non si può verificare da qui

Verificato il 2026-12-04: 295 test verdi, `migrate` in dev, bot creato e variabili configurate. Restano a mano:
- `migrate` in produzione (lo fa il `deploy.sh`).
- Creare il bot dedicato con BotFather, mettere `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET` nel `.env` del server (mai nel repository; il token incollato in chat per `deploy.sh` riguarda un altro bot e va comunque revocato, vedi Fase 32).
- `php artisan telegram:set-webhook` dopo il primo deploy (il `deploy.sh` esegue solo `migrate`).
- Aggiungere il bot al gruppo, scrivere `/imposta_topic` nel topic «presenza» e provare una sessione di prova.
