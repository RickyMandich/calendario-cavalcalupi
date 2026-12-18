# Implementation plan - Tracciatore delle chiavi dell'associazione

## Obiettivo

Sapere in ogni momento **chi ha le chiavi** dell'associazione.

- Ogni chiave ha un **proprietario**, che deve far parte del CD.
- Ha anche un **possessore**, che può essere **chiunque**. Di default il possessore è il proprietario.
- Il proprietario può **delegare temporaneamente** la chiave a qualcun altro (se la presta per un motivo) e poi segnarla come **restituita**.
- **Quante chiavi esistono e di chi sono lo decide il CD.**

## Analisi in parole semplici

È un piccolo registro: una riga per chiave, con scritto di chi è e chi ce l'ha adesso, più uno storico dei passaggi così si capisce a posteriori chi l'ha avuta e quando.

Ci sono già tutti i pezzi:

- **«Parte del CD»** = ruolo `CD` o `ADMIN` (`User::isStaff()`, stessi poteri su tutto il sito). Uso questo.
- **Gate** per i permessi in `AppServiceProvider`, **viste** con `.panel`/`.badge`, **notifica personale** per email/Telegram (`TelegramLink::channelsFor()`).
- **Eliminazione/declassamento utenti** in `UserController`: va protetto, perché una chiave non può restare senza un proprietario del CD.

## Decisioni prese (da confermare se non vanno bene)

