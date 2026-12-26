# Calendario Cavalcalupi

Applicazione web per la gestione degli eventi associativi, assemblee e sessioni di gioco di ruolo per l'**Associazione Culturale e Ludica Cavalcalupi**, con sincronizzazione automatica tramite **feed ICS personalizzato**.

---

## 🚀 Stack Tecnologico
- **Backend:** Laravel 12 (PHP 8.2+)
- **Database:** MariaDB
- **Frontend / UI:** Tailwind CSS v4 + BladewindUI + Vite
- **Pacchetti Chiave:**
  - `spatie/laravel-permission`: Controllo accessi basato su ruoli (RBAC).
  - `spatie/icalendar-generator`: Generazione di feed ICS dinamici compatibili con Google Calendar, Apple Calendar, Thunderbird, Outlook.
  - `phpoffice/phpspreadsheet`: Lettura del foglio Excel mensile per l'import del calendario (richiede `ext-gd` e `ext-zip`).
  - `resend/resend-php`: Mailer Resend usato in produzione per le email (verifica indirizzo, spostamenti e scambi di sessioni).
  - FullCalendar (`@fullcalendar/*`, via npm + Vite): calendario visuale.
  - Pest / PHPUnit: suite di test.
  - `opcodesio/log-viewer`: Interfaccia avanzata di consultazione log (`/log-viewer`), riservata all'Amministratore.

---

## 🐳 Infrastruttura Docker

L'infra segue lo stesso schema del progetto `unlimiteddb` (source of truth: i suoi `docker-compose.yml` e `docker-compose.dev.yml`). Un'unica immagine (`Dockerfile` multi-stage: composer, Vite, icone, PHP-FPM) usata da `app` e `worker`.

| | Produzione (`docker-compose.yml`) | Sviluppo (`docker-compose.dev.yml`) |
|---|---|---|
| Immagine | `ghcr.io/rickymandich/calendario-cavalcalupi:main` (costruita su GitHub) | `calendario-cavalcalupi:dev` |
| Accesso | Traefik, `calendario-cavalcalupi.mandich.dev` (rete esterna `proxy`) | `http://localhost:8000` |
| MariaDB | solo rete interna | esposta su `localhost:3307` |
| Utente DB | `calendario_cavalcalupi` senza password, subnet `172.24.0.0/24` | idem, subnet `172.25.0.0/24`, password da `DB_PASSWORD` nel `.env` (può essere vuota) |
| Asset Vite/icone | volume `build_assets` su `public/build` | bind mount `./public/build` |
| Worker | supervisor: 2 `queue:work` + `schedule:work` | solo `queue:work` |

Note:
- Il servizio `worker` di produzione esegue anche `schedule:work`: è quello che lancia `app:deactivate-groups` il 15 agosto.
- Ad ogni avvio l'entrypoint (`docker/entrypoint.sh`) ricopia gli asset compilati dall'immagine (`/opt/build-assets`) in `public/build`, così il mount in dev non serve mai asset vecchi.
- Le subnet dei due progetti sono diverse (`unlimiteddb` dev usa `172.30.0.0/24`) e così la porta del DB di sviluppo (3307), per poterli avviare insieme.
- nginx serve gli asset da `/var/www/build` (volume `build_assets` in produzione, bind `./public/build` in dev) con `location /build/ { alias ... }`. Non va montato `build_assets` dentro `/var/www/html/public/build`: `./public` è montato in sola lettura e `public/build` è in `.gitignore`, quindi sul server non esiste e Docker non può creare il mountpoint (nginx non parte con `read-only file system`).
- `.dockerignore` esclude i dati di runtime di `storage/` (`app/private`, `app/public`, `logs`, `framework/*`): sono montati come volume e i file creati dal container (`www-data`) possono avere permessi `0700`, per cui `docker compose build` sul server falliva con `error from sender: open .../storage/app/private/imports: permission denied` (deploy bloccato, sito fermo alla versione precedente). Se compare un errore simile su un'altra cartella, aggiungerla al `.dockerignore`. Poiché le cartelle escluse non entrano nell'immagine, lo stage `composer-builder` del `Dockerfile` le ricrea con `mkdir -p` prima di `composer dump-autoload`: senza `storage/framework/views` lo script `artisan package:discover` fallisce con `Please provide a valid cache path`.
- In produzione l'app sta dietro Cloudflare e Traefik, che terminano il TLS: `bootstrap/app.php` dichiara i proxy fidati (`trustProxies(at: '*')`) così Laravel genera URL `https://` (link del feed ICS, asset). Senza, il link ICS mostrato nel modale era `http://` e Google Calendar non riusciva a sincronizzarlo.

**Deploy.** Il push su `main` lancia `.github/workflows/deploy.yml`: il job `build` compila l'immagine su GitHub e la pubblica su `ghcr.io/rickymandich/calendario-cavalcalupi` (tag `main` e `sha-<commit>`); il job `deploy` esegue via SSH (secret `SSH_HOST`, `SSH_USER`, `SSH_PRIVATE_KEY`) `/home/ubuntu/scripts/deploy-image.sh calendario-cavalcalupi main` (lo script vive sul server, non nel repository). La VM non compila nulla: fa `git pull`, scarica l'immagine, `up -d` ed esegue gli hook in `deploy/` (`post-deploy.sh`: `migrate --force`, `queue:restart`, riavvio di nginx). I push che toccano solo file `.md` non fanno deploy. Se il nuovo container non diventa sano, l'immagine precedente resta disponibile con il tag `:previous`. Le notifiche sono descritte in «Test, build e notifiche». Build a mano sul server, in emergenza: `docker compose build && docker compose up -d`. L'immagine di produzione non contiene `composer` ed `npm`: per controllare un pacchetto usare `ls vendor/<vendor>` nel container. La versione mostrata nel footer viene da `.env-overrides` (vedi «Configurazione Environment»). Ogni release sale di versione con `bash/all.sh`.

```bash
# sviluppo
docker compose -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.dev.yml exec app php artisan migrate --seed

# produzione
docker compose up -d --build
docker compose exec app php artisan migrate --force
```

---

## 🎨 Palette e Componenti UI

Il sito usa una palette **verde e bianco** con tema chiaro e **tema scuro** (le scale di colore sono specchiate sotto `.dark`, vedi «Modalità scura»). I colori sono definiti in un solo punto, `resources/css/app.css`:

- `@theme` → scala `brand-50 … brand-950` (verde, `brand-600` = `#16a34a`, `brand-700` = `#15803d`). Si usa come qualsiasi colore Tailwind: `bg-brand-600`, `text-brand-800`, `border-brand-100`. **Per cambiare colore al sito basta modificare questa scala.**
- `@layer components` → classi riutilizzate nelle viste: `.panel` (card bianca con bordo verde chiaro), `.field` / `.field-label` (input, select, textarea), `.btn-primary` (azione principale verde), `.btn-secondary` (azione secondaria bianca con bordo verde), `.badge` (etichetta arrotondata con bordino: ruoli e stati), più `.site-footer` e `.modal-overlay`, che leggono le variabili semantiche (`--surface`, `--footer-bg`, `--overlay`) così seguono il tema. Eventuali variazioni locali (es. padding) si aggiungono come utility Tailwind sull'elemento.

| Elemento | Colore |
|---|---|
| Sfondo pagina, header, pannelli | bianco |
| Sezioni secondarie, hover | `brand-50` / `brand-100` |
| Titoli | `brand-950` |
| Testo / testo secondario | `gray-900` / `gray-500` |
| Footer, `theme-color`, sfondo icona | `brand-800` / `brand-700` |
| Sessione di gioco | verde (`brand`) |
| Assemblea | `rose` |
| Evento associativo | `amber` |
| Ruoli: Admin / CD / Membro | `red` / `amber` / verde |

I colori dei tipi di evento (rose, amber) restano volutamente diversi dal verde per distinguere a colpo d'occhio le categorie nel calendario.

---

## 🖼️ Icone del Sito

Le icone (favicon, `apple-touch-icon`, icone Android, `site.webmanifest`) sono **generate automaticamente dal Dockerfile** a partire da un unico sorgente: `public/icon.svg`.

