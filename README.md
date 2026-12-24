# germ

Outil de planning pour une église : proposer qui sert à chaque culte,
faire valider par le responsable d'équipe, prévenir les personnes par
WhatsApp et réorganiser quand quelqu'un se désiste.

## Première version

Elle couvre uniquement l'équipe technique du culte du samedi matin :

- sonorisation ;
- projection (diaporama) et vidéo.

Les autres équipes (diaconat, musique, liturgie…) viendront ensuite.

## Données personnelles

Ce dépôt est **public**. Les plannings réels contiennent des noms, des
numéros de téléphone et, par nature, une appartenance religieuse : une donnée
sensible au sens du RGPD. Ils ne doivent jamais être commités. Le fichier
`.gitignore` exclut les classeurs, les exports JSON et les fichiers d'alias ;
les tests n'utilisent que des prénoms inventés.

## Import du planning existant

`germ/import_planning.py` lit le planning trimestriel tenu à la main
(un samedi par colonne, un rôle par ligne) et en tire les affectations et
l'historique de chaque personne : nombre de samedis servis, dernier samedi,
rôles tenus. C'est la base de la règle « priorité à qui a le moins servi ».

Il n'utilise que la bibliothèque standard de Python (3.9 ou plus).

```bash
python3 -m germ.import_planning ~/Téléchargements/PLANNING.xlsx --resume
```

Options :

- `--sortie planning.json` écrit toutes les données en JSON ;
- `--alias alias.json` fusionne des variantes d'orthographe, par exemple
  `{"Raphael": "Raphaël"}` ;
- `--tous-les-roles` lit aussi les rôles hors première version.

Ce que l'import sait traiter :

- noms séparés par un retour à la ligne, par « / », ou par un simple espace
  quand la cellule contient moins de noms que de places ;
- initiales gardées avec le prénom (« Lucas T. ») ;
- valeurs qui ne sont pas des personnes (« Pasteur », « Santé ») ;
- programmes particuliers repérés dans la colonne : sainte cène, retraite ;
- lignes des autres lieux de culte ignorées ;
- alertes sur les noms proches (une lettre d'écart, même prénom avec
  initiale différente), à confirmer puis à fusionner avec `--alias`.

## Tests

```bash
python3 -m unittest
```
