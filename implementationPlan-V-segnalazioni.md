# Implementation plan - Segnalazioni / richieste

## Obiettivo

Dare a chi usa il sito un posto dove **segnalare o chiedere qualcosa** al CD, senza passare da chat sparse:

- un **bug** spuntato fuori;
- una **funzione scomoda** da rendere più comoda;
- la richiesta di una **nuova funzione**;
- una **domanda** per capire come funzionano le cose.

Il CD vede tutto in un elenco, risponde e segna a che punto è la segnalazione. Chi ha scritto la vede e riceve un avviso quando c'è una risposta.

## Analisi in parole semplici

Oggi non esiste niente di simile: chi trova un problema lo dice a voce o su Telegram e la cosa si perde. Il sito ha già tutto quello che serve per farlo bene:

- **Chi è chi**: utenti con ruolo `ADMIN`, `CD`, `Membro` (`User::isStaff()` = Admin e CD, stessi poteri).
- **Come si avvisano le persone**: le notifiche personali (`SessionMoved`, `SessionSwapped`) vanno per email e/o Telegram secondo la scelta dell'utente (`TelegramLink::channelsFor()`). Le riuso così com'è.
- **Come sono fatte le pagine**: riquadri `.panel`, campi `.field`, badge `.badge`, voci di menu in `layouts/partials/nav-links.blade.php`, tema chiaro e scuro già gestiti.

Cosa si aggiunge: una tabella delle segnalazioni, una dei messaggi di una segnalazione (una piccola conversazione tra chi ha scritto e il CD), tre pagine (elenco, nuova, dettaglio) e due notifiche.

## Decisioni prese (da confermare se non vanno bene)

Non ho potuto chiedere prima di scrivere il piano, quindi ho scelto i default più semplici e coerenti con il resto del sito. Sono tutti facili da cambiare.

