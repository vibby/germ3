# Architecture de germ

Décisions prises pour la première version (V1 : sono, projection et vidéo du
culte du samedi matin).

## Pile technique

- **Symfony 7.4** (LTS), PHP 8.2 ou plus ; PHP 8.3 en développement et en test.
- **Twig** pour l'interface, avec le design system ALPS de l'Église adventiste
  (github.com/adventistchurch/alps, thème denim) chargé depuis son CDN
  (`alps.adventistcdn.org/wordpress/themes/alps/main.css` et
  `head-script.min.js`) : les pages utilisent ses classes (`o-button`,
  `u-spacing`, `u-font--…`, `l-container`…) et `public/css/germ.css` ne garde
  que ce qu'ALPS n'a pas (marque germ, pastilles du planning, conversation
  WhatsApp, tableaux, rangées). `public/css/polices.css` pour Noto Sans et Noto Serif, servies depuis
  `public/fonts/` (licence OFL) sans appel à Google Fonts. Le symbole adventiste
  est dans `templates/presentation/_symbole.svg.twig`. Pas de framework JavaScript.
- **MySQL 8.4** via Doctrine : la base fournie avec l'hébergement OVH, et un
  conteneur de même version en
  développement et dans la CI. Une base plutôt qu'un fichier JSON parce que
  plusieurs écritures peuvent arriver en même temps (réponse WhatsApp, agent,
  responsable) et que la règle de répartition s'écrit en une requête. MySQL
  plutôt que SQLite parce que SQLite déconseille les systèmes de fichiers
  réseau, probables sur un hébergement mutualisé, et que la base OVH est
  sauvegardée par l'hébergeur.

## Données : qui détient quoi

| Donnée | Où | Pourquoi |
| --- | --- | --- |
| Qui est placé sur quelle place, quel samedi | **Google Sheet** du trimestre | les responsables le modifient comme aujourd'hui |
| Personnes, rôles et qui peut tenir quel rôle | MySQL | pages Personnes et Rôles |
| Statuts (confirmé, sans réponse, remplacé) | MySQL | n'existent pas dans le Sheet |
| Disponibilités, historique de service | MySQL | |
| Numéros WhatsApp, accords des personnes | MySQL | données personnelles, hors du Sheet |
| Journal des messages et des remplacements | MySQL | traçabilité |

## Synchronisation avec Google Sheets

- **Un fichier par trimestre**, dans un dossier Drive. Au moment de proposer le
  trimestre suivant, l'application crée le nouveau fichier en copiant le dernier.
- **Seuls les responsables modifient le Sheet.**
- **Accès** : OAuth avec le compte Google du propriétaire des fichiers
  (autorisation donnée une fois depuis la page Paramètres, jeton de
  renouvellement gardé en base, jeton d'accès en cache 50 minutes). Un compte
  de service n'a probablement pas d'espace Drive à lui et ne pourrait pas
  créer les fichiers trimestriels dans un Drive personnel. Portée demandée :
  `spreadsheets` ; la portée `drive` ne serait utile que pour ranger et
  partager automatiquement les fichiers trimestriels.
- **Code** : `src/Planning/Grille/` lit la grille (repris de l'import Python),
  `src/Planning/Synchronisation/Synchroniseur.php` fait la synchronisation,
  `src/Google/` parle à l'API, `src/Planning/Trimestre/` prépare le Sheet du
  trimestre suivant (création d'un fichier et copie de la feuille avec la
  seule API Sheets ; sans la portée `drive`, il ne peut ni le ranger dans un
  dossier ni le partager). Les tests utilisent un faux Sheet en mémoire
  (`tests/Support/FauxSheets.php`).
- **Noms** : comparés sans tenir compte des accents (« Célestin » =
  « Celestin »), comme MySQL. Une variante rencontrée est gardée comme alias.
- **Repérage** : lignes par leur libellé (« SONORISATION »), colonnes par leur
  date, jamais par leur position. L'application ne lit et n'écrit que les
  lignes des rôles définis dans la page Rôles (au départ, Sono et Diaporama /
  vidéo).
- **Sheet → application** : l'application garde une copie de chaque cellule à
  la dernière synchronisation. Une cellule différente = une modification d'un
  responsable, enregistrée comme telle (la nouvelle personne reçoit la demande,
  l'ancienne est prévenue). Un nom inconnu est signalé, jamais créé
  automatiquement : le responsable crée la personne ou l'associe à une autre.
- **Application → Sheet** : l'agent n'écrit une cellule que si elle est encore
  identique à la copie. Sinon, la modification humaine l'emporte et le
  responsable est prévenu.
- **Déclenchement** : aujourd'hui, la tâche horaire, le bouton
  « Synchroniser », et une relecture avant chaque écriture de l'agent.
  L'hébergement mutualisé ne lance une tâche planifiée qu'une fois par heure ;
  **à faire** : notifications de l'API Drive vers `/webhook/drive` pour réagir
  tout de suite à une modification, la tâche horaire renouvelant l'abonnement.

## Webhook WhatsApp

- `GET /webhook/whatsapp` répond au défi de Meta si le jeton de vérification est
  le bon ; `POST` reçoit messages et états de remise.
- Adresse sans compte : chaque `POST` doit porter `X-Hub-Signature-256`, calculé
  sur le corps brut avec la clé secrète de l'application Meta. Sinon, 403.
- Meta peut répéter ou mélanger les notifications : un message est unique par
  identifiant, et un état ne revient jamais en arrière.
- **Réponses** (`src/Whatsapp/Reponses.php`) : boutons du rappel et quelques
  réponses courtes exactes, rien d'autre. Le rappel cité donne la personne et le
  samedi ; sans lui, il faut un seul samedi à venir rappelé et un numéro non
  partagé. La réponse écrite en dernier l'emporte. Elle change le statut en
  base, jamais le Sheet ; un désistement crée une alerte.
- **À faire** : proposer un remplaçant après un désistement.

## Texte du rappel

- `/parametres/whatsapp/modele` lit le modèle chez Meta, le crée ou le modifie.
  Meta fait foi ; la base garde le dernier texte lu ou soumis, pour l'aperçu et
  l'historique des rappels.
- Les variables `{{1}}` à `{{3}}` et les deux boutons sont fixes : l'envoi et la
  compréhension des réponses en dépendent.

## Hébergement de test : OVH Perso

- `https://germ.beauvivre.fr`, multisite pointant vers le dossier `germ/public`.
- PHP choisi par `.ovhconfig`. HTTPS forcé par `public/.htaccess`.
- **Pas de SSH** : déploiement par FTP depuis GitHub Actions, dépendances
  préparées par la CI. Chaque version a son propre dossier de cache
  (`REVISION`, voir `src/Kernel.php`), puisqu'on ne peut pas vider le cache.
- **Pas de processus permanent** : tout se fait pendant les requêtes (webhooks
  WhatsApp et Drive) ou dans la tâche horaire.
- **Migrations sans SSH** : après l'envoi FTP, la CI appelle
  `POST /_deploiement/migrations` avec l'en-tête `X-Deploiement-Jeton`. Sans
  jeton valide (32 caractères ou plus), l'adresse répond 404.
- **Tâche horaire** : `bin/cron.php` lance `germ:synchroniser`, qui efface aussi
  les messages WhatsApp de plus d'un an.
- La version de test est protégée par un compte. Données inventées, ou vraies
  personnes de l'équipe technique seulement avec leur accord.