| Tema | Decisione |
|---|---|
| Chi vede l'elenco | Ogni utente **loggato** vede chi ha le chiavi (serve a trovarle). Gli ospiti no. |
| Chi gestisce le chiavi | CD e Admin: creano e eliminano le chiavi, ne cambiano nome, note e proprietario. Così il numero di chiavi lo decide il CD. |
| Proprietario | Un utente con ruolo `CD` o `ADMIN` (validato alla creazione e al cambio). Non si può togliere il ruolo né eliminare un utente che possiede chiavi: prima vanno riassegnate (messaggio chiaro). |
| Possessore | Di default il proprietario (nessuna delega). Delegando si sceglie **un utente registrato** oppure si scrive il **nome di una persona esterna** (testo libero), più motivo e, facoltativamente, data di restituzione prevista. |
| Chi può delegare | Il **proprietario** della chiave e lo staff. |
| Chi può segnare «restituita» | Proprietario, possessore attuale (se utente registrato) e staff. La chiave torna al proprietario. |
| Storico | Ogni evento (creata, delegata, restituita, cambio proprietario, modifica) è scritto in `association_key_logs` con chi l'ha fatto; i nomi sono copiati come testo, così lo storico resta leggibile anche se un utente viene eliminato. |
| Delega scaduta | Se la data di restituzione prevista è passata, la chiave è evidenziata come «in ritardo» nell'elenco. Nessun promemoria automatico in questa versione. |
| Avvisi | Quando si delega a un utente registrato, lui riceve una notifica (canale = sua preferenza). Nessun altro avviso per ora. |
| Fuori ambito | Nessun comando Telegram `/chiavi`, nessun promemoria automatico, niente foto/numero seriale delle chiavi (c'è il campo note). |

## Passi

### 1. Migrazione
`database/migrations/2026_12_18_200000_create_association_keys_tables.php`
- `association_keys`: `id`, `name` (unique), `notes` (nullable), `owner_id` (FK `users`, `restrictOnDelete`), `holder_id` (FK `users`, `nullOnDelete`, nullable), `holder_name` (nullable: persona esterna), `delegation_reason` (nullable), `delegated_at` (nullable), `expected_return_on` (date, nullable), timestamps. Possessore = proprietario quando `holder_id` e `holder_name` sono entrambi nulli.
- `association_key_logs`: `id`, `association_key_id` (FK, `cascadeOnDelete`), `actor_id` (FK `users`, `nullOnDelete`, nullable), `action` (`created`, `updated`, `owner_changed`, `delegated`, `returned`), `from_label`, `to_label` (testo, nullable), `note` (nullable), timestamps.

### 2. Modelli
- `App\Models\AssociationKey`: relazioni `owner()`, `holder()`, `logs()`; `isDelegated()`, `holderLabel()`, `isOverdue()`, `delegateTo(...)`, `markReturned(...)`, che scrivono anche il log dentro una transazione.
- `App\Models\AssociationKeyLog`.
- `User::ownedKeys()` e `User::heldKeys()`.

### 3. Autorizzazioni (`AppServiceProvider`)
- `manage-keys`: staff.
- `delegate-key` (`User`, `AssociationKey`): staff oppure proprietario.
- `return-key` (`User`, `AssociationKey`): staff, proprietario o possessore attuale.

### 4. Controller e rotte
`App\Http\Controllers\AssociationKeyController`, nel gruppo `auth`:

| Metodo | URL | Nome | Chi |
|---|---|---|---|
| GET | `/keys` | `keys.index` | utenti loggati |
| POST | `/keys` | `keys.store` | `manage-keys` |
| PUT | `/keys/{key}` | `keys.update` | `manage-keys` (nome, note, proprietario) |
| DELETE | `/keys/{key}` | `keys.destroy` | `manage-keys` |
| POST | `/keys/{key}/delegate` | `keys.delegate` | `delegate-key` |
| POST | `/keys/{key}/return` | `keys.return` | `return-key` |

- Validazione: proprietario con ruolo CD/Admin; delega o a `holder_id` (utente esistente, diverso dal proprietario) o a `holder_name`, mai entrambi; `expected_return_on` oggi o futura.
- `UserController::updateRole` e `destroy`: rifiutano se l'utente possiede chiavi (e il ruolo nuovo non è staff, o in caso di eliminazione), con messaggio «Riassegna prima le chiavi di questo utente».

### 5. Notifica
`App\Notifications\KeyDelegated` (al nuovo possessore registrato): nome della chiave, da chi, motivo, restituzione prevista. Stesso schema di `SessionMoved` (`channelsFor`, `toMail`, `toTelegram`, in coda).

### 6. Viste
- `keys/index.blade.php`: una scheda `.panel` per chiave con badge «Proprietario», «Possessore» (verde se è il proprietario, ambra se delegata, rosso se in ritardo), motivo e data prevista; azioni «Delega» e «Restituita» secondo i permessi; storico dentro `<details>`. Per lo staff: modulo «Nuova chiave», modifica e elimina con conferma.
- Voce di menu «🔑 Chiavi» (desktop e mobile) in `nav-links.blade.php`.

### 7. Test (Pest/PHPUnit)
`tests/Feature/AssociationKeysTest.php`:
- ospite al login; l'elenco mostra proprietario e possessore;
- solo staff crea/modifica/elimina; il proprietario deve essere CD/Admin (un Membro è rifiutato); nome unico;
- possessore di default = proprietario; il proprietario delega a un utente registrato e a una persona esterna; non entrambi; non a se stesso; un Membro che non è proprietario non può delegare;
- «restituita» da proprietario, possessore e staff, non da un terzo; la chiave torna al proprietario e i campi di delega si azzerano;
- storico: una riga per ogni azione, con nomi in chiaro anche dopo l'eliminazione dell'utente;
- ritardo: delega con data passata è «in ritardo»;
- `UserController`: niente declassamento né eliminazione di un proprietario di chiavi; un possessore eliminato fa tornare la chiave al proprietario (`holder_id` nullo);
- notifica `KeyDelegated` solo al possessore registrato (`Notification::fake()`).

### 8. Documentazione e chiusura
- README: sezione «Chiavi dell'associazione» (decisioni, mappa del codice, test), tabella dei Gate.
- `todo.md`: Fase 37 allineata.
- Versione: incremento `APP_VERSION_SECONDARY` in `.env-overrides`.
- Branch `feature/chiavi` → push → merge in `main` → push.
- A lavoro finito rinominare questo file in `implementationPlan-V-chiavi.md`.

## Da eseguire a mano dopo l'implementazione
- `php artisan migrate` (il deploy lo fa già) e `php artisan test` sulla propria macchina.
- Creare le chiavi reali da `/keys` (numero e proprietari decisi dal CD) e provare una delega e una restituzione.
