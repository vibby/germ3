# germ

Outil de planning pour une église : proposer qui sert à chaque culte,
faire valider par le responsable d'équipe, prévenir les personnes par
WhatsApp et réorganiser quand quelqu'un se désiste. Le planning reste dans
un Google Sheet, synchronisé dans les deux sens.

La première version couvre l'équipe technique du culte du samedi matin :
sonorisation, projection (diaporama) et vidéo.

Les choix techniques et leurs raisons sont dans
[docs/architecture.md](docs/architecture.md).

## Données personnelles

Ce dépôt est **public**. Les plannings réels contiennent des noms, des
numéros de téléphone et, par nature, une appartenance religieuse : une donnée
sensible au sens du RGPD. Ils ne doivent jamais être commités, pas plus que les
exports de la base ni les clés Google ou WhatsApp. Le fichier `.gitignore` les
exclut ; les tests n'utilisent que des prénoms inventés.

## Développement avec Docker

```bash
docker compose up --build
```

L'application répond sur http://localhost:8000, avec le compte `admin` et le
mot de passe `germ` (développement seulement). Le code est monté dans le
conteneur : une modification se voit au rechargement de la page. Au
démarrage, le conteneur installe les dépendances si besoin et met la base à
jour. La base MySQL 8.0 tourne dans un second conteneur ; ses données sont
gardées dans un volume Docker. Elle est aussi accessible depuis votre poste
sur le port 3307 (utilisateur `germ`, mot de passe `germ`).

Sous Linux, si votre identifiant n'est pas 1000 :

```bash
UID=$(id -u) GID=$(id -g) docker compose up --build
```

Commandes utiles, dans le conteneur :

```bash
docker compose exec app php bin/console
```

```bash
docker compose exec app php bin/phpunit
```

## Développement sans Docker

PHP 8.2 ou plus avec `pdo_mysql` et `intl`, Composer, et un MySQL 8.0 local
dont l'adresse va dans `.env.local` (`DATABASE_URL`) :

```bash
composer install
```

```bash
php -S localhost:8000 -t public
```

## Hébergement de test (OVH Perso)

Une fois, dans l'espace client OVH :

1. **Multisite** : ajouter `germ.beauvivre.fr`, dossier racine `germ/public`,
   avec le certificat SSL.
2. **FTP** : noter le serveur, l'identifiant et le mot de passe.
3. **Base de données** : noter l'adresse du serveur MySQL, le nom de la base,
   l'utilisateur et le mot de passe, ainsi que la version de MySQL.

Une fois, dans les réglages du dépôt GitHub (Settings › Secrets and variables
› Actions) :

- variables : `FTP_SERVER` (par exemple `ftp.clusterXXX.hosting.ovh.net`),
  et si besoin `FTP_DIR` (par défaut `/germ/`) et `FTP_PROTOCOL` (par défaut
  `ftps`) ;
- secrets : `FTP_USERNAME`, `FTP_PASSWORD`, `APP_SECRET` (une longue chaîne
  aléatoire), `GERM_ADMIN_PASSWORD_HASH` (calculé avec
  `php bin/console security:hash-password`) et `DATABASE_URL`, de la forme
  `mysql://UTILISATEUR:MOT_DE_PASSE@SERVEUR:3306/BASE?serverVersion=8.0.32&charset=utf8mb4`
  (un caractère spécial du mot de passe s'écrit encodé, par exemple `%40`
  pour `@`).

Ensuite, chaque push sur `main` lance les tests puis, s'ils passent, envoie
l'application par FTP. Tant que `FTP_SERVER` n'est pas défini, le
déploiement est simplement ignoré.

## Tests

```bash
php bin/phpunit
```

## Import d'un planning XLSX

`outils/import-python/` contient un premier outil, en Python, qui lit le
planning trimestriel exporté en XLSX (un samedi par colonne, un rôle par
ligne) et en tire les affectations et l'historique de chaque personne. Sa
logique de découpage des cellules servira à lire le Google Sheet.

```bash
cd outils/import-python
```

```bash
python3 -m germ.import_planning ~/Téléchargements/PLANNING.xlsx --resume
```

Il sait traiter les noms séparés par un retour à la ligne, par « / » ou par
un espace, les initiales (« Lucas T. »), les valeurs qui ne sont pas des
personnes (« Pasteur », « Santé »), les programmes particuliers (sainte cène,
retraite) et signale les noms très proches. Options : `--sortie`,
`--alias`, `--tous-les-roles`. Tests : `python3 -m unittest`.
