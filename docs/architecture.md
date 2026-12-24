# Architecture de germ

Décisions prises pour la première version (V1 : sono, projection et vidéo du
culte du samedi matin).

## Pile technique

- **Symfony 7.4** (LTS), PHP 8.2 ou plus ; PHP 8.3 en développement et en test.
- **Twig** pour l'interface, avec la feuille de style du design system germ
  (`public/css/germ.css`, générée depuis ses jetons). Pas de framework JavaScript.
- **MySQL 8.0** via Doctrine : la base fournie avec l'hébergement OVH (version
  à confirmer dans l'espace client), et un conteneur de même version en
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
| Statuts (confirmé, sans réponse, remplacé) | MySQL | n'existent pas dans le Sheet |
| Disponibilités, historique de service | MySQL | |
| Numéros WhatsApp, accords des personnes | MySQL | données personnelles, hors du Sheet |
| Journal des messages et des remplacements | MySQL | traçabilité |

## Synchronisation avec Google Sheets

- **Un fichier par trimestre**, dans un dossier Drive. Au moment de proposer le
  trimestre suivant, l'application crée le nouveau fichier en copiant le dernier.
- **Seuls les responsables modifient le Sheet.**
- **Accès** : l'application se connecte avec le compte Google du propriétaire du
  dossier (autorisation donnée une fois, jeton de renouvellement gardé sur le
  serveur). Un compte de service n'a probablement pas d'espace Drive à lui et ne
  pourrait pas créer les fichiers trimestriels dans un Drive personnel : à
  confirmer lors de la mise en place.
- **Repérage** : lignes par leur libellé (« SONORISATION »), colonnes par leur
  date, jamais par leur position. En V1, l'application n'écrit que dans les
  lignes Sono et Diaporama / vidéo.
- **Sheet → application** : l'application garde une copie de chaque cellule à
  la dernière synchronisation. Une cellule différente = une modification d'un
  responsable, enregistrée comme telle (la nouvelle personne reçoit la demande,
  l'ancienne est prévenue). Un nom inconnu déclenche une alerte, jamais une
  création automatique.
- **Application → Sheet** : l'agent n'écrit une cellule que si elle est encore
  identique à la copie. Sinon, la modification humaine l'emporte et le
  responsable est prévenu.
- **Déclenchement** : l'hébergement mutualisé ne lance une tâche planifiée
  qu'une fois par heure. Google prévient donc l'application d'un changement
  (notifications de l'API Drive vers `/webhook/drive`) ; la tâche horaire
  renouvelle l'abonnement et fait une relecture de sécurité ; l'agent relit
  toujours le Sheet avant d'agir.

## Hébergement de test : OVH Perso

- `https://germ.beauvivre.fr`, multisite pointant vers le dossier `germ/public`.
- PHP choisi par `.ovhconfig`. HTTPS forcé par `public/.htaccess`.
- **Pas de SSH** : déploiement par FTP depuis GitHub Actions, dépendances
  préparées par la CI. Chaque version a son propre dossier de cache
  (`REVISION`, voir `src/Kernel.php`), puisqu'on ne peut pas vider le cache.
- **Pas de processus permanent** : tout se fait pendant les requêtes (webhooks
  WhatsApp et Drive) ou dans la tâche horaire.
- **À faire** : lancer les migrations Doctrine sans SSH (point d'entrée protégé
  appelé par la CI après l'envoi, ou tâche horaire).
- La version de test est protégée par un compte. Données inventées, ou vraies
  personnes de l'équipe technique seulement avec leur accord.
