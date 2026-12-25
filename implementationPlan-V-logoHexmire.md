# Piano: logo Hexmire

## In breve
Il logo del sito diventa la cornice Hexmire (servita da mandich.dev) con dentro il simbolo del sito (`public/icon.svg`).

## Passi
1. Stage `icon-builder`: scarica la cornice e la compone col simbolo.
2. `generate-icons.sh`: favicon piccole col solo simbolo, sfondo apple-touch nero.
3. Header: logo da 40 a 48 px.
4. README e `todo.md`.

## Verifica da fare dopo il merge
1. Build dell'immagine: nel log deve comparire "Cornice scaricata" (o l'avviso della copia di riserva).
2. Controllare header, scheda del browser e icona aggiunta alla schermata Home.
