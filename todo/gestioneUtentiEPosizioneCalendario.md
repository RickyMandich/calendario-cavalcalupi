# Gestione utenti e posizione del calendario

Piano: `implementationPlan-V-gestioneUtentiEPosizioneCalendario.md`

## Codice
- [x] Nuovo utente con invito (migrazione `users.invited_at`, broker `invites`)
- [x] Modifica nome/email, reimposta password, nuovo link ICS, scollega Telegram
- [x] Annulla verifica con nuova mail (ruolo e gruppi restano)
- [x] Modalità e giorno del calendario nell'indirizzo; resize mobile; conteggio dell'ultimo giorno
- [x] «Password dimenticata?» nella pagina di accesso
- [x] Test (`AdminUserActionsTest`, `UserManagementActionsTest`) e README

## Da verificare (il codice è stato scritto ma non ancora eseguito)
- [ ] `test.cmd` verde
- [ ] `npm run build` / build Docker e `php artisan migrate` in dev
- [ ] Nel browser: invito e reimpostazione password con una mail reale
- [ ] Nel browser: refresh in Mese e Settimana su un giorno lontano, anche da telefono