- Stage `icon-builder` del `Dockerfile` (debian + `librsvg2-bin` + `imagemagick`) esegue `docker/icons/generate-icons.sh`, che produce in `/out/icons`: `favicon-16x16.png`, `favicon-32x32.png`, `favicon.ico` (16/32/48), `apple-touch-icon.png` (180, sfondo pieno perché iOS non gestisce la trasparenza), `android-chrome-192x192.png`, `android-chrome-512x512.png`, `site.webmanifest`.
- Le icone finiscono in `/opt/build-assets/icons` (e in `public/build/icons`) insieme agli asset Vite: l'entrypoint le copia in `public/build` a ogni avvio (volume `build_assets` in produzione) e nginx le serve su `/build/icons/*`. `/favicon.ico` è servito da nginx con la stessa icona. `docker-compose.yml` non richiede configurazioni dedicate.
- La view `resources/views/layouts/favicons.blade.php` (inclusa da `layouts.app`) contiene i `<link>` alle icone; l'SVG sorgente **non** è mai referenziato direttamente: favicon e logo (header, login, registrazione: `build/icons/android-chrome-192x192.png`) usano solo i file generati dal build, serviti da nginx su `/build/icons/*` (come in `unlimiteddb`). In locale senza Docker serve quindi `public/build/icons` (lo crea il build Docker; in alternativa copiare la cartella da un'immagine già costruita). Per lo stesso motivo nginx non ha una location per `/icon.svg`.
- **Per cambiare icona**: sostituire `public/icon.svg` (quadrato, meglio 512x512) e ricostruire l'immagine (`docker compose build`). Le icone vengono rigenerate solo se cambia l'SVG, lo script o `.env-overrides` (quindi anche a ogni release).
- **Cache**: tutti gli URL delle icone finiscono con `?v=<APP_VERSION>`, così browser e proxy le riscaricano a ogni release. Nelle viste usare `\App\Support\Icons::url('<file>')`, non `asset('build/icons/...')`; dentro `site.webmanifest` la versione la aggiunge lo script (`ICON_VERSION`, passata dal `Dockerfile` leggendo `.env-overrides`, che per questo deve restare leggibile anche come script shell). Per far aggiornare un'icona la versione deve salire: rilasciare con `bash/all.sh`. `/favicon.ico` alla radice non è versionato.
- Variabili opzionali dello script (`ICON_APP_NAME`, `ICON_THEME`, `ICON_APPLE_BG`, `ICON_BASE_URL`, `ICON_VERSION`) sono documentate nell'intestazione di `docker/icons/generate-icons.sh`.

---

## 👥 Ruoli e Permessi

| Ruolo | Descrizione & Permessi |
|---|---|
| **`ADMIN`** | Stessi poteri del CD (vedi sotto) **più** l'accesso a `/log-viewer`. Il primo Admin si crea da shell con `php artisan app:make-admin <email>`; l'ultimo Admin non può essere declassato né eliminato. |
| **`CD`** | Consiglio Direttivo (`User::isStaff()`: ADMIN e CD sono equivalenti per tutti i Gate tranne il Log Viewer). Gestisce: gruppi e assegnazione membri (anche il permesso «Responsabile»), utenti e ruoli (`/admin/users`), stanze e capienza (`/admin/rooms`), import del calendario (`/admin/import/calendar`), assemblee ed eventi associativi, qualsiasi sessione (anche data e orario a mano, nei casi eccezionali). |
| **`Membro`** | Accesso in consultazione al calendario, generazione link ICS personale; chi ha il permesso di gestione sessioni può creare sessioni, **richiedere il cambio giorno** e **annullare** le sessioni dei **propri gruppi attivi** (data e orario non si modificano a mano: solo CD/Admin, nei casi eccezionali). |

---

## 🧠 Logica di Business Chiave

1. **Tipologie di Eventi:**
   - **Sessione di Gioco (`session`):** Richiede obbligatoriamente l'associazione a un **gruppo attivo** (`is_active = true`).
   - **Assemblea (`assembly`) & Evento Associativo (`association_event`):** Eventi istituzionali (`group_id` impostato a `null`), gestibili unicamente da CD e Admin.
2. **Feed ICS Dinamico & Personalizzato:**
   - Endpoint: `/calendar/ics/{ics_token}`.
   - Ogni utente ha un `ics_token` univoco a 64 caratteri generato automaticamente alla creazione.
   - Il feed include le assemblee, gli eventi associativi e **unicamente le sessioni dei tavoli attivi a cui l'utente appartiene** (e solo se l'email dell'utente è verificata: altrimenti il feed risponde 403). Il token si può rigenerare dal profilo (`/profile`): il vecchio link smette di funzionare.
3. **Audit Trail & Storico Modifiche:**
   - Un `EventObserver` Eloquent registra automaticamente ogni modifica in `event_logs` (`created`, `updated`, `rescheduled`), tracciando l'utente, la data/ora e il diff prima/dopo. Per cambi giorno e scambi il motivo è in `new_data._context` (`swap`, `direct_move`, `waiting_request`); se l'utente viene eliminato il log resta con `user_id = NULL` (mostrato come «Utente Sconosciuto»).
4. **Disattivazione Annuale Gruppi (Scheduler):**
   - Comando Artisan: `php artisan app:deactivate-groups`.
   - Disattiva tutti i gruppi creati prima del **15 agosto** dell'anno corrente.
   - Pianificato in `routes/console.php` il 15 agosto alle 00:00 (Timezone `Europe/Rome`).
5. **Stanze e capienza:** i posti di un giorno sono la somma delle capienze delle stanze attive utilizzabili in quel giorno della settimana; una sessione occupa 1 posto, un giorno pieno o senza stanze non accetta sessioni, un'assemblea blocca ogni altro evento nella stessa fascia oraria, gli eventi associativi non occupano posti. Tutte le regole stanno in `App\Services\CalendarScheduler` (vedi «Funzionalità aggiunte»).
6. **Cambio giorno delle sessioni:** spostamento immediato se il giorno ha un posto libero, altrimenti richiesta in attesa (scambio a specchio o posto liberato); orario e durata non cambiano. Dettagli in `App\Services\SessionSwapService`.
7. **Email verificata:** chi non ha confermato l'email non può essere promosso, non entra in nuovi gruppi e non ha il feed ICS. Ruolo e gruppi già assegnati restano se la verifica riparte (cambio email) o viene annullata dallo staff.

---

