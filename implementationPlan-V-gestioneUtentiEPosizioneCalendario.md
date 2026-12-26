# Piano: gestione utenti (pulsanti mancanti) e posizione del calendario

Richiesta del 2026-12-26. Checklist operativa in `todo/gestioneUtentiEPosizioneCalendario.md`.

## 1. Pagina Utenti (Admin e CD)

| Pulsante | Comportamento |
|---|---|
| Modifica | Pagina dedicata con nome ed email. Se l'email cambia, la verifica riparte e viene inviata la mail al nuovo indirizzo. |
| Annulla verifica (casella "Confermato") | Vale per tutti tranne se stessi, chiede conferma e invia subito una nuova mail di verifica. Ruolo e gruppi restano (come nel cambio email dal profilo). |
| Reimposta password | Invia un link (valido 60 minuti) alla pagina per scegliere la nuova password. |
| Nuovo utente | Nome ed email: account Membro non confermato, invito via mail valido 7 giorni. "Reinvia mail" rimanda l'invito finché non è accettato. |
| Nuovo link ICS | Rigenera il token del feed dell'utente. |
| Scollega Telegram | Solo se collegato. |

Scegliere la password da un link ricevuto per email conferma anche l'indirizzo.

Scelte tecniche: broker password di Laravel (`password_reset_tokens` esiste già), secondo broker `invites` in `config/auth.php`, invito su URL firmato, nuova colonna `users.invited_at`.

Fuori ambito: gestione gruppi dalla pagina Utenti.

Aggiunta successiva (stessa data): "Password dimenticata?" nella pagina di accesso.

## 2. Calendario

- `/calendar?mode=mese|settimana&date=AAAA-MM-GG`, aggiornato con `history.replaceState`. L'Agenda è il default e non viene scritta; la data non viene scritta se il periodo mostrato contiene oggi.
- I link filtro e Calendario/Elenco conservano `mode` e `date`. Il menu resta invariato.
- Il ritorno forzato all'Agenda avviene solo passando da schermo largo a stretto.
- Il conteggio dei posti usa date locali (oggi salta l'ultimo giorno visibile).
