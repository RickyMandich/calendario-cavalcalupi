# Implementation plan - Mazzi di chiavi (al posto delle chiavi singole)

## Perché
La prima versione (`implementationPlan-V-chiavi.md`) gestiva le chiavi una per una, con un nome a testa. All'associazione servono invece i **mazzi di chiavi della sede**, che sono **tutti uguali**: non ha senso dare un nome diverso a ciascuno né distinguere le chiavi dentro un mazzo.

## Cosa cambia (in parole semplici)
- Si gestiscono **mazzi**: ognuno ha un proprietario del CD e un possessore, con prestito, restituzione e storico, come prima.
- Il CD **aggiunge i mazzi indicando solo quanti** (da 1 a 20) e il proprietario: i nomi sono automatici, «Mazzo 1», «Mazzo 2»… sempre dal numero più alto già usato più uno. Il nome si può cambiare dopo, se serve.
- Tutti i testi parlano di «mazzo» (menu: «Mazzi di chiavi»).
- Il resto delle regole non cambia (proprietario solo CD/Admin, delega a utente registrato o persona esterna con motivo, avviso al nuovo possessore, nessun declassamento/eliminazione di un proprietario di mazzi).

## Passi
1. Migrazione `2026_12_19_100000_rename_association_keys_to_key_bunches.php`: `association_keys` → `key_bunches`, `association_key_logs` → `key_bunch_logs`, colonna `association_key_id` → `key_bunch_id` (i dati già inseriti restano, reversibile).
2. Rinomina del codice: `KeyBunch`, `KeyBunchLog`, `KeyBunchController`, `KeyBunchDelegated`, viste in `resources/views/key-bunches/`, rotte `/key-bunches` (`key-bunches.*`, parametro `{bunch}`), Gate `manage-key-bunches`, `delegate-key-bunch`, `return-key-bunch`, relazioni `User::ownedKeyBunches()` e `heldKeyBunches()`.
3. `KeyBunchController::store`: campi `count` (1-20, default 1), `owner_id`, `notes`; crea i mazzi in transazione con `KeyBunch::nextNumber()` e una riga di storico ciascuno.
4. Moduli e testi in italiano aggiornati (pulsante `/profilo` del bot: «Mazzi di chiavi»).
5. Test: `KeyBunchesTest` (aggiunta multipla e numerazione, limiti, permessi, ecc.), README, `todo.md`, versione `1.4.0`.
