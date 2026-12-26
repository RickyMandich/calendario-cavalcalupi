# TODO List - Calendario Cavalcalupi

> Stato allineato al codice il 2026-11-01 (versione `1.0.11`, ultimo commit 2026-10-23). `[x]` = fatto e presente nel codice/repository. Restano aperte le voci che richiedono di eseguire `php artisan test` / `migrate` / `npm run build`, di provare il sito nel browser o di verificare la produzione (non verificabili leggendo il codice).

- [x] **Fase 1: Setup Progetto & Pacchetti**
  - [x] Installare `spatie/laravel-permission` e pubblicare le migrazioni.
  - [x] Installare `opcodesio/log-viewer:^3.24`.
  - [x] Installare `spatie/icalendar-generator`.
  - [x] Installare e configurare BladewindUI e Tailwind CSS.

- [x] **Fase 2: Migrazioni & Database**
  - [x] Modificare la migrazione `users` aggiungendo la colonna `ics_token`.
  - [x] Creare la migrazione per `groups` (`id`, `name`, `is_active`, `timestamps`).
  - [x] Creare la migrazione pivot `group_user`.
  - [x] Creare la migrazione per `events` (`title`, `description`, `start_time`, `end_time`, `type`, `group_id`, `created_by`, `timestamps`).
  - [x] Creare la migrazione per `event_logs` (`event_id`, `user_id`, `action`, `old_data`, `new_data`, `timestamps`).
  - [x] Creare Seeder per Ruoli Spatie (`ADMIN`, `CD`, `Membro`).