| Tema | Decisione |
|---|---|
| Chi può scrivere | Qualsiasi utente **loggato**, anche con email non verificata (potrebbe voler segnalare proprio un problema con la verifica). Gli ospiti no (niente spam). |
| Tipi | `bug` (Problema), `improvement` (Funzione scomoda da migliorare), `feature` (Nuova funzione), `question` (Domanda su come funziona). |
| Stati | `open` (Aperta) → `in_progress` (In lavorazione) → `resolved` (Risolta) oppure `rejected` (Non accolta). Il CD può cambiarli in qualsiasi direzione (anche riaprire). Chiusa = risolta o non accolta. |
| Chi vede cosa | Chi scrive vede **solo le proprie**; CD e Admin vedono **tutte**. Nessuna segnalazione è pubblica. |
| Conversazione | Chi ha scritto e il CD si scambiano messaggi nella pagina di dettaglio. Se la segnalazione è chiusa, solo il CD può ancora scrivere (chi ha aperto non può più, deve aprirne una nuova o chiedere al CD di riaprirla). |
| Allegati | Nessuno in questa versione. C'è un campo facoltativo «pagina in cui è successo» (testo/URL), preriempito dal link «Segnala un problema» quando serve. |
| Avvisi | **Nuova segnalazione** → avviso a tutti i CD/Admin con email verificata. **Risposta del CD o cambio stato** → avviso a chi ha scritto (non a chi ha fatto l'azione). **Messaggio di chi ha scritto** → avviso ai CD/Admin. Canale = preferenza personale (email / Telegram / entrambe), come per le altre notifiche. Le notifiche sono in coda. |
| Utente eliminato | La segnalazione resta (`user_id` → `NULL`, mostrata come «Utente eliminato»), come già fatto per eventi e log. |
| Antispam | `throttle` sulle rotte di scrittura. |
| Fuori ambito | Nessun comando Telegram per le segnalazioni, nessuna assegnazione a una persona del CD, nessun voto/«+1». Possibili in seguito. |

## Passi

### 1. Migrazione
`database/migrations/2026_12_18_100000_create_reports_tables.php`
- `reports`: `id`, `user_id` (FK `users`, `nullOnDelete`, nullable), `type`, `title` (150), `description` (text), `page_url` (nullable, 500), `status` (default `open`), `closed_at` (nullable), `closed_by` (FK `users`, `nullOnDelete`, nullable), timestamps; indici su `status` e `user_id`.
- `report_comments`: `id`, `report_id` (FK, `cascadeOnDelete`), `user_id` (FK, `nullOnDelete`, nullable), `body` (text), timestamps.

### 2. Modelli
- `App\Models\Report`: costanti `TYPES` e `STATUSES` (valore => etichetta), helper `typeLabel()`, `statusLabel()`, `statusBadgeClasses()`, `isClosed()`, scope `open()`, relazioni `author()`, `closer()`, `comments()`.
- `App\Models\ReportComment`: relazioni `report()`, `author()`.
- `User::reports()` (HasMany).

### 3. Autorizzazioni (`AppServiceProvider`)
- `manage-reports`: staff.
- `view-report` (`User`, `Report`): staff o autore.
- `comment-report` (`User`, `Report`): staff, oppure autore se la segnalazione non è chiusa.

### 4. Controller e rotte
`App\Http\Controllers\ReportController`, rotte nel gruppo `auth` (senza `verified`):

| Metodo | URL | Nome | Note |
|---|---|---|---|
| GET | `/reports` | `reports.index` | membro: le sue; staff: tutte, con filtri `?status=` e `?type=` e scheda «Solo aperte» di default |
| GET | `/reports/create` | `reports.create` | `?type=` e `?page=` preriempiono il modulo |
| POST | `/reports` | `reports.store` | throttle 10/min; valida tipo, titolo (max 150), descrizione (max 5000), pagina (max 500) |
| GET | `/reports/{report}` | `reports.show` | `Gate view-report` |
| POST | `/reports/{report}/comments` | `reports.comments.store` | throttle 20/min; `Gate comment-report` |
| PUT | `/reports/{report}/status` | `reports.status` | solo staff; aggiorna `status`, `closed_at`, `closed_by` |

### 5. Notifiche
- `App\Notifications\ReportCreated` (a staff): tipo, titolo, autore, link.
- `App\Notifications\ReportActivity` (a chi deve sapere): messaggio nuovo o cambio stato, con estratto e link. Stesso schema di `SessionMoved`: `via()` = `TelegramLink::channelsFor()`, `toMail()`, `toTelegram()`, `ShouldQueue`.
- Invio dentro il controller dopo il salvataggio, mai bloccante per l'utente.

### 6. Viste (stile del sito, tema chiaro/scuro)
- `reports/index.blade.php`: riquadri a elenco con badge tipo e stato, data, autore (solo staff), numero messaggi; filtri per lo staff; pulsante «Nuova segnalazione».
- `reports/create.blade.php`: scelta del tipo (4 opzioni con una riga di spiegazione ciascuna), titolo, descrizione, pagina facoltativa.
- `reports/show.blade.php`: intestazione con badge, descrizione, conversazione, modulo risposta, e per lo staff il modulo cambio stato.
- Voce di menu «📨 Segnalazioni» (desktop e mobile) in `nav-links.blade.php`; nel footer un link discreto «Segnala un problema» verso `reports.create?type=bug&page=<url corrente>`.

### 7. Test (Pest/PHPUnit)
`tests/Feature/ReportsTest.php`:
- ospite reindirizzato al login; utente loggato (anche non verificato) crea una segnalazione; validazione di tipo/titolo/descrizione;
- il membro vede solo le proprie, lo staff tutte, filtri per stato e tipo;
- un membro non apre la segnalazione di un altro (403), lo staff sì;
- commenti: autore e staff sì, altro membro no, autore su segnalazione chiusa no, staff su chiusa sì;
- cambio stato: solo staff, `closed_at`/`closed_by` valorizzati e azzerati alla riapertura;
- notifiche (`Notification::fake()`): nuova segnalazione → staff verificato (non il membro, non lo staff non verificato); risposta dello staff → autore; messaggio dell'autore → staff; nessun avviso a chi ha fatto l'azione;
- eliminazione dell'autore: la segnalazione resta con `user_id` nullo;
- link in menu e nel footer presenti solo per utenti loggati.

### 8. Documentazione e chiusura
- README: sezione «Segnalazioni» (decisioni sopra, mappa del codice, elenco test) e aggiornare Gate e Mappa del Codice.
- `todo.md`: Fase 36 allineata (spuntare le voci fatte).
- Versione: incremento `APP_VERSION_SECONDARY` (`bash/all.sh -p` equivalente, a mano su `.env-overrides`) perché è una funzione nuova.
- Branch `feature/segnalazioni` → push → merge in `main` → push.
- A lavoro finito rinominare questo file in `implementationPlan-V-segnalazioni.md`.

## Da eseguire a mano dopo l'implementazione
- `php artisan migrate` (il deploy lo fa già) e `php artisan test` sulla propria macchina (qui i test girano su SQLite in memoria, come nella suite).
- Prova nel browser: creare una segnalazione da Membro, rispondere da CD, controllare le notifiche (email e Telegram) con il worker attivo.