## 🛠️ Requisiti di Sistema
- **PHP:** >= 8.2 (estensioni raccomandate: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `zip`, `gd`: le ultime due servono a `phpoffice/phpspreadsheet`; l'immagine Docker le installa già)
- **Composer:** >= 2.0
- **Node.js:** >= 20 e **npm**
- **MariaDB / MySQL Server:** attivo su porta 3306

---

## 📦 Installazione e Avvio Rapido

### 1. Clonare il repository e installare le dipendenze
```bash
git clone <repository-url>
cd calendario-cavalcalupi

composer install
npm install
```

### 2. Configurazione Environment
Copia il file `.env.example` in `.env` e configura i parametri di connessione al database:
```env
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=calendario_cavalcalupi
DB_USERNAME=calendario_cavalcalupi
DB_PASSWORD=
```

Per le email (verifica dell'indirizzo, notifiche di spostamento/scambio) in locale basta `MAIL_MAILER=log` (le email finiscono in `storage/logs`); in produzione si usa `MAIL_MAILER=resend` con `RESEND_API_KEY` e `MAIL_FROM_ADDRESS` su un dominio verificato in Resend (vedi «Verifica email»). `APP_TIMEZONE` deve restare `Europe/Rome`.

Genera la chiave applicativa:
```bash
php artisan key:generate
```

#### Variabili non sensibili e versione dell'app (`.env-overrides`)
Oltre al `.env` (non tracciato, con i segreti) esiste `.env-overrides`, **tracciato in Git**, che contiene solo valori non sensibili: oggi la versione dell'app (`APP_VERSION_TYPE`, `APP_VERSION_PRIMARY`, `APP_VERSION_SECONDARY`, `APP_VERSION_TERTIARY` e `APP_VERSION`, composta dalle precedenti). Stesso sistema di `unlimiteddb`.

- `bootstrap/app.php` lo carica con `Dotenv::createMutable(...)->safeLoad()` **prima** di `Application::configure(...)`: il repository con cui Laravel legge il `.env` è immutabile e non sovrascrive variabili già presenti in `$_ENV`/`$_SERVER`, quindi i valori di `.env-overrides` vincono su eventuali duplicati nel `.env`. `safeLoad()` non dà errore se il file manca.
- Nel container Docker arriva con il resto del codice (`COPY . .` nel `Dockerfile`; `.dockerignore` esclude solo `.env`), non serve montarlo.
- Si legge con `config('app.version')` (definita in `config/app.php` come `env('APP_VERSION', 'unknown')`; nelle viste e nel codice usare la config, non `env()`, che con la config in cache restituirebbe `null`). La versione è mostrata nel footer (`layouts/app.blade.php`).
- Aggiungere qui solo valori **non sensibili**; i segreti restano nel `.env`.

Versionamento e commit con gli script in `bash/` (da bash/WSL, dalla radice del progetto):

| Script | Cosa fa |
|---|---|
| `bash/all.sh` | incrementa la versione in `.env-overrides` e chiama `cmt.sh`. Senza opzioni incrementa la terza cifra (`TERTIARY`); `-p` incrementa la seconda e azzera la terza; `-v` incrementa la prima e azzera le altre; `-n` non fa `git add .`; `-m "msg"` aggiunge un messaggio al commit |
| `bash/cmt.sh` | `git add .` + commit `aggiornamento <data> [<versione>]` + `git push` (`-n` e `-m` come sopra) |

### 3. Migrazioni & Dati Demo (Seeders)
Esegui le migrazioni e il popolamento con ruoli e utenti di test (`DatabaseSeeder` crea sempre i ruoli con `RoleSeeder`; **solo con `APP_ENV=local`** lancia anche `DemoSeeder`: i tre utenti della tabella sotto con email già verificata, il gruppo «Tavolo Demo» con il membro demo come responsabile delle sessioni e tre stanze (A = 1 posto gio+ven, B = 2 posti gio, C = 1 posto ven, cioè 3 posti il giovedì e 2 il venerdì). Nessuna sessione di esempio. I test non usano il seeder: creano da soli ruoli, gruppi, stanze ed eventi):
```bash
php artisan migrate:fresh --seed
```

In **produzione** non si usa mai `migrate:fresh` e non esistono utenti demo: `php artisan migrate --force`, poi `php artisan db:seed --class=RoleSeeder --force` (solo ruoli) e `php artisan app:make-admin <email>` per il primo Admin (l'utente deve prima registrarsi dal sito; il comando ne verifica anche l'email).

### 4. Compilazione Asset Frontend
```bash
# Per sviluppo con hot-reload
npm run dev

# Oppure build di produzione
npm run build
```

### 5. Avvio del Server
```bash
php artisan serve
```
L'applicazione sarà accessibile all'indirizzo [http://localhost:8000](http://localhost:8000).

---

## 🔑 Credenziali Utenti Demo Preconfigurate

Questi account esistono **solo in locale** (`APP_ENV=local`, creati da `DemoSeeder`; mai in produzione) e usano tutti la password: `password`

| Ruolo | Email | Password | Accesso Diretto |
|---|---|---|---|
| **Admin** | `admin@cavalcalupi.it` | `password` | `/quick-login/admin` |
| **CD** | `cd@cavalcalupi.it` | `password` | `/quick-login/cd` |
| **Membro** | `membro@cavalcalupi.it` | `password` | `/quick-login/membro` |

*(Solo con `APP_ENV=local` la pagina `/login` mostra i pulsanti di accesso rapido e la rotta `/quick-login/{ruolo}` esiste; con qualsiasi altro ambiente la rotta non è nemmeno registrata.)*

---

## 🧪 Esecuzione della Suite di Test
La suite di test automatizzati (Pest / PHPUnit) copre tutte le funzionalità e regole di dominio:
```bash
php artisan test
```

Test inclusi:
- `Tests\Feature\AuthorizationGatesTest`: Verifica permessi e Gate per ruoli Admin, CD e Membro.
- `Tests\Feature\EventAndGroupLogicTest`: Validazione regole di gruppo attivo e observer per i log.
- `Tests\Feature\IcsCalendarControllerTest`: Download, sicurezza token e filtraggio eventi feed `.ics`.
- `Tests\Feature\DeactivateGroupsCommandTest`: Verifica disattivazione corretta gruppi pre-15 agosto.
- `Tests\Feature\CalendarAndWebRoutesTest`: Flusso completo web, creazione, riprogrammazione e visualizzazione storico.
- `RegistrationSecurityTest`, `MakeAdminCommandTest`, `UserRolesTest`: registrazione sicura, comando `app:make-admin`, gestione ruoli.
- `SessionManagementPermissionTest`: permesso "gestione sessioni" per gruppo.
- `SchedulerRulesTest`, `RoomsAndAvailabilityTest`: stanze, capienza, assemblee, disponibilità.
- `SessionSwapTest`: scambio sessioni tra gruppi (richieste a specchio, annullamento, conflitti con assemblee, atomicità).
- `DayChangeRequestTest`: cambio giorno immediato se c'è posto, attesa se il giorno è pieno, esecuzione automatica quando si libera un posto (annullamento o spostamento), cascata, permessi del form di modifica.
- `CalendarEventsFeedTest`, `ThemeToggleTest`: feed FullCalendar, elenco raggruppato per settimana e tema scuro.
- `EventDurationTest`: etichetta della durata (ore e minuti interi, anche a cavallo di mezzanotte) e resa nella pagina di dettaglio.
- `EmailVerificationTest`: verifica email, restrizioni per utenti non verificati (gruppi, ruoli, feed ICS).
- `NavigationTest`: menu a comparsa mobile (`#nav-toggle` / `#mobile-menu`), link per ruolo, logo e favicon dai file generati dal build.
- `CalendarImportTest`: import del foglio mensile (richiede `phpoffice/phpspreadsheet`).
- `ProfileTest`: pagina profilo (nome, email con password attuale e verifica, password, rigenerazione del token ICS).
- `KeyBunchesTest`: mazzi di chiavi (aggiunta multipla e numerazione automatica, permessi, proprietario del CD, delega a utente o persona esterna, restituzione, storico, ritardo, protezione di `UserController`).
- `ReportsTest`: segnalazioni (creazione, visibilità autore/staff, filtri, messaggi, cambio stato, notifiche, autore eliminato).
- `UserManagementActionsTest`: conferma manuale e annullamento della verifica, reinvio della mail di conferma, eliminazione utenti (eventi/log conservati, scambi pendenti annullati).
- `AdminUserActionsTest`: nuovo utente con invito, modifica, reimpostazione password, link ICS e Telegram dallo staff, link del calendario che conservano modalità e giorno.
- Bot Telegram (`tests/Feature/Telegram*Test.php`, helper `Tests\Concerns\FakesTelegram`): `TelegramWebhookTest` (segreto, duplicati, gruppi non autorizzati, ambito dei comandi), `TelegramLinkingTest` (collegamento da bot e da Profilo, token, conflitti, scollegamento), `TelegramSetTopicTest` (chi può impostare il topic), `TelegramNotificationsTest` (messaggi nel gruppo, scambio = un solo messaggio, rollback, topic mancante o cancellato, import), `TelegramWeekCommandTest` (`/settimana`), `TelegramSessionCommandsTest` (comandi a passi e «Offri scambio»), `TelegramStaffCommandsTest` (`/assemblea`, `/evento`, `/profilo`, canale delle notifiche personali).

`test.cmd` (Windows) lancia tutta la suite e scrive l'esito in `test.log`.

I test creano gli utenti con `User::factory()` (email verificata di default, `->unverified()` per il caso contrario) e stanze, ruoli e sessioni con il trait `Tests\Concerns\CreatesRooms` (`createRoom`, `makeUser`, `makeSession`, `makeEvent`, `nextWeekday`). I test che passano da controller o `CalendarScheduler` devono prima creare una stanza utilizzabile nel giorno della sessione: senza stanze il giorno ha capienza 0 e la sessione viene rifiutata.

Nota: con Docker i comandi artisan vanno eseguiti nel container (`docker compose -f docker-compose.dev.yml exec app php artisan ...`); i test usano SQLite in memoria e girano anche in locale.

---

## 🧩 Funzionalità aggiunte (fasi 14-33; per le fasi successive vedi le sezioni dedicate)

- **Registrazione e quick-login**: la registrazione pubblica crea solo `Membro` senza gruppi; il quick-login esiste solo con `APP_ENV=local`; login/registrazione hanno throttle. `DemoSeeder` (utenti, gruppo e stanze demo) gira solo in locale; in produzione usare `php artisan db:seed --class=RoleSeeder --force` e `php artisan app:make-admin <email>` per il primo Admin.
- **Posizione nel calendario**: `calendar.js` scrive modalità e giorno nell'indirizzo con `history.replaceState` (`/calendar?mode=mese|settimana&date=AAAA-MM-GG`), così refresh, preferiti e tasto indietro tornano allo stesso punto. L'Agenda non viene scritta; la data non viene scritta se il periodo mostrato contiene oggi. I link filtro e Calendario/Elenco (`data-keep-position`) conservano i parametri; il menu porta sempre a oggi.
- **Ruoli** (`/admin/users`): Admin e CD hanno gli stessi poteri (`User::isStaff()`); l'Admin ha in più il Log Viewer. L'ultimo Admin non può essere declassato.
- **Permesso gestione sessioni**: colonna `group_user.can_manage_sessions`, assegnata da CD/Admin in `/admin/groups`. Gate `update-session`, `manage-group-sessions`, `delete-event`.
- **Stanze e capienza** (`/admin/rooms`): tabelle `rooms` e `room_weekday`. I posti di un giorno = somma delle capienze delle stanze attive utilizzabili quel giorno. Le regole stanno in `App\Services\CalendarScheduler` (non nel modello `Event`): sessione = 1 posto, giorno pieno bloccato, assemblea blocca per sovrapposizione oraria, eventi associativi non occupano posti. Endpoint pubblico `GET /calendar/availability`.
- **Cambio giorno e annullamento sessione** (`App\Services\SessionSwapService`, tabella `session_swap_requests`; piano in `implementationPlan-V-cambioGiornoImmediato.md`): il flusso normale per cambiare quando si gioca è composto da due sole azioni, dalla pagina della sessione: **«Richiedi cambio giorno»** e **«Annulla sessione»**. Data e orario **non si modificano a mano** (il form di modifica permette ai responsabili solo titolo e descrizione; giorno/ora restano modificabili solo da CD/Admin nei casi eccezionali). Regole del cambio giorno (orario e durata della sessione restano sempre invariati):
  - **giorno con posto libero** → la sessione si sposta **subito**, senza attendere nessuno (nessuna richiesta pendente, log `rescheduled` con `_context.reason = direct_move`, nessuna email: l'utente vede l'esito);
  - **giorno pieno** → la richiesta resta **in attesa** (una pendente per sessione: `pending_flag` + unique, senza scadenza) e si esegue quando **(a)** l'altro gruppo invia la richiesta speculare (scambio atomico, log `swap`, email `SessionSwapped` ai due richiedenti) oppure **(b)** si libera un posto in quel giorno (sessione annullata o spostata altrove): `SessionSwapService::fulfillWaiting()` esegue la richiesta più vecchia (per `id`), con log `waiting_request` ed email `SessionMoved` al richiedente. Ogni spostamento libera a sua volta il giorno di partenza, che viene riesaminato (cascata);
  - **giorno senza stanze** → richiesta rifiutata subito (`no_rooms`); **assemblea sovrapposta** all'orario mantenuto → spostamento immediato rifiutato, richiesta in attesa saltata (resta pendente);
  - i posti liberati da modifiche delle **stanze** (non da sessioni) non attivano le richieste in attesa: si riprendono al prossimo posto liberato.
  - **Annulla sessione** = eliminazione (`EventController::destroy`, gate `delete-event`), che libera il posto e fa partire `fulfillWaiting()`. Le richieste pendenti si annullano anche se il giorno della sessione cambia per altra via. Elenco delle richieste in attesa in `/swap-requests`.
- **Modalità scura**: classe `dark` su `<html>`; le scale `brand`, `gray`, ecc. sono rimappate in `resources/css/app.css`; toggle sistema/chiaro/scuro in `resources/js/theme.js` con script anti-lampo nel layout.
- **Calendario visuale**: FullCalendar (`resources/js/calendar.js`, entry Vite separata), feed JSON pubblico `GET /calendar/events?start&end&filter`, badge capienza/assemblea per giorno. La vista predefinita è l'**Agenda** (`listWeek`, su ogni schermo; Mese e Settimana oraria si scelgono dalla toolbar, e passando da uno schermo largo a uno stretto, sotto 640px, si torna all'Agenda). Il click su un evento porta **direttamente alla pagina di dettaglio** (`extendedProps.url`); gli **ospiti**, che non possono aprirla (richiede il login), vedono invece il modale con le informazioni pubbliche. `/calendar?view=list` mostra l'elenco a card **raggruppato per settimana** lunedì-domenica (`CalendarController::groupByWeek`, intestazione «Settimana dal 3 al 9 novembre 2026» e badge «Questa settimana»). La durata mostrata nel dettaglio viene da `Event::durationLabel()` («2 ore e 30 min», «1 ora», «45 min»): non usare `diffInHours()` di Carbon 3, che restituisce un float.
- **Import calendario** (`/admin/import/calendar`): legge il **foglio mensile reale** dell'associazione (esempio in `example/esempio-di-excel.jpg`, piano in `implementationPlan-V-importazioneCalendarioFoglioMensile.md`). Titolo del mese (anche più mesi nello stesso foglio, o nome del foglio), righe `Giovedì 3` / `Venerdì 4`, un tavolo per colonna fatto di **due celle sovrapposte**: la prima (riga della serata) = sistema di gioco (va nella descrizione `Sistema: …`), la seconda (riga subito sotto) = campagna = gruppo; la seconda riga è letta solo se non è a sua volta una serata o un titolo di mese. Funziona anche con una sola cella con due righe (a capo) o con la cella del sistema vuota (solo nome del gruppo, es. SCUOLE MASTER). Celle unite su 3+ colonne = bande (festività, eventi, assemblee, «Gioco libero»), anche su due giorni. Anno = stagione (settembre–dicembre anno di stagione, gennaio–agosto quello dopo; il `Venerdì 1` dopo il 31 è del mese successivo) con controllo giorno della settimana ↔ data. Orari di default 21:30–00:00 (fine = mezzanotte del giorno dopo), modificabili nel modulo. Nell'anteprima: select dei gruppi attivi per ogni nome (con «Crea nuovo gruppo», valido per tutte le sessioni con quel nome) e select per ogni banda (evento associativo / assemblea / ignora; «Gioco libero» è ignorato di default). Regole di stanze/capienza come nel form, conferma tutto-o-niente con rivalidazione. Solo `.xlsx`/`.xls`, max 2 MB. **Modello scaricabile**: `public/modello-importazione-calendario.xlsx`, linkato in cima alla pagina di import ("Scarica il modello Excel"); è un file statico con dati generici (ottobre 2026: una settimana = giovedì con max 3 tavoli + venerdì con max 5, righe vuote tra una settimana e l'altra, un tavolo con solo gruppo, una banda su due serate, "Gioco libero" sul venerdì saltato) più un foglio "Istruzioni" che il parser ignora. Le etichette ("Giovedì 1", ...) sono quelle di ottobre 2026: devono coincidere con l'anno di stagione scelto nel modulo; **se si cambia il formato letto dal parser va rigenerato/aggiornato anche il modello**. Codice in `App\Services\CalendarImport\*` (`CalendarImportParser` legge il foglio, `CalendarImportService` valida e importa). Il parser è stato provato sul file reale dell'associazione (2026-11-04). Richiede `phpoffice/phpspreadsheet` (che richiede `ext-gd` e `ext-zip`: il `Dockerfile` li installa anche nello stage composer; in locale senza gd usare `composer require phpoffice/phpspreadsheet --ignore-platform-req=ext-gd`). I file temporanei in `storage/app/private/imports` vengono eliminati dopo 24 ore dallo scheduler.
- **Verifica email** (`App\Http\Controllers\EmailVerificationController`, `User implements MustVerifyEmail`): alla registrazione parte un'email con link firmato (testo italiano in `AppServiceProvider`). Un utente con email **non verificata** può accedere e consultare il calendario, ma: non può essere promosso (`UserController::updateRole` rifiuta CD/ADMIN, salvo il ruolo che ha già; la pagina Utenti mostra il badge "Email non verificata" e disabilita le opzioni), **non può essere aggiunto a gruppi** (`Group::addUser` lancia `DomainException`; l'elenco "Aggiungi utente" in `/admin/groups` mostra solo i verificati) e **non ha il feed ICS** (`IcsCalendarController` risponde 403; il modale con l'URL personale non viene renderizzato). Nel layout un banner ambra invita a verificare con pulsante di reinvio; rotte `verification.notice` / `verification.verify` / `verification.send` (throttle 6/min) nel gruppo `auth` ma **senza** middleware `verified`. L'invio dell'email è in `try/catch`: con SMTP non configurato la registrazione non dà errore (l'utente può reinviare). `app:make-admin` segna anche l'email come verificata (serve per il primo Admin). `DemoSeeder` crea utenti demo già verificati. La migrazione `2026_10_22_120000_verify_email_of_existing_staff_and_group_members` considera verificati gli utenti esistenti con ruolo ADMIN/CD o già in un gruppo; gli altri verificano dal banner. **Richiede `MAIL_*` funzionanti in produzione** (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`). **Mailer Resend** (usato in produzione con `MAIL_MAILER=resend`): oltre a `RESEND_API_KEY` serve il pacchetto `resend/resend-php`, **già presente in `composer.json`** (aggiunto con la versione 1.0.9; il `Dockerfile` installa dal `composer.lock`, quindi dopo ogni `composer require` vanno committati sia `composer.json` che `composer.lock`, e in locale senza gd si aggiunge `--ignore-platform-req=ext-gd`) e `MAIL_FROM_ADDRESS` deve essere su un dominio verificato in Resend. Senza il pacchetto (situazione precedente alla 1.0.9) l'invio falliva con `Class "Resend" not found` (la registrazione non si rompe: l'errore finisce nei log e l'utente può reinviare). Nei test usare `User::factory()` (verificato di default, `->unverified()` per il caso contrario) e non `User::create()` se l'utente deve entrare in un gruppo o avere il feed.
- **Profilo utente** (`/profile`, `App\Http\Controllers\ProfileController`, vista `profile/edit.blade.php`; piano in `implementationPlan-V-profiloEGestioneUtenti.md`): raggiungibile cliccando il proprio nome nell'header (o nel menu mobile). Quattro moduli indipendenti, ognuno con il suo *error bag* (`profile`, `email`, `password`) perché `current_password` compare in più moduli: **nome reale**; **email** (richiede la password attuale; se cambia, `email_verified_at` torna `null` e parte la mail di verifica in `try/catch`; **ruoli e gruppi non vengono tolti**, ma finché il nuovo indirizzo non è confermato il feed ICS risponde 403 e compare il banner); **password** (attuale + nuova min 8 + conferma; l'hash lo fa il cast `hashed` di `User`); **feed ICS** (mostra l'URL solo a chi ha l'email verificata e `POST /profile/ics-token` genera un nuovo `ics_token` a 64 caratteri: il vecchio link dà 404 e va riaggiornato nei calendari in cui era stato aggiunto). Le rotte stanno nel gruppo `auth` ma **senza** `verified`, così chi non ha confermato l'email può comunque correggerla; cambio email/password e rigenerazione token hanno throttle 6/min.
- **Gestione utenti: conferma, reinvio, eliminazione** (`/admin/users`, `UserController`, Admin e CD): colonna **Confermato** con checkbox (`PUT admin.users.verified`: spuntare conferma l'email a mano; togliere la spunta **annulla la verifica** e rispedisce subito la mail, lasciando ruolo e gruppi; non modificabile sul proprio account) e pulsante **Reinvia mail** per i non verificati (`POST admin.users.verification`, throttle 6/min, errore leggibile se l'SMTP non risponde); pulsante **Elimina** (`DELETE admin.users.destroy`, con conferma; non su se stessi, non l'ultimo Admin). **Cosa succede all'eliminazione**: le sessioni/eventi creati dall'utente **restano** nel calendario (`events.created_by` → `NULL`), i log delle modifiche restano (`event_logs.user_id` → `NULL`, mostrati come "Utente Sconosciuto"), le richieste di scambio **pendenti** dell'utente vengono annullate (`cancel_reason = user_deleted`) mentre quelle storiche restano (`session_swap_requests.requested_by` → `NULL`); appartenenze ai gruppi e ruolo spariscono con l'utente e, con `SESSION_DRIVER=database`, le sue righe in `sessions` vengono eliminate (logout immediato). Questo comportamento richiede la migrazione `2026_10_22_200000_make_user_references_nullable_on_user_delete` (prima le tre FK erano `cascadeOnDelete` e cancellare un utente avrebbe cancellato le sue sessioni): **va eseguita con `php artisan migrate` prima di usare il pulsante Elimina**. Nelle viste/codice che leggono `creator` o `user` di un evento/log ricordare che ora possono essere `null`.
- **Gestione utenti: azioni dello staff** (`/admin/users`, piano in `implementationPlan-V-gestioneUtentiEPosizioneCalendario.md`):
  - **Nuovo utente** (`admin.users.create|store`): nome ed email; account `Membro`, non confermato, password casuale, `users.invited_at` valorizzato, mail `AccountInvitation` con link firmato valido 7 giorni. Finché `invited_at` è valorizzato, «Reinvia mail» (e l'annullamento o il cambio email) rimanda l'invito invece della verifica.
  - **Modifica** (`admin.users.edit|update`): nome ed email. Cambiando email la verifica riparte e i vecchi link password/invito decadono.
  - **Reimposta password** (`admin.users.password-reset`): link valido 60 minuti.
  - **Nuovo link ICS** e **Scollega Telegram** (solo se collegato).
  - La scelta della password (`PasswordResetController`, vista `auth/reset-password`) usa i broker di Laravel `users` e `invites` (`config/auth.php`, stessa tabella `password_reset_tokens`), conferma l'email e chiude le sessioni su database.
  - **Password dimenticata?** (link nella pagina di accesso, `/forgot-password`, solo ospiti, throttle 6/min): invia lo stesso link di reimpostazione; la risposta è identica che l'indirizzo esista o no.
- **Navbar responsive** (`layouts/app.blade.php`, voci in `layouts/partials/nav-links.blade.php`, JS in `resources/js/nav.js`): da `md` (768px) i link stanno nella barra; sotto `md` compare il pulsante hamburger che apre un menu a comparsa (si chiude con Esc, al click su una voce e passando a `md`). Sotto `sm` nome utente, ruolo ed **Esci** (o **Registrati**) si spostano in fondo al menu. Per aggiungere una voce modificare solo il partial (vale per entrambi i menu).
- **Fuso orario**: `APP_TIMEZONE=Europe/Rome` (anche in `phpunit.xml`).

---

## 🤖 Bot Telegram

Il bot porta il calendario su Telegram **senza cambiare nessuna regola**: capienza delle stanze, assemblee, cambio giorno e scambi restano quelli del sito (`CalendarScheduler`, `SessionSwapService`). Requisiti e decisioni in `analisi-botTelegram.md`, piano delle fasi in `implementationPlan-V-botTelegram.md`.

**Stato**: fasi A, B e C scritte. Restano le verifiche a mano (test, migrazioni, prova con il bot reale): l'elenco è in `todo.md`, Fase 34.

### Cosa fa oggi

| Dove | Cosa |
|---|---|
| **Gruppo, topic «presenza»** | Il bot **scrive**: sessione/assemblea/evento creato, annullato, spostato; richiesta di cambio giorno in attesa (giorno pieno); un solo riepilogo per ogni import Excel. Uno **scambio** tra due gruppi è **un solo messaggio**. Le modifiche di solo titolo/descrizione non vengono notificate. Con suono: creazione e annullamento; senza suono: spostamenti, richieste in attesa, riepilogo import. Risponde solo a `/settimana` (nel topic collegato) e `/imposta_topic`. |
| **Chat privata** | `/collega`, `/scollega`, `/settimana` (con `/settimana mie` filtra sui gruppi dell'utente), `/aiuto`, gli ordini sulle sessioni (`/nuova`, `/sposta`, `/annulla`, `/modifica`, `/richieste`), per CD/Admin `/assemblea` ed `/evento` (e `/annulla`, `/modifica` anche su di essi), `/profilo` (pulsanti «Apri nel browser» secondo il ruolo: per tutti Profilo, Segnalazioni e Chiavi dell'associazione). Notifiche personali di scambio e cambio giorno. |
| **Sito** | Profilo → sezione «Telegram»: collega/scollega e scelta del canale delle notifiche personali (email, Telegram, entrambe; predefinito entrambe). Pagina `/telegram/link/{token}` per confermare il collegamento iniziato dal bot. |

Comandi (la lista per `/setcommands` di BotFather): `aiuto`, `collega`, `scollega`, `nuova`, `sposta`, `annulla`, `modifica`, `richieste`, `assemblea`, `evento`, `profilo`, `settimana`, `imposta_topic`. La descrizione mostrata da `/aiuto` sta in `App\Telegram\BotHandler::COMMANDS` (un solo punto per aggiungere un comando: classe, ambito `private|group|both`, se richiede l'account collegato).

### Configurazione (una volta)

1. Su Telegram, da **BotFather**: `/newbot` per creare un bot **dedicato al calendario** (non riusare quello dei deploy). Annotare token e username.
2. Nel `.env` del server (mai nel repository): `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` (senza `@`; un'eventuale `@` o spazi attorno vengono comunque tolti da `config/services.php`), `TELEGRAM_WEBHOOK_SECRET` (stringa casuale a scelta, `A-Z a-z 0-9 _ -`). Senza token il bot e le notifiche sono spenti e il sito funziona normalmente.
3. `php artisan migrate` (il deploy lo fa già) e, **dopo il primo deploy**, `docker compose exec app php artisan telegram:set-webhook` (il deploy non lo esegue; serve `APP_URL` in `https://`). `php artisan telegram:set-webhook --info` mostra lo stato, `--delete` rimuove il webhook.
4. Aggiungere il bot al gruppo dell'associazione. Un amministratore del gruppo Telegram che sia anche CD/Admin sul sito (account collegato) scrive `/imposta_topic` **dentro il topic «presenza»** e preme il pulsante: da quel momento le notifiche vanno lì. Il bot lavora in un solo gruppo e **abbandona** qualsiasi altro gruppo in cui lo aggiungono.
5. **Sviluppo locale**: niente webhook pubblico, si usa `php artisan telegram:poll` (long polling, stessa logica del webhook; rimuove un eventuale webhook). Con `APP_URL=http://localhost` i pulsanti con link vengono omessi (Telegram rifiuterebbe l'intero messaggio); il testo del link di collegamento resta nel messaggio.

**Se il bot non risponde nel gruppo.** Controllare `storage/logs/laravel.log` (o il log viewer): i comandi indirizzati a uno username diverso (`/cmd@altro`) e i `/settimana` fuori dal topic collegato vengono ignorati e annotati a livello `info`. Con la privacy mode attiva (bot non amministratore) Telegram consegna sempre `/cmd@nomebot`, mentre un comando senza `@` arriva solo se il bot è stato l'ultimo bot a scrivere nel gruppo. Dopo aver modificato il `.env` in produzione: `docker compose restart app`.

Queste notifiche passano dalla coda (`QUEUE_CONNECTION=database`): il servizio `worker` deve essere attivo.

### Collegamento account sito ↔ Telegram

- **Dal bot**: `/collega` → link personale monouso (valido 10 minuti, salvato solo come hash `sha256`) → il browser mostra «collegare *Telegram* a *Nome*?»; se l'utente non è loggato la pagina propone Accedi / Registrati e poi ritorna da sola (`redirect()->intended()`, anche per la registrazione) → il bot scrive «Collegato come …».
- **Dal sito**: Profilo → «Collega Telegram» apre `https://t.me/<bot>?start=link_<token>`: basta premere «Avvia».
- Un Telegram = un account del sito e viceversa; collegamento permanente finché non si toglie (`/scollega` con conferma, oppure Profilo). **I permessi sono sempre quelli attuali del sito** (nessun ruolo viene copiato): se il CD cambia ruolo o permesso, il bot si adegua subito. Eliminando l'utente sparisce anche il collegamento (FK `cascade`). Anche chi ha l'email non verificata può collegare (resta Membro semplice, come sul sito).
- Nessuna password passa mai da Telegram. L'identità in privato è l'id utente Telegram, non il nome visualizzato.

### Come è fatto (mappa del codice)

| Pezzo | Dove | Note |
|---|---|---|
| Client Bot API | `App\Services\Telegram\TelegramClient` | basato su `Http` di Laravel (nessun pacchetto: da qui non si poteva installare/aggiornare `composer.lock`); nei test `Http::fake(['api.telegram.org/*' => ...])`. Errori → `TelegramException` (porta `errorCode` e `retryAfter`) |
| Webhook | `POST /telegram/webhook` → `TelegramWebhookController` | senza CSRF né sessione; header `X-Telegram-Bot-Api-Secret-Token` confrontato con `hash_equals` (senza segreto configurato risponde sempre 403); scarta gli `update_id` già visti; risponde sempre 200 (errori in `report()`) |
| Smistamento | `App\Telegram\BotHandler`, `Context`, `Commands/*` | ignora bot, comandi per altri bot (`/cmd@altro_bot`), gruppi non configurati; **imposta l'utente collegato come utente autenticato** (`Auth::setUser`) per tutta la durata del comando, così `EventObserver` (che scrive l'autore con `Auth::id()`) attribuisce a lui le modifiche fatte dal bot |
| Collegamento | `TelegramLinker`, `TelegramLinkController`, vista `telegram/link.blade.php`, tabelle `telegram_links` e `telegram_link_tokens` | `LinkException` per i conflitti |
| Impostazioni | `TelegramSetting` (tabella `telegram_settings`, chiavi `group_chat_id` e `topic_id`) | `topic_id` vuoto = gruppo senza topic |
| Notifiche | `EventTelegramObserver`, `SessionSwapRequestTelegramObserver`, `TelegramNotifier`, `MessageFormatter`, job `SendTelegramMessage` | gli osservatori sono **separati** da `EventObserver` (storico modifiche). Il testo si costruisce subito (istantanea) e il job parte con `DB::afterCommit`: se la transazione viene annullata non esce nulla. Lo scambio salva due eventi di fila: il primo `updated` resta in memoria, il secondo compone il messaggio unico. Import: `TelegramNotifier::muted()` attorno al commit + `importSummary()` |
| Comandi a passi | `App\Telegram\Flows\*` (base `Flow`), tabella `telegram_conversations` | una conversazione per utente, scade dopo 15 minuti; `callback_data` = `codice:azione[:argomento]` e ogni codice va registrato in `BotHandler::FLOWS` (`n` nuova, `s` sposta, `a` annulla, `m` modifica, `o` offri scambio, `r` richieste, `e` assemblea, `v` evento). `NewAssemblyFlow` e `NewAssociationEventFlow` estendono `NewSessionFlow`. Ogni scrittura chiede conferma |
| Scritture sugli eventi | `App\Actions\{CreateEvent, UpdateEvent, CancelEvent}` | condivise tra `EventController` e bot: autorizzano l'utente indicato e applicano le regole. Il cambio giorno passa da `SessionSwapService` |
| Pulsanti dal gruppo | `/start new_<data>`, `/start swap_<id>` | aprono la chat privata sul giorno o sulla richiesta; serve l'account collegato |
| Notifiche personali | `TelegramLink::channelsFor()`, `App\Notifications\Channels\TelegramChannel`, colonna `telegram_links.notification_channel` | `SessionMoved` e `SessionSwapped` hanno `toMail` e `toTelegram`; senza collegamento o senza token resta la sola email |
| `/settimana` | `WeekSchedule` | settimana lunedì-domenica in `Europe/Rome`, messaggi spezzati sotto i 4096 caratteri |
| Artisan | `telegram:set-webhook`, `telegram:poll` | |

Regole da non rompere: il sito non dipende da Telegram (l'invio è sempre in coda, con retry e rispetto di `retry_after`; se il topic non esiste più l'impostazione si azzera e i CD collegati ricevono un avviso privato, al massimo ogni 6 ore); date e orari sempre `Europe/Rome`; testo in HTML di Telegram con `MessageFormatter::e()` su ogni dato dell'utente; ogni azione del bot deve passare dai Gate dell'utente collegato (`Gate::forUser`), mai da privilegi propri.

---

## 📨 Segnalazioni

Pagina `/reports` (voce di menu «Segnalazioni» e link «Segnala un problema» nel footer, per ogni utente **loggato**, anche con email non verificata) per scrivere al CD un **problema**, una **funzione scomoda**, una **nuova funzione** o una **domanda** su come funziona il sito. Piano in `implementationPlan-V-segnalazioni.md`.

- **Chi vede cosa**: l'autore vede solo le proprie. Le segnalazioni **tecniche** (`Report::TECHNICAL_TYPES`: problema, funzione scomoda, nuova funzione) le gestisce solo l'**Admin**; le **domande** le gestiscono Admin e CD. Un CD vede quindi le domande e le proprie segnalazioni, non quelle tecniche degli altri. Lo staff vede di default quelle «da seguire» (aperte e in lavorazione), con filtri per stato e tipo.
- **Stati**: `open` (Aperta), `in_progress` (In lavorazione), `resolved` (Risolta), `rejected` (Non accolta); lo staff li cambia in qualsiasi direzione e `closed_at`/`closed_by` seguono. Su una segnalazione chiusa l'autore non può più scrivere, lo staff sì.
- **Conversazione**: tabella `report_comments`; autore e staff si scambiano messaggi nella pagina di dettaglio.
- **Avvisi** (in coda, canale secondo la preferenza personale email/Telegram, `TelegramLink::channelsFor()`): `ReportCreated` a chi gestisce la segnalazione (`Report::handlers()`: Admin, più CD se è una domanda, con email verificata); `ReportActivity` (messaggio o cambio stato) all'autore quando agisce chi gestisce, a chi gestisce quando scrive l'autore; mai a chi ha agito.
- **Utente eliminato**: la segnalazione resta (`user_id` → `NULL`, «Utente eliminato»).
- **Dove**: `App\Http\Controllers\ReportController`, modelli `Report` (costanti `TYPES`/`STATUSES`) e `ReportComment`, Gate `manage-reports` (staff, per la voce di elenco), `handle-report`, `view-report`, `comment-report` in `AppServiceProvider`, viste `resources/views/reports/*`. Il campo «pagina interessata» è preriempito dal link del footer (mai per le pagine con token: collegamento Telegram e verifica email).
- **Copia per Claude**: sulle segnalazioni tecniche solo l'Admin (Gate `copy-report-brief`, mai il CD) trova il pulsante «📋 Copia per Claude», che copia negli appunti il testo di `Report::toDevBrief()` (markdown compatto: titolo, tipo, stato, autore, pagina, descrizione, messaggi su una riga ciascuno e il compito da svolgere secondo il tipo) da incollare in chat.
- Non incluso (possibile in futuro): comando Telegram, assegnazione a una persona del CD, allegati.

---

## 🔑 Mazzi di chiavi della sede

Pagina `/key-bunches` (voce di menu «Mazzi di chiavi», visibile a ogni utente **loggato**) che dice **chi ha i mazzi di chiavi** della sede. I mazzi sono **tutti uguali**: si gestiscono i mazzi, non le chiavi singole. Piani: `implementationPlan-V-chiavi.md` (prima versione a chiavi singole) e `implementationPlan-V-mazziDiChiavi.md` (conversione ai mazzi).

- **Numero di mazzi**: lo decide il CD (`manage-key-bunches`). «Aggiungi mazzi» chiede solo **quanti** (1-20) e il proprietario: i nomi sono automatici, «Mazzo N» (`KeyBunch::nextNumber()` = massimo N già usato + 1). Il nome si può cambiare da «Modifica mazzo»; il CD può anche cambiare proprietario ed eliminare un mazzo.
- **Proprietario**: ogni mazzo ne ha uno e deve far parte del CD (ruolo `CD` o `ADMIN`, `User::isStaff()`). **Possessore**: di default il proprietario; il proprietario (o lo staff) può **prestarlo** a un utente registrato o a una persona esterna (nome libero), con motivo e restituzione prevista facoltativa, poi segnarlo **restituito** (può farlo anche il possessore). Una delega oltre la data prevista è mostrata «In ritardo» (nessun promemoria automatico).
- **Storico**: `key_bunch_logs` (creato, modificato, cambio proprietario, prestato, restituito) con chi ha agito; i nomi sono copiati come testo, quindi restano leggibili anche se un utente viene eliminato.
- **Vincoli su `UserController`**: non si può togliere il ruolo né eliminare un utente che possiede mazzi (prima vanno riassegnati, FK `restrictOnDelete`); se si elimina chi ne aveva uno in prestito, il mazzo torna al proprietario con una riga di storico.
- **Avviso**: chi riceve un mazzo in prestito (utente registrato) riceve `KeyBunchDelegated` per email/Telegram secondo la sua preferenza.
- **Dove**: `App\Http\Controllers\KeyBunchController`, modelli `KeyBunch` (`delegateTo()`, `markReturned()`, `nextNumber()`) e `KeyBunchLog`, tabelle `key_bunches` e `key_bunch_logs` (rinominate dalle vecchie `association_keys*` dalla migrazione `2026_12_19_100000`), Gate `manage-key-bunches`, `delegate-key-bunch`, `return-key-bunch`, vista `resources/views/key-bunches/index.blade.php`. Bot: pulsante «Mazzi di chiavi» in `/profilo`.
- Non incluso (possibile in futuro): comando Telegram `/chiavi`, promemoria automatici di restituzione.

---

## ⏰ Scheduler
Per testare il ciclo di disattivazione gruppi da riga di comando:
```bash
# Esecuzione diretta
php artisan app:deactivate-groups

# Visualizzazione task schedulati
php artisan schedule:list
```

Task pianificati (`routes/console.php`), eseguiti in produzione dal servizio `worker` con `schedule:work`:

| Task | Quando | Cosa fa |
|---|---|---|
| `app:deactivate-groups` | 15 agosto, 00:00 (`Europe/Rome`) | disattiva i gruppi creati prima del 15 agosto |
| `prune-calendar-imports` | ogni giorno | elimina da `storage/app/private/imports` i file temporanei dell'import calendario più vecchi di 24 ore |

---

## 🗺️ Mappa del Codice

| Area | Dove | Note |
|---|---|---|
| Rotte | `routes/web.php`, `routes/console.php` | nessuna API separata: solo web + 2 endpoint JSON pubblici |
| Autorizzazioni | `App\Providers\AppServiceProvider` | tutti i Gate (tabella sotto) e il testo italiano dell'email di verifica |
| Controller | `app/Http/Controllers/` | `AuthController` (login, registrazione, quick-login locale), `CalendarController` (pagina, feed FullCalendar, disponibilità), `EventController`, `GroupController`, `RoomController`, `UserController`, `ProfileController`, `EmailVerificationController`, `SessionSwapController`, `CalendarImportController`, `IcsCalendarController` |
| Azioni condivise | `app/Actions/` | creazione, modifica e annullamento eventi (sito e bot) |
| Regole di dominio | `app/Services/` | `CalendarScheduler` (capienza, stanze, assemblee e lock: lo usano form, cambio giorno/scambi e import), `SessionSwapService` (cambio giorno, scambi, richieste in attesa), `CalendarImport/*` (parser del foglio + servizio anteprima/commit) |
| Modelli | `app/Models/` | `User`, `Group` (pivot `group_user` con `can_manage_sessions`), `Event`, `EventLog`, `Room` + `RoomWeekday`, `SessionSwapRequest`, `Report` + `ReportComment`, `KeyBunch` + `KeyBunchLog` |
| Effetti collaterali | `app/Observers/EventObserver.php`, `app/Notifications/` | log delle modifiche e annullamento delle richieste obsolete; email `SessionSwapped` e `SessionMoved`; `ReportCreated` e `ReportActivity` per le segnalazioni, `KeyBunchDelegated` per i mazzi di chiavi |
| Eccezioni | `app/Exceptions/SchedulingException.php` | violazione di una regola del calendario (porta `field` e `reason`) |
| Comandi | `app/Console/Commands/` | `app:deactivate-groups`, `app:make-admin {email}`, `telegram:set-webhook`, `telegram:poll` |
| Bot Telegram | `app/Telegram/`, `app/Services/Telegram/`, `app/Jobs/SendTelegramMessage.php` | vedi «Bot Telegram» |
| Database | `database/migrations`, `database/seeders` | `RoleSeeder` (sempre), `DemoSeeder` (solo locale) |
| Frontend | `resources/views`, `resources/css/app.css`, `resources/js` | `app.js`/`bootstrap.js` (entry), `calendar.js` (FullCalendar, entry separata), `nav.js` (menu mobile), `theme.js` (tema) |
| Infra | `Dockerfile`, `docker/`, `docker-compose*.yml`, `.github/workflows/deploy.yml`, `bash/` | vedi «Infrastruttura Docker» |
| Test | `tests/Feature`, `tests/Concerns` | vedi «Suite di Test» |

### Gate

| Gate | Chi passa | Usato per |
|---|---|---|
| `viewLogViewer` | solo `ADMIN` | `/log-viewer` |
| `manage-groups`, `manage-assemblies`, `manage-users`, `manage-rooms`, `import-calendar`, `manage-reports` | staff (`ADMIN` o `CD`) | pagine `/admin/*`, assemblee ed eventi associativi, gestione delle segnalazioni |
| `manage-key-bunches` | staff (`ADMIN` o `CD`) | aggiungere, modificare ed eliminare i mazzi di chiavi |
| `delegate-key-bunch`, `return-key-bunch` | staff o proprietario del mazzo (la restituzione anche il possessore) | `/key-bunches/{bunch}/delegate`, `/key-bunches/{bunch}/return` |
| `handle-report`, `view-report`, `comment-report` | `handle-report`: Admin (tutte) o CD (solo domande); `view-report`: autore o chi gestisce; `comment-report`: chi gestisce o l'autore finché è aperta | `/reports/{report}` |
| `manage-group-sessions` (gruppo) | staff, oppure responsabile di quel gruppo attivo | creare sessioni di un gruppo |
| `update-session` (evento) | staff, oppure responsabile del gruppo della sessione | modificare, richiedere il cambio giorno |
| `delete-event` (evento) | staff, oppure responsabile del gruppo della sessione | annullare la sessione / eliminare l'evento |

### Rotte

| Accesso | Rotte |
|---|---|
| Pubbliche | `/` → `/calendar`, `/calendar` (`?filter=my-groups`, `?view=list`, `?mode=`, `?date=`), `/reset-password/{token}`, `/invite/{token}` (link firmato), `GET /calendar/events`, `GET /calendar/availability`, `GET /calendar/ics/{token}`, `/up` (health check), `POST /telegram/webhook` (segreto nell'header), `/telegram/link/{token}` (conferma del collegamento, anche per ospiti) |
| Ospiti | `/login`, `/register`, `/forgot-password` (throttle), `/quick-login/{ruolo}` (solo `APP_ENV=local`) |
| Utente loggato | `/profile*`, `/email/verify*`, `/events/*` (le azioni sono protette dai Gate), `/swap-requests`, `POST /events/{event}/swap-requests`, `DELETE /swap-requests/{id}`, `POST /logout` |
| Staff | `/admin/groups*`, `/admin/users*`, `/admin/rooms*`, `/admin/import/calendar*` |
| Admin | `/log-viewer` |

---

## 🧭 Flusso di Lavoro e Convenzioni

- **Modifiche non banali**: analisi → piano in `implementationPlan-{cosaSiFa}.md` nella radice → esecuzione → a lavoro finito il file diventa `implementationPlan-V-{cosaSiFa}.md`. Le modifiche molto piccole non richiedono il piano. I piani già eseguiti sono lo storico delle decisioni di ogni fase.
- **`todo.md`** rispecchia ogni modifica (una fase per intervento, voci spuntate solo se verificate); **questo README** deve restare sufficiente per entrare nello sviluppo senza altre spiegazioni, quindi va aggiornato insieme al codice.
- Mai modificare `vendor/` e `node_modules/`. Dopo un `composer require` committare `composer.json` e `composer.lock` (il `Dockerfile` installa dal lock).
- Le regole del calendario (capienza, assemblee, spostamenti) si cambiano **solo** in `CalendarScheduler`/`SessionSwapService`, mai nei controller o nel modello `Event`; le regole di accesso nei Gate di `AppServiceProvider`.
- Nel progetto non esiste (per ora) una cartella `.agent/rules/` con regole specifiche.

### Documenti nel repository

| File | Cos'è | Stato |
|---|---|---|
| `README.md`, `todo.md` | documentazione viva e stato dei lavori | aggiornati con il codice |
| `situazione-di-partenza.md` | brief originale dell'associazione | storico: la regola «ogni membro del gruppo può modificare le sessioni» è stata sostituita dal permesso per gruppo |
| `analisi-preprogetto.md` | analisi iniziale dei requisiti | storico |
| `analisi-finale-modifiche.md` | decisioni che hanno generato le fasi 13-21 | storico (il codice ha poi aggiunto verifica email, profilo, cambio giorno immediato) |
| `ChatGPT-Analisi piano modifiche-*.md` | export della chat di analisi | storico, non modificare |
| `implementationPlan-V-*.md` | piani delle modifiche già eseguite | storico |
| `analisi-botTelegram.md` | requisiti e decisioni del bot Telegram | attuale (in attesa dell'ok del referente CD sui punti della sezione 13) |
| `implementationPlan-V-botTelegram.md` | piano del bot Telegram per fasi A/B/C | eseguito (verifiche a mano in `todo.md`) |
| `example/esempio-di-excel.jpg` | foglio mensile reale usato come riferimento dall'import | riferimento |

## 🔷 Logo Hexmire

Il logo del sito è la cornice personale (`https://mandich.dev/main-logo.svg`) con dentro `public/icon.svg`. Lo stage `icon-builder` scarica la cornice, la compone con `docker/icons/compose-logo.py` (riserva: `docker/icons/main-logo.svg`) e genera le icone. Il logo composto è `build/icons/logo.svg`; header, login, apple-touch e icone 192/512 usano il logo composto, anche le favicon 16/32/48. Build-arg: `LOGO_URL`, `LOGO_CACHEBUST`. La cornice viene riscaricata quando cambia `.env-overrides` (ogni release). Dove le sezioni sopra dicono che le icone derivano solo da `public/icon.svg`, vale questa. `public/icon.svg` è ritagliato a cerchio, così non copre l'esagono.

## Test, build e notifiche

- Il workflow di deploy esegue in ordine `test` (`composer test` su PHP 8.2), `build` e `deploy`: se un passo fallisce i successivi non partono.
- `test` e `build` mandano su Telegram inizio, successo ed errore con `.github/notify.sh`. Servono i secret della repo `TELEGRAM_BOT_TOKEN` e `TELEGRAM_CHAT_ID` (senza, i messaggi vengono saltati).
- Le notifiche del deploy (inizio, riuscito, fallito con vecchia versione online, sito down) le manda `~/scripts/deploy-image.sh` sul server, che legge `~/scripts/telegram.env`.

### Seguire il workflow dal terminale

Dopo il push `bash/all.sh` lancia `bash/watch-run.sh`: mostra l'avanzamento di job e step e, quando un job finisce, il suo log (GitHub non fornisce i log in diretta). Esce con errore se il workflow fallisce; Ctrl+C smette di seguirlo senza fermare il deploy. Si può lanciare anche da solo. Serve `gh` autenticato (`gh auth login`); se manca, il commit e il push avvengono comunque.

### Quando il deploy viene saltato

- Push di soli file `.md`: il workflow non parte.
- Solo `bash/*.sh`, `.github/` o il numero di versione in `.env-overrides` (oltre ai `.md`): girano i test, ma non build e deploy. Lo decide `.github/needs-deploy.sh`, confrontando con l'ultimo deploy riuscito.
- Di conseguenza una modifica al workflow che cambia la build ha effetto al primo deploy: per farlo subito, Actions → workflow di deploy → «Run workflow».