- [x] **Fase 3: Modelli & Logica di Business**
  - [x] Configurare il modello `User` (relazioni, ruoli Spatie, generazione automatica di `ics_token` all'evento `creating`).
  - [x] Configurare il modello `Group` e gli scope per i gruppi attivi.
  - [x] Configurare il modello `Event` includendo la validazione (Sessione deve avere `group_id` attivo, altri eventi no).
  - [x] Configurare il modello `EventLog`.
  - [x] Implementare un Observer o Listener Eloquent per salvare in `event_logs` le modifiche alle sessioni.

- [x] **Fase 4: Scheduler & Disattivazione Gruppi**
  - [x] Creare il comando Artisan `app:deactivate-groups`.
  - [x] Configurare lo scheduler in `routes/console.php` per l'esecuzione il 15 agosto alle 00:00 (timezone Europe/Rome).

- [x] **Fase 5: Autenticazione & Permessi**
  - [x] Definire Policy e Gate per il controllo accessi (gestione gruppi per CD/ADMIN, modifica sessioni solo ai membri del gruppo o CD/ADMIN).
  - [x] Proteggere la rotta `/log-viewer` per il solo ruolo `ADMIN`.

- [x] **Fase 6: Feed ICS Personalizzato**
  - [x] Creare la rotta ed il controller `IcsCalendarController`.
  - [x] Implementare la logica di generazione `.ics` filtrata per utente (sessioni dei propri gruppi attivi + assemblee/eventi).

- [x] **Fase 7: Frontend & Interfaccia Utente (BladewindUI)**
  - [x] Creare la vista del Calendario principale con toggle per il filtro (Tutti gli eventi / Solo i miei gruppi).
  - [x] Inserire la modale/pulsante per ottenere e copiare il link ICS personale.
  - [x] Creare l'interfaccia di gestione Gruppi e Assegnazione Utenti (riservata a CD e ADMIN).
  - [x] Creare le form di creazione/modifica eventi e sessioni.
  - [x] Creare il componente per visualizzare lo storico/log delle modifiche di una sessione.

- [x] **Fase 8: Palette verde e bianco**
  - [x] Definire la scala `brand` (verde) in `@theme` e i componenti `.panel`, `.field`, `.field-label`, `.btn-primary`, `.btn-secondary` in `resources/css/app.css`.
  - [x] Migrare `layouts/app.blade.php` al tema chiaro verde/bianco (header bianco, footer verde, `theme-color`).
  - [x] Migrare le viste `calendar/index`, `events/*`, `admin/groups/index`, `auth/*` alla nuova palette.
  - [x] Documentare palette e componenti nel README.

- [x] **Fase 9: Icone del sito generate da SVG (Docker)**
  - [x] Creare l'SVG sorgente `public/icon.svg`.
  - [x] Creare `docker/icons/generate-icons.sh` (favicon, apple-touch, android-chrome, `site.webmanifest`).
  - [x] Aggiungere lo stage `icon-builder` al `Dockerfile` e consegnare le icone in `/opt/build-seed/icons` (-> `/build/icons/*`). *(Il percorso è poi diventato `/opt/build-assets/icons`, vedi Fase 10.)*
  - [x] Servire `/favicon.ico` da nginx con la favicon generata.
  - [x] Creare `layouts/favicons.blade.php` e includerlo in `layouts/app.blade.php`; usare `icon.svg` come logo. *(Dalla Fase 25 il logo usa i file generati in `build/icons`, non più `icon.svg`.)*
  - [x] Documentare le icone nel README.
  - [x] Verificare dopo il primo build Docker: `/build/icons/favicon.ico`, `/build/icons/site.webmanifest` e `/icon.svg` rispondono 200. *(`/icon.svg` non è più servito da nginx dalla Fase 25.)*

- [x] **Fase 10: Allineamento Docker Compose a unlimiteddb**
  - [x] Allineare `docker-compose.yml` (immagine `calendario-cavalcalupi:prod` condivisa da app e worker, asset su `public/build` in nginx).
  - [x] Creare `docker-compose.dev.yml` e `docker/mysql/init.dev.sql` (subnet `172.25.0.0/24`, nginx su 8000, DB su 3307).
  - [x] Allineare `Dockerfile` e `docker/entrypoint.sh` (`/opt/build-assets`, copia anche in `public/build`).
  - [x] Allineare `docker/nginx/default.conf` (rimossa location `/build/`, favicon con `try_files`). *(Dalla Fase 22 la location `/build/` esiste di nuovo, con `alias /var/www/build/`.)*
  - [x] Aggiungere `schedule:work` a `docker/supervisor/worker.conf` (necessario per `app:deactivate-groups`).
  - [x] Aggiornare `.dockerignore` (`public/build`, `public/hot`) e README (sezione Docker).
  - [x] Provare `docker compose -f docker-compose.dev.yml up -d --build` e verificare `http://localhost:8000`.

- [x] **Fase 11: Feed ICS non sincronizzato su Google Calendar**
  - [x] Causa individuata: il link ICS nel modale era `http://` (Laravel dietro Traefik/Cloudflare senza proxy fidati).
  - [x] Dichiarare `trustProxies(at: '*')` in `bootstrap/app.php` e documentarlo nel README.
  - [x] Dopo il deploy: verificare che il link nel modale inizi con `https://`, rimuovere il calendario da Google Calendar e riaggiungerlo.
  - [x] Se ancora vuoto: controllare i log nginx (`grep calendar/ics`) e le regole Cloudflare (Bot Fight Mode / WAF) su `/calendar/ics/*`.

- [x] **Fase 12: Orari del feed ICS sfasati di 2 ore su Google Calendar**
  - [x] `IcsCalendarController`: gli orari vengono esportati con fuso esplicito `Europe/Rome` (`shiftTimezone`), indipendente dal fuso con cui Carbon li legge.
  - [x] Test `test_feed_exports_times_in_rome_timezone_regardless_of_php_default_timezone`.
  - [x] Dopo il deploy: verificare su Google Calendar (anche per le sessioni già create) e controllare `config('app.timezone')` sul server.

> Piani di implementazione per le modifiche di `analisi-finale-modifiche.md` (ordine consigliato). Tutti i piani eseguiti sono stati rinominati `implementationPlan-V-*.md` (restano nella radice come storico).
> Le fasi 14-21 sono state verificate/completate nel codice il 2026-10-21; restano le verifiche manuali indicate (Docker, MariaDB, browser).

- [x] **Fase 13: Verifica stato attuale** (`implementationPlan-V-verificaStatoAttuale.md`)
  - [x] Baseline test e git pulito; verifiche Docker/icone (fasi 9-10) e post-deploy (fasi 11-12); controllo account demo e `MAIL_*` in produzione.

- [x] **Fase 14: Sicurezza registrazione e quick-login (P0)** (`implementationPlan-V-sicurezzaRegistrazioneEQuickLogin.md`)
  - [x] Separare `RoleSeeder` (solo ruoli) da `DemoSeeder` (solo locale); `DatabaseSeeder` aggiornato.
  - [x] Quick-login registrato solo con `APP_ENV=local`; pulsanti demo nascosti altrove.
  - [x] Throttle su login/registrazione; `ics_token` fuori da `$fillable`; test di non-regressione (`RegistrationSecurityTest`).
  - [x] Pulizia account demo in produzione: verificato il 2026-11-04, nessun utente `@cavalcalupi.it` in produzione.

- [x] **Fase 15: Gestione ruoli da interfaccia** (`implementationPlan-V-gestioneRuoliUtenti.md`)
  - [x] `User::isStaff()`, Gate `manage-users`, comando `app:make-admin`.
  - [x] Pagina Utenti (ricerca, cambio ruolo, ultimo Admin protetto, log) + link nel layout; test (`UserRolesTest`, `MakeAdminCommandTest`).
  - [x] README aggiornato.

- [x] **Fase 16: Permesso gestione sessioni per gruppo** (`implementationPlan-V-permessoGestioneSessioni.md`)
  - [x] Migrazione `group_user.can_manage_sessions`; relazioni e metodi su `User`/`Group`.
  - [x] Gate `update-session`, `manage-group-sessions`, `delete-event`; `EventController` riscritto (niente più eliminazione per `created_by`).
  - [x] Interruttore "Responsabile" in `admin/groups`; test (`SessionManagementPermissionTest`).
  - [x] README aggiornato; `situazione-di-partenza.md` (brief originale) resta com'è, con un avviso in testa che indica le regole superate.

- [x] **Fase 17: Stanze, capienza e regole del calendario** (`implementationPlan-V-stanzeERegoleCalendario.md`)
  - [x] Migrazioni e modelli `rooms`/`room_weekday`; pagina Stanze (`RoomController`); `SchedulingException`.
  - [x] `CalendarScheduler` (capienza, slot, assemblee per sovrapposizione oraria, lock) e integrazione in `EventController`.
  - [x] Endpoint pubblico `/calendar/availability`; suggerimento disponibilità nei form; test (`SchedulerRulesTest`, `RoomsAndAvailabilityTest`).
  - [x] README.
  - [x] Prova di concorrenza su MariaDB (manuale).

- [x] **Fase 18: Spostamento diretto e scambio sessioni** (`implementationPlan-V-spostamentoDirettoESwap.md`; il flusso di cambio giorno è stato poi modificato dalla Fase 30)
  - [x] Tabella `session_swap_requests` (una pendente per sessione); `SessionSwapService` (richiesta, abbinamento a specchio, annullamento).
  - [x] Scambio atomico con orari invariati, log con `_context`, notifica email `SessionSwapped`.
  - [x] Viste (show, elenco richieste), regola "passato", test (`SessionSwapTest`).
  - [x] README.
  - [x] Configurazione `MAIL_*` / Resend in produzione: funzionante (verificato 2026-11-04, vedi Fase 28).

- [x] **Fase 19: Modalità scura** (`implementationPlan-V-modalitaScura.md`)
  - [x] Rimappatura scale colore sotto `.dark`, variabili semantiche, script anti-lampo e toggle sistema/chiaro/scuro.
  - [x] Overlay modali e footer su variabili semantiche; test `ThemeToggleTest`.
  - [x] README.
  - [x] Checklist visiva e contrasto nel browser (viste auth, eventi, utenti, input date): verificata (2026-11-04).

- [x] **Fase 20: Calendario visuale (FullCalendar)** (`implementationPlan-V-calendarioVisuale.md`)
  - [x] Dipendenze npm + entry Vite; feed JSON `/calendar/events`; vista elenco `?view=list`.
  - [x] Badge capienza/assemblea per giorno, modale di dettaglio, stile adattivo al tema; test (`CalendarEventsFeedTest`).
  - [x] README.
  - [x] Verifica visiva nel browser (mobile incluso): verificata (2026-11-04).

- [x] **Fase 21: Importazione calendario da Excel** (`implementationPlan-V-importazioneCalendarioExcel.md`; nata come "Excel/CSV", riscritta nella Fase 22: oggi accetta solo `.xlsx`/`.xls`)
  - [x] Parser, servizio con anteprima + commit tutto-o-niente (stesse regole del form), controller e viste, modello scaricabile, pulizia file temporanei.
  - [x] Test scritti (`CalendarImportTest`); `Dockerfile` (stage composer) con `gd` e `zip`.
  - [x] Installare `phpoffice/phpspreadsheet` (richiede `ext-gd`; in locale `--ignore-platform-req=ext-gd`) e far passare i test (97 test verdi, build Docker ok, migrazione `session_swap_requests` applicata).
  - [x] README.
  - [x] Prova manuale dell'import nel browser con un file reale: fatta.

- [x] **Fase 22: Import dal foglio mensile reale** (`implementationPlan-V-importazioneCalendarioFoglioMensile.md`)
  - [x] Parser su layout a griglia (mese, etichette `Giovedì 3`, tavoli a 2 righe, bande su celle unite anche su due giorni, cambio mese).
  - [x] Servizio: anno di stagione, controllo giorno della settimana, orari 21:30–00:00, sistema nella descrizione, select gruppi (anche «crea nuovo») e bande (associativo/assemblea/ignora), commit tutto-o-niente.
  - [x] Controller, vista e test riscritti; rimosso il modello scaricabile (poi reintrodotto nella Fase 24); titolo del feed senza ripetizione del nome gruppo.
  - [x] Pagina Utenti: riquadri arrotondati con bordino, `.badge` definita.
  - [x] `php artisan test`: 103 test verdi (394 asserzioni) *(conteggio di allora: le fasi 24-30 hanno aggiunto test)*.
  - [x] Nginx: asset serviti da `/var/www/build` (fix `read-only file system` in produzione).
  - [x] Ricostruire/riavviare in dev e produzione (il deploy lo fa a ogni push) e verificare `/build/...`, `/favicon.ico` (verificato 2026-11-04).
  - [x] Provato con il **file Excel reale** (formato cella sistema/campagna, bande unite): fatto.

- [x] **Fase 23: `.env-overrides` e versionamento (allineato a unlimiteddb)**
  - [x] Creare `.env-overrides` (tracciato in Git) con `APP_VERSION_TYPE/PRIMARY/SECONDARY/TERTIARY` e `APP_VERSION` (parte da `1.0.0`; oggi `1.0.11`).
  - [x] Caricarlo in `bootstrap/app.php` con `Dotenv::createMutable(...)->safeLoad()` prima di `Application::configure(...)`.
  - [x] Aggiungere `bash/all.sh` (incremento versione) e `bash/cmt.sh` (commit con versione + push).
  - [x] Documentare nel README (sezione Configurazione Environment).
  - [x] Verificato in locale: `env('APP_VERSION')` e `bash/all.sh` funzionano.
  - [x] Esporre la versione in `config('app.version')` (`config/app.php`) e mostrarla nel footer di `layouts/app.blade.php`.
  - [x] Versione nel footer in produzione controllata (2026-11-04).

- [x] **Fase 24: modello Excel scaricabile nella pagina di import**
  - [x] Creare il modello generico (ottobre 2026 + foglio "Istruzioni") e linkarlo in `admin/import/calendar.blade.php` con `asset('modello-importazione-calendario.xlsx')`.
  - [x] Documentare nel README (sezione Import calendario).
  - [x] Modello rivisto: righe vuote tra le settimane, sistema e gruppo in due celle sovrapposte, max 3 tavoli giovedì e 5 venerdì, "Gioco libero" solo sul giorno saltato.
  - [x] `CalendarImportParser`: legge anche sistema + gruppo su due righe (riga sotto la serata); test `test_system_and_group_in_two_stacked_cells_are_read_like_one_cell`.
  - [x] Copiare il file in `public/modello-importazione-calendario.xlsx` (presente nel repository, committato con la 1.0.5).
  - [x] `php artisan test` del 2026-11-04: 165 test verdi (683 asserzioni), compreso `CalendarImportTest`.
  - [x] Provato: modello scaricato dalla pagina e ricaricato nell'import, l'anteprima lo legge.

- [x] **Fase 25: Fix logo 404 e navbar mobile** (`implementationPlan-V-fixLogoENavbarMobile.md`; versione 1.0.6)
  - [x] Causa del 404: location nginx `= /icon.svg` con `try_files /public/icon.svg` (percorso doppio `public/public`); rimossa.
  - [x] Logo (header, login, registrazione) e favicon dai file generati in `build/icons` (niente più `icon.svg` diretto).
  - [x] Menu a comparsa mobile (hamburger, `nav.js`), link in `layouts/partials/nav-links.blade.php`, account in fondo al menu sotto `sm`.
  - [x] Test `NavigationTest`, README.
  - [x] `php artisan test` verde (2026-11-04).
  - [x] `npm run build`: eseguito a ogni build Docker (stage del `Dockerfile`), non serve lanciarlo a mano.
  - [x] Provato nel browser a 375px; in produzione `/build/icons/android-chrome-192x192.png` risponde 200 (2026-11-04).

- [x] **Fase 26: Verifica email e restrizioni per utenti non verificati** (`implementationPlan-V-verificaEmail.md`; versione 1.0.6)
  - [x] `User implements MustVerifyEmail`, `EmailVerificationController`, rotte `verification.*`, email in italiano, invio alla registrazione (in `try/catch`).
  - [x] Non verificato: solo ruolo Membro (`UserController`), niente gruppi (`Group::addUser`, elenco in `admin/groups`), niente feed ICS (403 + modale nascosto).
  - [x] Banner nel layout, pagina `auth/verify-email`, badge nella pagina Utenti, `app:make-admin` e `DemoSeeder` verificano l'email.
  - [x] Migrazione backfill (staff e membri di gruppi esistenti = verificati).
  - [x] Test `EmailVerificationTest`; `AuthorizationGatesTest`, `EventAndGroupLogicTest`, `IcsCalendarControllerTest` passati a `User::factory()`; README.
  - [x] `php artisan test` verde; migrazione `2026_10_22_120000_...` applicata in dev e in produzione.
  - [x] Utenti esistenti non verificati in produzione: 0 (2026-11-04).
  - [x] Registrazione + link di verifica provati in produzione con una mail reale: funziona (2026-11-04).

- [x] **Fase 27: Deploy fallito per permessi su `storage/app/private/imports`** (versioni 1.0.7 e 1.0.8)
  - [x] Causa: la build Docker sul server non legge `storage/app/private/imports` (creata dal container con permessi 0700) -> `permission denied` nel build context.
  - [x] `.dockerignore`: esclusi `storage/app/private`, `storage/app/public`, `storage/logs`, `storage/framework/{cache,sessions,views}`; README.
  - [x] Secondo errore causato dal `.dockerignore`: `composer dump-autoload` falliva (`Please provide a valid cache path`) perché `storage/framework/views` non esisteva nell'immagine; il `Dockerfile` ora ricrea le cartelle di `storage/` con `mkdir -p`.
  - [x] Commit e push (1.0.7 "fix deploy", 1.0.8 "still fix deploy").
  - [x] Deploy funzionante: in produzione risultano applicate tutte le migrazioni fino a `2026_10_22_200000_...` (2026-11-04).
  - [x] Migrazioni in produzione: `/home/ubuntu/scripts/deploy.sh` esegue `migrate --force` a ogni deploy (l'`entrypoint.sh` no).
  - [x] Controllo visivo in produzione: logo, hamburger e calendario senza errori in console (2026-11-04).

- [x] **Fase 28: Mailer Resend in produzione (`Class "Resend" not found`)** (versione 1.0.9)
  - [x] Causa: `MAIL_MAILER=resend` ma il pacchetto `resend/resend-php` non era in `composer.json`/`composer.lock` (la registrazione non dà errore grazie al `try/catch`, l'email non parte).
  - [x] README e `.env.example` documentano Resend.
  - [x] `composer require resend/resend-php`: il pacchetto (`^1.17`) è in `composer.json`, committato con la 1.0.9.
  - [x] `composer.lock` contiene `resend/resend-php` (verificato 2026-11-04).
  - [x] Pacchetto presente nell'immagine di produzione (`vendor/resend`, verificato 2026-11-04).
  - [x] Verificato in produzione: Resend configurato, registrazione di prova e link di verifica funzionanti (2026-11-04).

- [x] **Fase 29: Profilo utente e gestione utenti** (`implementationPlan-V-profiloEGestioneUtenti.md`; versione 1.0.10)
  - [x] Migrazione `2026_10_22_200000_make_user_references_nullable_on_user_delete`: `events.created_by`, `event_logs.user_id`, `session_swap_requests.requested_by` da `cascadeOnDelete` a `nullOnDelete` (eliminare un utente non cancella più le sue sessioni).
  - [x] `ProfileController` + vista `profile/edit` + rotte `profile.*`: nome, email (password attuale, verifica riparte), password, rigenerazione token ICS; link al profilo dal nome nell'header e nel menu mobile.
  - [x] `UserController`: `setVerified` (checkbox "Confermato"), `resendVerification` ("Reinvia mail"), `destroy` ("Elimina": non sé stessi, non l'ultimo Admin, scambi pendenti annullati, sessioni DB eliminate); vista `admin/users/index` aggiornata.
  - [x] Test `ProfileTest` e `UserManagementActionsTest`; README.
  - [x] `php artisan test` verde; migrazione `2026_10_22_200000_...` applicata in produzione.
  - [x] `php artisan migrate` eseguita in dev (2026-11-04).
  - [x] Provato nel browser: modifica profilo, cambio email con mail reale (Resend), rigenerazione token + re-iscrizione calendario, checkbox Confermato, Reinvia mail, eliminazione di un utente di prova con sessioni create.

- [x] **Fase 30: Cambio giorno immediato e annullamento sessione** (`implementationPlan-V-cambioGiornoImmediato.md`; modifica la Fase 18; versione 1.0.11)
  - [x] `SessionSwapRequest::markCompleted(?self $other = null)`; `SessionSwapService::request()` sposta subito se il giorno ha un posto libero (`moveDirectly`, log `direct_move`), rifiuta i giorni senza stanze, altrimenti richiesta pendente + abbinamento a specchio.
  - [x] `SessionSwapService::fulfillWaiting()`: alla liberazione di un posto (sessione annullata o spostata) esegue le richieste in attesa, più vecchia prima, con cascata; salta le richieste in conflitto con assemblee; notifica email `SessionMoved`.
  - [x] `EventController`: data/ora modificabili a mano solo da CD/Admin (i responsabili cambiano solo titolo e descrizione); `update()` e `destroy()` richiamano `fulfillWaiting`; messaggio «Sessione annullata.».
  - [x] Viste `events/show` (sezione «Cambio giorno», «Annulla sessione», log `direct_move`/`waiting_request`), `events/edit` (date solo staff), `swap-requests/index` (testi).
  - [x] Test `DayChangeRequestTest` (spostamento immediato, attesa, rilascio posto, cascata, permessi del form); README aggiornato.
  - [x] `php artisan test` verde (2026-11-04), compresi `SessionSwapTest` e `DayChangeRequestTest`.
  - [x] Provato nel browser: richiesta su giorno libero (sposta subito), su giorno pieno (resta in attesa), poi annullamento della sessione che occupa il posto con spostamento + email `SessionMoved`.

- [x] **Fase 31: Allineamento della documentazione al codice** (`implementationPlan-V-allineamentoDocumentazione.md`)
  - [x] `README.md`: stack, ruoli (Admin = CD + Log Viewer), feed ICS (email verificata, rigenerazione token), audit trail con `_context`, regole stanze/cambio giorno, seeder demo solo in locale, credenziali demo solo in locale, Resend già installato, titolo «fasi 14-30», scheduler (incluso `prune-calendar-imports`).
  - [x] `README.md`: nuove sezioni deploy (GitHub Actions, `migrate` non automatico), mappa del codice, Gate, rotte, flusso di lavoro e documenti del repository.
  - [x] `todo.md`: riferimenti ai piani con `V-`, voci chiuse in base ai commit 1.0.5-1.0.11, ordine delle fasi, nuove voci aperte (migrazioni in produzione, `composer.lock`).
  - [x] Avviso di stato in testa a `situazione-di-partenza.md`, `analisi-preprogetto.md`, `analisi-finale-modifiche.md`.
  - [x] Commenti nel codice: `routes/web.php` (import solo `.xlsx`/`.xls`) e docblock duplicato in `app/Models/User.php`.
  - [x] Commit (`bash/all.sh`).

- [x] **Fase 32: Esiti delle verifiche del 2026-11-04**
  - [x] `UserRolesTest`: `/** @test */` sostituito da `#[Test]` (eliminati i 6 warning di deprecazione PHPUnit 12).
  - [x] README: il deploy esegue `migrate --force`; nell'immagine di produzione non ci sono `composer` ed `npm`.
  - [x] `UserRolesTest` rilanciato (verde) e modifiche committate (2026-11-04).
  - [x] **Sicurezza**: il token del bot Telegram scritto in chiaro in `/home/ubuntu/scripts/deploy.sh` è stato incollato in chat. Rigenerarlo con BotFather (`/revoke`) e spostarlo in una variabile d'ambiente o in un file non versionato letto dallo script.

- [X] **Fase 33: Calendario con Agenda predefinita, click al dettaglio, elenco per settimana, durata corretta** (`implementationPlan-V-calendarioAgendaEDettaglio.md`; parte da `1.0.12`)
  - [x] `resources/js/calendar.js`: vista iniziale `listWeek` (Agenda) su ogni schermo, toolbar `listWeek,dayGridMonth,timeGridWeek`; il resize riporta all'Agenda solo sotto 640px.
  - [x] `eventClick`: naviga a `extendedProps.url` (dettaglio); senza `url` (ospiti) resta il modale.
  - [x] `CalendarController::index` + `calendar/index.blade.php`: elenco `?view=list` raggruppato per settimana lunedì-domenica con intestazione e badge «Questa settimana».
  - [x] `Event::durationLabel()` e uso in `events/show.blade.php` (fix «2.5 ore e 30 min» → «2 ore e 30 min»).
  - [x] Test: nuovo `EventDurationTest`; in `CalendarEventsFeedTest` raggruppamento per settimana e vista calendario senza elenco.
  - [x] README (sezione Calendario visuale, elenco test, titolo fasi 14-33).
  - [X] Eseguire `php artisan test` (non eseguibile da qui: i due nuovi test sono scritti ma non ancora lanciati) e `npm run build`.
  - [X] Provare nel browser: Agenda all'apertura su desktop e mobile, click da loggato (va al dettaglio) e da ospite (si apre il modale), cambio a Mese e ritorno.
  - [X] Commit con `bash/all.sh`.

- [x] **Fase 34: Bot Telegram** (analisi in `analisi-botTelegram.md`, piano in `implementationPlan-V-botTelegram.md`; fasi A, B e C scritte, verifiche a mano aperte)
  - [x] Raccolti requisiti e decisioni (notifiche nel topic «presenza», ordini in privato con collegamento account, `/settimana`).
  - [x] Analisi dettagliata scritta in `analisi-botTelegram.md` (2026-11-21).
  - [x] Via libera a procedere dato dall'utente il 2026-12-01 con i default dell'analisi (sezione 13).
  - [x] Conferma del referente CD sui default assunti: suono solo per creazione/annullamento, canale personale «entrambe» (fase C), pulsante «Offri scambio» incluso (fase B).
  - [x] `implementationPlan-botTelegram.md` scritto (2026-12-01); le azioni condivise `App\Actions\*` sono state spostate dalla fase A alla B (servono solo quando il bot scrive).
  - [x] **Fase A scritta**: migrazioni `telegram_links`/`telegram_link_tokens`/`telegram_settings`, `TelegramClient` (Http di Laravel, nessun pacchetto nuovo), collegamento account da bot e da Profilo, `/imposta_topic`, notifiche nel gruppo (sessioni, assemblee/eventi, richieste in attesa, riepilogo import, scambio = un messaggio), `/settimana`, `telegram:set-webhook` e `telegram:poll`, `AuthController::register` con `intended()`, README.
  - [x] Test scritti: `TelegramWebhookTest`, `TelegramLinkingTest`, `TelegramSetTopicTest`, `TelegramNotificationsTest`, `TelegramWeekCommandTest` (helper `Tests\Concerns\FakesTelegram`).
  - [x] Fase A: `php artisan test` lanciato il 2026-12-03 (`test.log`): 248 verdi, 2 falliti per errori nei test, poi corretti (`TelegramLinkingTest` con `fresh()`, `TelegramNotificationsTest` con `forceScheme`).
  - [x] 2026-12-04: `test.cmd` con 295 test verdi (1286 asserzioni); in dev build Docker e `migrate` delle 5 migrazioni Telegram.
  - [x] Bot dedicato creato con BotFather e variabili `TELEGRAM_*` configurate (2026-12-04).
  - [x] Fase A: creare il bot dedicato con BotFather, impostare `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET` nel `.env` del server, lanciare `php artisan telegram:set-webhook` dopo il deploy, aggiungere il bot al gruppo e scrivere `/imposta_topic` nel topic «presenza».
  - [x] Fase A: prova con account veri (collegamento da bot e da Profilo, sessione di prova creata/annullata/spostata, scambio, `/settimana`).
  - [x] Fase B scritta: azioni condivise `App\Actions\*`, tabella `telegram_conversations`, `/nuova`, `/sposta`, `/annulla`, `/modifica`, `/richieste`, pulsanti «Offri scambio» e «Proponi una sessione per questo giorno», `TelegramSessionCommandsTest`.
  - [x] Fase C scritta: `/assemblea`, `/evento`, notifiche personali con preferenza di canale, `/profilo` con pulsanti «Apri nel browser», `TelegramStaffCommandsTest`, README.
  - [x] Fasi B e C: prova con il bot reale (ogni comando, «Offri scambio», notifica privata con il worker attivo) e aggiornare `/setcommands` in BotFather.

- [x] **Fase 35: Versione negli URL delle icone** (modifica piccola, senza implementation plan)
  - [x] `App\Support\Icons::url()` usato da favicon e logo (header, login, registrazione).
  - [x] Versione anche negli URL di `site.webmanifest` (`ICON_VERSION` in `generate-icons.sh`, letta da `.env-overrides` nel `Dockerfile`).
  - [x] `NavigationTest` e README aggiornati.
  - [x] Eseguire `php artisan test` e ricostruire l'immagine in dev.
  - [x] Rilasciato; logo confermato a posto dall'utente (2026-12-05).
  - [x] **Sicurezza**: `deploy.sh` sul server ha ancora il token Telegram in chiaro, ed è stato di nuovo incollato in chat (2026-12-05). Rigenerarlo (`/revoke`) e leggerlo da un file non versionato.

- [x] **Fase 36: Segnalazioni / richieste** (`implementationPlan-V-segnalazioni.md`; versione `1.2.0`)
  - [x] Piano scritto (2026-12-18).
  - [x] Migrazione `reports` e `report_comments`, modelli `Report` e `ReportComment`.
  - [x] Gate `manage-reports`, `view-report`, `comment-report`.
  - [x] `ReportController` (elenco con filtri, nuova, dettaglio, messaggi, cambio stato) e rotte.
  - [x] Notifiche `ReportCreated` e `ReportActivity` (email/Telegram secondo preferenza).
  - [x] Viste `reports/*`, voce di menu «Segnalazioni» e link «Segnala un problema» nel footer.
  - [x] Test `ReportsTest` (14 test), README, versione. Suite completa: 312 test verdi (2026-12-18).
  - [ ] Eseguire `php artisan test` sulla propria macchina e provare nel browser (creare una segnalazione da Membro, rispondere da CD, controllare email/Telegram con il worker attivo).

- [x] **Fase 37: Tracciatore delle chiavi dell'associazione** (`implementationPlan-V-chiavi.md`; versione `1.3.0`)
  - [x] Piano scritto (2026-12-18).
  - [x] Migrazione `association_keys` e `association_key_logs`, modelli `AssociationKey` e `AssociationKeyLog`.
  - [x] Gate `manage-keys`, `delegate-key`, `return-key`.
  - [x] `AssociationKeyController` e rotte; protezione di `UserController` (niente declassamento/eliminazione dei proprietari di chiavi; chiavi in prestito restituite se il possessore viene eliminato).
  - [x] Notifica `KeyDelegated`.
  - [x] Viste `keys/index` e voce di menu «Chiavi».
  - [x] Test `AssociationKeysTest` (16 test), README, versione. Suite completa: 328 test verdi (2026-12-18).
  - [ ] Eseguire `php artisan test` sulla propria macchina, creare le chiavi reali da `/keys` (numero e proprietari decisi dal CD) e provare una delega e una restituzione.

- [x] **Fase 38: Visibilità delle segnalazioni per ruolo** (modifica piccola, senza implementation plan; versione `1.3.1`)
  - [x] Le segnalazioni tecniche (problema, funzione scomoda, nuova funzione) le vede e gestisce solo l'Admin; il CD vede solo le domande (e le proprie).
  - [x] Gate `handle-report`; `Report::canBeHandledBy()`, `scopeHandledBy()`, `handlers()`; avvisi solo a chi gestisce; nota nel modulo di nuova segnalazione.
  - [x] Test aggiornati e nuovi in `ReportsTest`, README.
  - [ ] Decisione da confermare: «funzione scomoda» è trattata come tecnica (solo Admin) insieme a problema e nuova funzione.

- [x] **Fase 39: Pulsanti delle nuove pagine nel bot** (modifica piccola, senza implementation plan; versione `1.3.2`)
  - [x] `/profilo` mostra anche «Segnalazioni» e «Chiavi dell'associazione» (per tutti gli utenti collegati).
  - [x] `TelegramStaffCommandsTest` e README aggiornati.
  - [ ] Verificare con l'utente se mancano pulsanti anche altrove (menu del sito, altre pagine).

- [x] **Fase 40: «Copia per Claude» sulle segnalazioni tecniche** (modifica piccola, senza implementation plan, direttamente su `main`; versione `1.3.3`)
  - [x] `Report::toDevBrief()`, Gate `copy-report-brief` (solo Admin, solo tipi tecnici), pulsante e script di copia in `reports/show`.
  - [x] Test in `ReportsTest`, README.
  - [ ] Provare il pulsante nel browser (clipboard) e dire se il formato del testo va bene.

- [x] **Fase 41: Mazzi di chiavi al posto delle chiavi singole** (`implementationPlan-V-mazziDiChiavi.md`; versione `1.4.0`)
  - [x] Migrazione di rinomina `association_keys*` → `key_bunches` / `key_bunch_logs`; codice, rotte (`/key-bunches`), Gate e viste rinominati.
  - [x] Aggiunta dei mazzi con «quanti» + proprietario, nomi automatici «Mazzo N»; testi in italiano aggiornati.
  - [x] `KeyBunchesTest`, README. Suite completa: 333 test verdi (2026-12-19).
  - [ ] Dopo il deploy: controllare che i mazzi/chiavi già inseriti siano ancora visibili e creare i mazzi reali (numero e proprietari decisi dal CD).

- [x] **Fase 42: Logo Hexmire** (`implementationPlan-V-logoHexmire.md`)
  - [x] Cornice + simbolo composti nella build, favicon piccole col solo simbolo, logo dell'header a 48 px.
  - [ ] Versione alzata con `bash/all.sh` nella PR; verificare le icone dopo il deploy.
- [x] Icona della scheda con il logo completo (cornice Hexmire + simbolo)

- [x] **Fase 43: immagine costruita su GitHub** (`implementationPlan-V-buildSuGithub.md`)
  - [x] Workflow build+deploy su ghcr.io, hook `deploy/post-deploy.sh`, push di soli `.md` senza deploy.
  - [ ] Sul server: seguire «Da fare sulla VM» del piano e verificare il primo deploy.

## Test e notifiche
- [x] Test prima della build e notifiche Telegram di test e build
- [ ] Aggiungere i secret `TELEGRAM_BOT_TOKEN` e `TELEGRAM_CHAT_ID` e aggiornare `deploy-image.sh` sul server
- [x] `bash/all.sh` segue il workflow dopo il push e ne mostra i log (`bash/watch-run.sh`)
- [x] Modifiche a soli script, workflow o versione: test senza deploy (`.github/needs-deploy.sh`)
