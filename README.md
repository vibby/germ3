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

L'application répond sur http://localhost:8000. Au premier démarrage, la base
vide reçoit des **données de démonstration** (prénoms inventés, adresses à
Nantes, deux départements, le trimestre d'ici un mois rempli, sans Google
Sheet) avec deux comptes, mot de passe `password` :

- `admin@example.com`, super admin ;
- `claire@example.org`, responsable du département « Son et vidéo ».

Le compte de secours `admin` / `germ` marche aussi (développement seulement).
Pour recharger la démo dans une base vidée : `docker compose exec app php
bin/console germ:demo`. La commande n'existe qu'en dev (`src/Command/DemoCommand.php`) :
elle n'est pas déclarée en production. Le code est monté dans le
conteneur : une modification se voit au rechargement de la page. Au
démarrage, le conteneur installe les dépendances (la première fois, et après
chaque changement de `composer.lock`) et met la base à jour. La base MySQL 8.4
tourne dans un second conteneur ; ses données sont gardées dans un volume
Docker. Elle est aussi accessible depuis votre poste sur le port 3307
(utilisateur `germ`, mot de passe `germ`), et dans phpMyAdmin sur
http://localhost:8080 (déjà connecté, `compose.override.yaml`).

Si le conteneur `app` s'arrête au démarrage sur une classe introuvable,
réinstallez les dépendances dans un conteneur à part :

```bash
docker compose run --rm app composer install
```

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

PHP 8.2 ou plus avec `pdo_mysql` et `intl`, Composer, et un MySQL 8.4 local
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

Une fois, dans l'environnement GitHub `beauvivre` du dépôt (Settings ›
Environments › beauvivre ; le job de déploiement le nomme) :

- variables : `FTP_SERVER` (par exemple `ftp.clusterXXX.hosting.ovh.net`),
  et si besoin `FTP_DIR` (par défaut `/germ/`) et `FTP_PROTOCOL` (par défaut
  `ftp` : OVH Perso refuse le FTPS) ;
- secrets :
  - `FTP_USERNAME`, `FTP_PASSWORD` ;
  - `APP_SECRET` : une longue chaîne aléatoire ;
  - `GERM_ADMIN_PASSWORD_HASH` : calculé avec `php bin/console security:hash-password` ;
  - `DATABASE_URL`, de la forme
    `mysql://UTILISATEUR:MOT_DE_PASSE@SERVEUR:3306/BASE?serverVersion=8.4.0&charset=utf8mb4`.
    Attention, l'écran Bases de données d'OVH est trompeur : le serveur est
    la valeur de la colonne « Nom de la base » (`UTILISATEUR.mysql.db`), la
    base porte le nom de l'utilisateur, et « Adresse du serveur »
    (`mysql3xx.eu0xx`) ne sert pas à la connexion. Un caractère spécial du mot de passe s'écrit encodé, par exemple `%40` pour `@` ;
  - facultatif : `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, qui se saisissent
    plutôt dans l'application (voir plus bas) ;
  - `DEPLOIEMENT_JETON` : une chaîne aléatoire d'au moins 32 caractères, par
    exemple obtenue avec `openssl rand -hex 32`.

Ensuite, chaque push sur `main` lance les tests puis, s'ils passent, envoie
l'application par FTP et passe les migrations de la base (la CI appelle
`/_deploiement/migrations` avec le jeton). Tant que la configuration est
incomplète, l'étape « Vérification de la configuration » du déploiement
échoue en indiquant ce qui manque. Pour relancer un déploiement sans
commit : onglet **Actions › Tests et déploiement › Run workflow**.

Enfin, dans l'espace client OVH, **Tâches planifiées - Cron** : ajouter
`germ/bin/cron.php`, langage PHP 8.3, toutes les heures. Elle relit les
Google Sheets des trimestres en cours. Le résultat du dernier passage est
affiché dans **Paramètres › Tâche horaire**. OVH désactive une tâche après 10
échecs d'affilée : une erreur de synchronisation y est notée sans faire
échouer la tâche. Après une désactivation, réactivez-la dans l'onglet Cron.

## Connexion à Google Sheets

L'application lit et modifie les Google Sheets du planning avec le compte
Google de leur propriétaire. Une fois, sur https://console.cloud.google.com :

1. Créer un projet, par exemple « germ ».
2. **API et services › Bibliothèque** : activer **Google Sheets API** et
   **Google Picker API**.
3. **Écran de consentement OAuth** : type « Externe », nom « germ », votre
   adresse. Puis **publier l'application** (statut « En production ») : en
   statut « Test », Google invalide l'autorisation au bout de 7 jours. Google
   affichera un avertissement « application non validée » à la connexion :
   c'est normal pour une application que vous êtes seul à autoriser.
4. **Identifiants › Créer › ID client OAuth**, type « Application Web », avec
   ces URI de redirection autorisés :
   - `https://germ.beauvivre.fr/google/retour`
   - `http://localhost:8000/google/retour`
5. Dans l'application, page **Paramètres**, rubrique « Identifiants de
   l'application Google » : coller l'ID client et le code secret. Le secret
   est chiffré en base avec une clé tirée d'`APP_SECRET` (si `APP_SECRET`
   change, il faut le ressaisir) et n'est jamais réaffiché. Changer d'ID
   client déconnecte le compte Google.

   À défaut, l'application prend `GOOGLE_CLIENT_ID` et `GOOGLE_CLIENT_SECRET`
   de la configuration du serveur (facultatif).
6. **Identifiants › Créer › Clé API**, limitée à Google Picker API et, côté
   sites web, à `https://germ.beauvivre.fr/*` (et `http://localhost:8000/*`).
   La coller dans le champ « Clé API » des mêmes identifiants. Elle n'est pas
   secrète : le navigateur la reçoit pour ouvrir le sélecteur.

Ensuite, page **Trimestres** : **Connecter le compte Google**, puis **Choisir
dans Google Drive** le Sheet du trimestre et le relier. Le Sheet ne
crée jamais de personne : il ne place que celles que germ connaît déjà. Un nom
inconnu est signalé dans « À vérifier », où l'on peut créer la personne,
associer ce nom à une personne existante, ou l'écarter (une note, un horaire).

### Remplir le planning

Sur la page Planning d'un trimestre, **Proposer un remplissage** cherche qui
mettre aux places libres des samedis à venir, pour tous les postes de la page
Postes. Chacun n'est proposé que pour ses rôles, dans son lieu, une seule fois par jour, en
évitant les samedis rapprochés et en partageant les services, trimestre
précédent compris. Les samedis de retraite sont laissés vides.

La proposition est modifiable et rien n'est écrit avant la validation. Les noms
déjà présents dans le Sheet ne sont jamais remplacés. Les absences ne sont pas
encore gérées : il faut les corriger dans l'aperçu.

### Rappels WhatsApp

L'application envoie les rappels avec l'API WhatsApp Cloud de Meta. Une fois,
sur https://developers.facebook.com :

1. Créer une application de type « Business » et y ajouter **WhatsApp**.
2. Ajouter un numéro de téléphone dédié à l'envoi, avec le nom affiché
   de l'église, **Eglise Adventiste du Septième Jour de Nantes** (Meta le valide : dans WhatsApp Manager ›
   Numéros de téléphone › Profil › Nom affiché › Modifier), et un moyen de paiement : Meta facture
   chaque message. Dans les messages, l'assistant se présente sous le petit nom
   **Onésime** et dit qu'il est un assistant, pour qu'on ne le prenne pas pour
   un membre de l'église.
3. Dans les paramètres de l'entreprise, créer un **utilisateur système** qui a
   accès à l'application, au compte WhatsApp **et au compte de messagerie**, et
   générer un jeton permanent avec les autorisations
   `whatsapp_business_messaging` et `whatsapp_business_management`.
4. Dans l'application, page **Paramètres › WhatsApp** : saisir l'identifiant du
   numéro (Phone number ID), celui du compte (« ID du compte de messagerie »)
   et le jeton, chiffré en base comme le secret Google.
5. Ouvrir **Paramètres › Messages de l'assistant**, puis chaque message et,
   sous « Sur chaque canal », **Soumettre à Meta** : le modèle (`rappel_planning`
   pour le rappel) est créé avec ses boutons. Une fois approuvé (l'état
   s'affiche sur la même page), envoyer un essai depuis Paramètres › WhatsApp.

Voir « Messages de l'assistant » plus bas pour modifier les textes.

**Pour un premier essai, sans attendre :** Meta fournit un numéro de test
gratuit et un jeton temporaire (24 heures) dans **WhatsApp › Configuration de
l'API**. Ajoutez votre numéro dans la liste « À », puis saisissez dans
Paramètres le modèle `hello_world`, l'identifiant du numéro de test et ce
jeton. L'essai envoie alors le message « Hello World » de Meta, en anglais.
Remettez `rappel_planning` une fois votre modèle approuvé.

Ensuite, le lien **Rappels** de chaque samedi du planning montre les messages
avant l'envoi. Seules les personnes qui ont un numéro et dont l'accord est
coché dans **Personnes** peuvent en recevoir.

**Recevoir les réponses**, sur le site en ligne seulement (Meta doit pouvoir
l'appeler en HTTPS) :

1. Dans **Paramètres › WhatsApp › Réception des messages**, saisir la clé
   secrète de l'application Meta. L'application crée un jeton de vérification.
2. Chez Meta, **WhatsApp › Configuration** : coller l'URL de rappel
   (`/webhook/whatsapp`) et le jeton, valider, puis s'abonner au champ
   `messages`.
3. Dans **Paramètres › Informations légales**, saisir les coordonnées
   du responsable des données : la page publique `/confidentialite` s'ouvre.
   Donner son adresse à Meta (Paramètres de l'app › Général). Au même endroit,
   le directeur de la publication et l'hébergeur (nom, adresse, téléphone)
   ouvrent la page des mentions légales, `/mentions-legales`, dont l'éditeur
   est le responsable des données ; le pied des pages publiques y mène.
4. Publier l'application Meta : avant, les vraies réponses ne sont pas
   transmises.

Les messages WhatsApp sont effacés au bout d'un an par la tâche horaire
(`bin/cron.php`), comme l'annonce cette page : la tâche doit être active.

Les messages arrivent dans la page **Messages**, et la page des rappels indique
s'ils sont remis, lus ou refusés. Une notification sans signature valable est
refusée.

Si l'expéditeur n'est pas connu, la page **Messages** propose dans « À
vérifier » de créer la personne ou de l'associer à une fiche existante, qui
reçoit alors son numéro. L'accord pour recevoir des rappels se coche à part.

Les boutons du rappel (« Je confirme », « Je ne suis plus disponible »), ou une
réponse courte comme « oui » ou « je ne peux pas », changent le statut de la personne dans la page Planning. Un désistement
est aussi signalé dans « À vérifier ». Les autres messages sont à lire par le
responsable. L'application ne répond pas et ne modifie pas le Google Sheet.
Un modèle déjà approuvé sans boutons continue de marcher.

### Messages de l'assistant

**Paramètres › Messages de l'assistant** liste les messages envoyés : rappel,
lien des disponibilités, services du trimestre, demande de remplacement et
réponse aux messages écrits. Chacun a **un seul texte, le même sur tous les
canaux**. L'enregistrer le publie partout :

- e-mail et Telegram : le nouveau texte part tout de suite ;
- WhatsApp : il est soumis à Meta comme modèle. Jusqu'à l'approbation,
  WhatsApp envoie l'ancien texte. La page montre l'état chez Meta et, s'il a
  fallu attendre (modèle en cours de vérification), le bouton pour soumettre
  plus tard. Meta limite un modèle approuvé à une modification par 24 heures
  et 10 par 30 jours.

Les variables `{{1}}`, `{{2}}`… (prénom, date, postes…) sont vérifiées pour
tous les canaux à la fois, ainsi que les règles de Meta : pas de variable au
début ni à la fin, pas deux variables collées, 1 024 caractères au plus.
L'aperçu montre le message sur chaque canal pendant la saisie. Les boutons ne
se modifient pas : germ comprend ces réponses. « Rétablir le texte de départ »
revient au texte livré avec l'application. Les textes ne nomment pas
l'église : l'appartenance religieuse est une donnée sensible.

Un nouveau canal s'ajoute avec une classe qui implémente
`App\Messagerie\Canaux\CanalDeMessages` (reconnue toute seule), un aperçu
dans `templates/settings/messages/preview/<code>.html.twig`, et son envoi
dans `Messagerie`.

### Messages par e-mail

Chaque personne choisit dans sa fiche (**Personnes › Messages du planning**)
de recevoir les messages par **WhatsApp** (par défaut), par **e-mail** ou par
**Telegram**. Par
e-mail, elle reçoit les mêmes textes (rappels, lien des disponibilités,
services du trimestre, demandes de remplacement), sans modèle à faire
approuver ni coût par message. L'e-mail part par `MAILER_DSN` et `MAILER_FROM` (chez OVH, le code de retour -1 de sendmail, illisible pour PHP alors que l'e-mail est parti, compte comme un envoi : voir `TransportSendmailOvh`),
comme les invitations.

Les boutons deviennent des liens personnels vers `/reponse/…` : un jeton
aléatoire, dont seule l'empreinte est gardée. Ouvrir le lien ne change rien,
car certaines messageries ouvrent les liens pour les vérifier : la page demande
de confirmer d'un bouton. La suite est la même que par WhatsApp (désistement et
demande de remplacement, première personne qui accepte, etc.). Une adresse
e-mail ne donne pas accès à germ : seul un admin se connecte.

### Invitation à choisir ses messages

Dans la fiche d'une personne, renseigner son e-mail et cocher « Envoyer à cette
adresse une invitation… ». Elle reçoit un lien pour elle seule (`/inscription/…`,
valable 30 jours, seule l'empreinte du jeton est gardée), où elle choisit son
canal parmi ceux que germ peut utiliser (WhatsApp et Telegram seulement s'ils
sont configurés). Pour WhatsApp, son numéro et son accord sont obligatoires ;
pour Telegram, la page lui donne ensuite le bouton qui ouvre le bot. Elle peut
revenir changer ses choix tant que le lien est valable. Ce n'est pas un compte :
elle ne se connecte pas à germ.

### Messages écrits au bot : liens personnels

Le bot ne sait pas répondre aux messages écrits (WhatsApp ou Telegram). Ils restent dans Messages pour les responsables, et la personne reçoit, au plus une fois par heure, une réponse avec deux liens personnels valables 30 jours :

- « Mes prochains services » (`/mes-services/…`) : ses services à venir, chacun avec « Je ne peux pas ». Comme le bouton du rappel, cela libère la place, prévient le responsable (alerte) et propose la place aux personnes disponibles ;
- « Modifier mes réglages » (`/mon-compte/…`) : la même page que l’invitation par e-mail (canal, téléphone, Telegram).

Les réponses courtes (« oui », « tout est bon »…) et les réponses aux demandes de remplacement n’appellent pas ces liens.

Par e-mail, on ne peut pas écrire au bot : **chaque e-mail** envoyé à un
bénévole (rappel, disponibilités, remplacement, simple mot) porte ces deux
liens en pied de message.

### Agenda personnel

Chaque personne peut abonner son agenda (Google Agenda, iPhone, Mac, Outlook)
à ses services : section « Mes services dans mon agenda » de sa page « Mes
prochains services » et de sa page « Modifier mes réglages », ou lien à copier sur sa fiche dans **Personnes**.

- Flux iCal `/agenda/{id}/{jeton}.ics`, relu par l'agenda toutes les quelques
  heures : services des deux derniers mois et à venir, avec l'heure de
  l'événement (deux heures) ou sur la journée sans heure. « Pas encore
  confirmé » s'affiche comme provisoire ; un service dont la personne s'est
  désistée disparaît.
- Le lien ne périme pas. Son jeton n'est pas stocké : c'est une signature de
  l'identifiant et d'une version (`APP_SECRET`). « Crée un nouveau lien »
  change la version : l'ancien lien ne marche plus. Changer `APP_SECRET`
  casse tous les liens d'agenda.

### Inscription libre

Un bénévole peut demander lui-même à recevoir les messages, sans compte, dans le formulaire de la page d’accueil publique (section « Recevoir les messages du planning », `/#rejoindre` ; l’ancienne adresse `/rejoindre` y mène). Il donne son nom et son e-mail ; la demande apparaît en tête de la page Personnes. L’admin choisit la fiche correspondante (proposée d’office si le nom est connu) ou en crée une, puis valide : l’adresse est enregistrée et l’invitation à choisir ses messages part. Refuser efface la demande sans écrire.

La page répond la même chose que l’adresse soit connue ou non, accepte 5 demandes par heure et par adresse IP, et écarte les robots par un champ invisible. Une demande non traitée est effacée au bout de 90 jours.

### Messages par Telegram

Troisième canal possible, gratuit et sans modèle à faire approuver :

1. Dans Telegram, ouvrir **@BotFather**, envoyer `/newbot`, choisir un nom
   (« Onésime, planning ») et un identifiant qui finit par `bot`.
2. Coller le jeton donné dans **Paramètres › Telegram** et cliquer sur « Relier
   le bot Telegram ». germ lit le nom du bot et demande à Telegram d'envoyer les
   réponses à `/webhook/telegram`, avec un secret aléatoire vérifié à chaque
   appel. Le jeton est chiffré dans les réglages, comme ceux de WhatsApp.
3. Dans la fiche d'une personne, « Créer le lien Telegram » donne un lien
   `https://t.me/<bot>?start=…`, valable 30 jours, à lui transmettre. En
   l'ouvrant et en appuyant sur « Démarrer », la personne relie sa conversation
   à sa fiche, et ses messages passent par Telegram. Écrire `/stop` au bot la
   délie.

Les boutons (« Je confirme », « Je le remplace »…) sont sous les messages ; un
clic n'est accepté que depuis la conversation de la personne à qui le message
a été envoyé. Un texte écrit au bot par une personne reliée arrive dans la page
**Messages** (marqué « Telegram ») ; celui d'une conversation inconnue n'est pas
gardé.

### Outils de développement

Avec `GERM_OUTILS_DEV=1` (le cas en développement), la page Paramètres
propose **Réinitialiser les données de test** : remplace trimestres, planning,
personnes, départements et alertes par les données de démonstration (les mêmes
que `germ:demo`), garde les postes, les identifiants et le compte Google, ne
touche pas aux Google Sheets. Les comptes `admin@example.com` et
`claire@example.org` (mot de passe `password`) n'ont ce mot de passe qu'en
développement ; ailleurs, ces fiches n'en ont pas, et on se connecte avec le
compte de secours. Sur l'hébergement, l'activer en ajoutant la variable
`GERM_OUTILS_DEV` = `1` dans l'environnement GitHub `beauvivre`, puis en
redéployant ; à retirer avant d'y mettre de vraies données.

### Personnes, rôles et postes

- **Prénom et nom de famille** : obligatoires pour enregistrer une fiche, une
  demande d'inscription ou un compte de responsable. Le **nom du planning**,
  celui du Google Sheet, en est tiré : le prénom (« LÉA ») ; s'il est pris, le
  prénom et l'initiale (« LÉA D. ») ; sinon le nom entier. Une fiche garde son
  nom du planning tant qu'il est l'un de ceux-là ; s'il change, l'ancien reste
  dans les autres orthographes. Une fiche créée d'après le Sheet ou un message
  est « à compléter » dans la liste : son nom est proposé comme prénom. Les
  messages saluent par le prénom ; les listes montrent le prénom et le nom.
- **Lieux et événements** : chaque semaine du Sheet (une colonne par samedi)
  compte plusieurs événements : culte du samedi matin, samedi après-midi,
  dimanche, mercredi soir à Nantes, cultes de Nord Loire et des Brouzils. Un
  événement a un lieu, un jour (samedi + décalage) et une section du Sheet : la
  ligne qui l'ouvre (« EN SEMAINE », « MERCREDI* ») ; sans section, ses lignes
  sont en haut, avec le culte. Sous « EN SEMAINE » et « MERCREDI », la ligne du
  libellé porte les dates et les noms sont sur la ligne du dessous.
- Chaque personne a un **lieu de culte** (Nantes par défaut). Elle n'est
  proposée, au remplissage comme pour un remplacement, qu'aux postes de ses
  rôles et dont l'événement est dans son lieu. Les disponibilités, demandées
  par samedi, valent pour toute la semaine.

- Page **Postes** : ajouter, modifier ou supprimer une tâche. Un poste a un
  événement, un rôle (sonorisation, prise de parole…) dont il prend le nom, le
  libellé de sa ligne dans le Sheet (colonne B, dans la section de
  l'événement) et un nombre de personnes par semaine. Plusieurs postes peuvent
  demander le même rôle : les deux « Prise de parole », à Nord Loire et aux
  Brouzils, puisent chacun dans les personnes de leur lieu qui ont ce rôle. Sonorisation, Diaporama et Vidéo
  existent au départ. Des postes de même libellé se partagent la case : pour
  « DIAPORAMAS PROD. VIDÉO », le premier nom est au diaporama, le deuxième à la
  vidéo ; un tiret sur la première ligne laisse le diaporama libre. À la synchronisation suivante, un nouveau poste
  importe sa ligne ; les noms qu'il ne connaît pas vont dans « À vérifier ».
- Page **Personnes** : la liste, 25 par page, se filtre par nom (ou autre
  orthographe, sans tenir compte des accents) et par rôle. On y ajoute, modifie ou supprime une personne, ses autres
  orthographes, son téléphone, son lieu et ses rôles, c'est-à-dire ce qu'elle sait faire. Une
  personne placée dans le Sheet sans avoir le rôle est signalée dans « À
  vérifier » : on lui ajoute le rôle, ou on la garde à cette place sans le lui
  donner. L'application, elle, refuse de la prendre comme remplaçante.

Le téléphone est gardé au format international et ouvre une conversation
WhatsApp depuis la liste.

### Adresses et carte des personnes

Une fiche peut porter une **adresse postale** (trois champs : numéro et rue,
code postal, commune) et des **coordonnées GPS**. L'adresse se saisit aussi,
facultative, sur la page de l'invitation et de « Modifier mes réglages », et à
la création d'un compte de responsable. Si seule la commune est saisie, germ
demande à l'IGN son code postal et le remplit s'il n'y en a qu'un ; un code
postal seul donne de même sa commune. Sinon (Nantes a quatre codes postaux,
44470 couvre trois communes), un message sous le champ demande de le préciser.
Un code postal étranger, ou un service qui ne répond pas, ne bloque rien. À l'enregistrement, une nouvelle adresse (ou une adresse dont les champs GPS
sont laissés vides) est envoyée au service de géocodage de l'IGN
(`data.geopf.fr`, Base Adresse Nationale, gratuit et sans clé) : seule
l'adresse part, jamais le nom. Des coordonnées saisies ou corrigées à la main
l'emportent ; sans adresse, les coordonnées s'effacent. Une adresse non
trouvée, ou un service qui ne répond pas, n'empêche pas d'enregistrer : un
message le signale.

La page **Personnes** a deux présentations, **Liste** et **Carte**, qui
gardent les mêmes filtres (nom, rôle). La carte (super admins seulement) place
toutes les personnes du filtre sur le plan d'OpenStreetMap (Leaflet, copié dans
`assets/vendor/leaflet`), avec leur nom, leur adresse, leurs rôles et un lien
vers leur fiche. **L'église** y est marquée d'une croix : sa position vient de
l'adresse postale des Paramètres (Informations légales), géocodée par
l'IGN une fois, puis gardée tant que l'adresse ne change pas (si l'adresse
commence par le nom de l'association, ses seules lignes chiffrées servent). Le
navigateur ne demande à OpenStreetMap que les tuiles affichées. La carte liste
aussi les adresses sans coordonnées. Depuis une fiche, « voyez la personne sur
la carte » centre la carte sur elle. L'ancienne adresse `/carte` y mène.

### Connexion

Seules les personnes du **groupe admin** se connectent, sur `/connexion`, avec
leur e-mail et leur mot de passe. On y entre seulement par une **invitation**
(ci-dessous), depuis la page **Responsables** (bouton à côté de « Ajouter
une personne ») ou depuis la fiche de la personne (« Inviter comme
responsable », son adresse proposée) : chacun choisit son mot de passe, que
personne d'autre ne connaît. La page Responsables liste le groupe admin et les
invitations en attente. Sur la fiche d'un admin, on change son département ;
« Déclasser en simple membre » (sur sa fiche ou sur la page Responsables) le
retire du groupe : son mot de passe est effacé, ses sessions sont fermées et
ses invitations annulées ; sa fiche reste. Garde-fou : un responsable ne se
déclasse pas lui-même (ni « Déclasser », ni changement de son département, ni
suppression de sa fiche, ni invitation à sa propre adresse) ; un autre super
admin le fait pour lui. Cinq essais manqués bloquent
l'identifiant un quart d'heure.

### Responsables de département et super admins

Un admin **sans département** est **super admin** : il a tout l'outil, comme
avant (les admins existants le restent). Un admin **rattaché à un
département** ne fait que remplir le planning de ses postes :

- au **Planning**, il ne voit que les postes de son département, et les
  alertes qui les concernent ; il peut « Proposer un remplissage », limité à
  ces postes (même une saisie forgée n'écrit rien d'autre) ;
- il n'a ni Personnes, ni Postes, ni Trimestres, ni Messages, ni Paramètres,
  ni les actions du trimestre (synchroniser, relier, délier, préparer,
  rappels) : ces pages répondent 403. Il change son mot de passe par « Mot de
  passe oublié ? ».

Les départements se créent, se renomment et se suppriment sur la page
**Postes** (section Départements). Le département d'un poste se choisit sur le
poste ; celui d'un responsable, dans son invitation ou ensuite sur sa fiche
(Groupe admin). Un département qui a encore des responsables ne se supprime pas :
sans département, ils deviendraient super admins. Supprimer un département
annule les invitations en attente vers lui, et ses postes n'ont plus de
département (seuls les super admins les remplissent). Changer le département
d'un responsable ferme ses sessions. Le compte de secours `admin` est super
admin. Les départements créés sont aussi proposés pour la colonne A des
Google Sheets vierges (Paramètres).

**Inviter un responsable** (en bas de la page Personnes, ou sur sa fiche) : saisissez son
e-mail, et éventuellement sa fiche s'il en a déjà une. Il reçoit un lien pour
lui seul, à usage unique et valable 24 heures, pour créer son compte : il
choisit son mot de passe (et son nom, si la fiche est nouvelle) et rejoint le
groupe admin. Les invitations en attente s'annulent depuis la même page ; en
renvoyer une rend la précédente inutilisable.

**Mot de passe oublié ?** sur la page de connexion envoie à un admin un
e-mail avec un lien à usage unique, valable une heure (3 e-mails par heure au
plus ; rien n'est envoyé, ni signalé, pour une adresse inconnue). En
production, les e-mails partent par la fonction `mail()` d'OVH ; pour un
serveur SMTP, ajouter le secret `MAILER_DSN` (par exemple
`smtp://adresse:motdepasse@ssl0.ovh.net:465`) dans l'environnement GitHub
`beauvivre`. L'adresse d'envoi est la variable `MAILER_FROM`
(`germ@beauvivre.fr` par défaut).

Le compte de secours `admin` (mot de passe dont l'empreinte est
`GERM_ADMIN_PASSWORD_HASH`) marche toujours sur le même formulaire : pour
créer le premier admin, ou si plus personne ne se souvient de son mot de passe.

### Délier un trimestre de son Google Sheet

En bas de la page Planning, **Délier ce planning de son Google Sheet** :
le planning reste dans germ tel quel (rappels, confirmations, remplacements,
remplissage automatique compris), mais germ ne lit plus le fichier et n'y
écrit plus rien. Le fichier n'est pas supprimé. Le trimestre garde ses dates :
aucun autre trimestre ne peut être créé sur la même période.

Un trimestre délié peut ensuite être **relié à un autre Google Sheet**, au même
endroit de la page Planning : le fichier choisi est lu entièrement et devient
la source du planning (son contenu remplace le planning de germ ; les samedis
absents du fichier disparaissent). Si le fichier ne peut pas être lu, ou si ses
dates sont celles d'un autre trimestre, rien ne change. Le trimestre suivant d'un
trimestre délié se crée en Google Sheet vierge, depuis la page Trimestres.

### Trimestre suivant

Sur la page Planning d'un trimestre, **Préparer …** crée le Google Sheet du
trimestre suivant (par exemple `PLANNING-2027-T2-AVRIL-MAI-JUIN`). Le bouton
apparaît deux mois avant le début de ce trimestre ; à tout moment, la page
Trimestres propose aussi **Reprendre …** le trimestre d'avant (s'il est relié),
à côté de « Créer un Google Sheet vierge » :

- même mise en page, mêmes responsables (colonne A) et mêmes libellés
  (colonne B) ;
- titre « PLANNING AVRIL MAI JUIN 2027 » ;
- samedis du nouveau trimestre (une colonne est ajoutée ou retirée s'il y en a
  13 ou 14), et les lignes de dates de la semaine (dimanche, mercredi…)
  recalées de la même façon ;
- grille vidée sous les samedis, cellules fusionnées de la grille défaites ;
  les couleurs de fond sont gardées, à revoir à la main ;
- bas de page gardé tel quel (vacances scolaires à mettre à jour).

Sans trimestre de départ, la page Trimestres propose **Créer un Google Sheet
vierge** pour le prochain trimestre civil qui n'en a pas encore : la mise en
page habituelle du planning (`src/Planning/Quarter/BlankTemplate.php`), les
dates et une grille vide. Le département de chaque ligne (colonne A)
se choisit dans la page **Paramètres**. Le nom de l'église et les coordonnées
du bas de page ne sont pas dans ce dépôt public : il faut les
saisir une fois dans le Sheet, puis **Préparer …** les reprend chaque trimestre.
Si l'application ne connaît encore personne, la première synchronisation qui trouve des noms crée les
personnes : remplissez la grille d'une traite, car les noms inconnus ajoutés
ensuite sont signalés dans « À vérifier ».

Dans les deux cas, le fichier est créé à la racine du Google Drive du compte connecté et n'est
partagé avec personne : il faut le ranger et le partager avec les
responsables (cela éviterait de demander l'accès à tout le Drive).

L'autorisation demandée (`drive.file`) ne donne accès qu'aux fichiers choisis
dans le sélecteur et à ceux que germ crée. Google ne la classe pas parmi les
autorisations sensibles, ce qui évite sa procédure de validation. Un Sheet
relié avant ce changement (autorisation `spreadsheets`) doit être choisi à
nouveau dans le sélecteur après la reconnexion.

## Préparation automatique des trimestres

La tâche horaire lance aussi les étapes qui préparent le **prochain
trimestre**, à des dates comptées depuis son premier jour (1er janvier,
avril, juillet ou octobre) :

| Échéance | Étape | État |
|---|---|---|
| J-90 | créer le Google Sheet (copie du trimestre précédent s'il est relié, sinon vierge) ; une alerte et un e-mail aux admins donnent son lien, à ranger dans le Drive et à partager | programmée |
| J-30 | envoyer (WhatsApp, e-mail ou Telegram) à chaque bénévole le lien de ses disponibilités | programmée |
| J-15 | remplir le planning avec les disponibilités (sans réponse : disponible) et l'écrire dans le Google Sheet ; les places restées vides sont signalées | programmée |
| J-15 | envoyer à chaque personne placée ses services du trimestre, avec « Tout est bon » et un lien vers ses disponibilités | programmée |

- Chaque étape ne se fait qu'une fois. Son état (fait, erreur, date passée)
  est affiché sur la page **Trimestres**, avec un bouton pour la lancer à la
  main.
- Une étape manquée (tâche horaire arrêtée) est rattrapée pendant 7 jours ;
  au-delà, elle attend qu'un responsable la lance.
- Une étape en erreur arrête les suivantes et est relancée à chaque passage ;
  l'erreur s'affiche aussi dans Paramètres › Tâche horaire.
- L'automatisme est **suspendu par défaut** : l'activer sur la page
  Trimestres. Il commande aussi les rappels automatiques.
- Un seul Google Sheet par période : un Sheet dont les dates sont déjà celles
  d'un autre trimestre n'est pas relié.

### Services du trimestre (J-15)

Modèle `services_du_trimestre`, à soumettre depuis **Paramètres › Messages de
l'assistant › Services du trimestre** : la liste des services de la personne,
un bouton lien « Mes disponibilités » et un bouton « Tout est bon ».

- « Tout est bon » (ou « oui », « ok ») confirme toutes ses places à venir
  du trimestre.
- Une personne placée nulle part ne reçoit rien.
- Si elle se déclare ensuite « pas disponible » un samedi où elle est placée,
  c'est un désistement : le responsable est prévenu et la place est proposée
  aux personnes disponibles (voir Remplacements).

### Rappels automatiques (J-14 et J-3)

Avec l'automatisme activé, la tâche horaire rappelle chaque personne de
service **14 jours**, puis **3 jours** avant, entre 9 h et 20 h (heure de
Paris), avec le modèle `rappel_planning`. Un rappel déjà envoyé depuis
l'échéance, même à la main, suffit ; un envoi refusé est retenté le lendemain.
Une personne désistée n'est pas rappelée.

## Disponibilités

Chaque bénévole répond pour chaque samedi **Disponible**, **Pas disponible** ou
**Je ne sais pas encore**, sur une page publique, par un **lien personnel**
(`/disponibilites/<jeton>`) valable jusqu'à la fin du trimestre. Sans réponse,
il est compté disponible tous les samedis.

- Le remplissage automatique ne met jamais quelqu'un un samedi « pas
  disponible », et ne le met un samedi « je ne sais pas encore » que si
  personne d'autre ne convient. Les demandes de remplacement peuvent aller
  aux personnes pas encore sûres : elles répondent « Pas cette fois ».

- Page **Trimestres › Disponibilités de …** : qui a répondu, les samedis
  indisponibles, le nombre de personnes libres par samedi, et pour chacun
  **Créer un lien** (affiché une seule fois, à envoyer) ou **Révoquer**.
- Seule l'empreinte SHA-256 du jeton est en base. Après 30 liens invalides en
  dix minutes, une adresse IP est bloquée (429).
- Liens et réponses sont effacés un an après la fin du trimestre.
- **À J-30**, chaque bénévole (une personne qui a au moins un rôle) reçoit
  son lien par WhatsApp : modèle `lien_disponibilites`, avec un bouton
  « Mes disponibilités », à soumettre à Meta depuis **Paramètres › Messages de l'assistant ›
  Lien des disponibilités**. La colonne « Lien par WhatsApp » du
  suivi montre où en est chaque envoi.
- Sans numéro ou sans accord, ou si WhatsApp refuse : une alerte les liste,
  pour leur créer un lien à la main. Si aucun envoi ne passe (modèle pas
  encore approuvé), l'étape reste en erreur et est relancée chaque heure ;
  relancée, elle n'écrit pas deux fois à la même personne.

## Remplacements

Quand quelqu'un répond « Je ne suis plus disponible » (ou « Je ne peux pas ») à un rappel, ou se déclare
indisponible sur sa page après avoir été placé, germ propose la place
par WhatsApp à toutes les personnes de son lieu qui ont le rôle, sont disponibles ce
samedi (sans réponse : oui), n'y sont pas déjà de service et ont donné leur
numéro et leur accord.

- Message : modèle `demande_remplacement`, à soumettre à Meta depuis
  **Paramètres › Messages de l'assistant › Demande de remplacement**, avec les
  boutons « Je le remplace » et « Pas cette fois ».
- Le premier qui accepte prend la place, dans germ et dans le Google Sheet ;
  il reçoit une confirmation, les autres un remerciement. Un volontaire en
  retard est remercié aussi.
- Sans volontaire au bout de 48 heures, ou la veille du samedi à 20 h, la
  tâche horaire clôt la demande et prévient le responsable (alerte).
- Chaque étape laisse une alerte sur la page Planning.

## API

Une API JSON sous `/api/v1` donne le planning à un script ou une application
(tableau de bord, application mobile), sans passer par les pages. Un jeton
lit ; un jeton qui a le droit d'écriture peut aussi remplir le planning.

- **Jetons** : chaque responsable crée ses jetons sur la page « Jetons d'accès
  à l'API » (`/jetons-api`, lien depuis Paramètres, ou son nom en haut de page
  pour un responsable de département). Un jeton a un nom et une durée (30
  jours, 3 mois, 1 an), et la case « Autoriser aussi l'écriture » (décochée par
  défaut) ; il n'est montré qu'une fois, seule son empreinte est
  gardée ; il se révoque d'un clic. Le compte de secours n'en a pas.
- **Droits** : ceux du titulaire. Un super admin lit tout ; un responsable de
  département lit les postes de son département et leur planning, pas les
  fiches des personnes. Un titulaire déclassé, ou sans mot de passe, perd
  l'accès.
- **Appel** : `curl -H "Authorization: Bearer germ_…" https://…/api/v1/schedule`.
  Réponse `{"data": …}`, erreurs `{"error": {"code", "message"}}` (400,
  401, 403, 404, 405, 409, 410, 422, 429). L'API est en anglais : ses
  anciennes adresses françaises (`/api/v1/planning`…) répondent 410 en
  donnant la nouvelle. 120 requêtes par minute et par jeton. Pas de
  session ni de cookie.
- **Lecture** : `me`, `me/services`, `quarters`, `schedule` (filtres
  `quarter`, `duty`, `from`, `to`), `duties`, `roles`, `events`,
  `venues`, `departments`, `people` (50 par page, filtres `name`, `role`).
  Le téléphone, l'e-mail et l'adresse d'une personne ne sortent que demandés :
  `?fields=contact,address`.
- **Écriture** (jeton en écriture, corps en JSON) :
  - `POST /schedule/assignments` `{"date", "duty_id", "person_id"}` : place
    une personne qui a le rôle sur une place libre (201) ;
  - `PUT /schedule/assignments/{id}/person` `{"person_id", "status"?}` :
    remplace la personne d'une place ;
  - `PUT /schedule/assignments/{id}/status` `{"status"}` : `confirmed`,
    `refused` ou `planned`. Un désistement fait comme la réponse de la
    personne : alerte, et la place proposée aux personnes disponibles ;
  - `POST /schedule/assignments/{id}/replacement` : demande un remplaçant
    (202, `people_reached`) ;
  - `PATCH /people/{id}` (super admins) : `first_name`, `last_name`, `phone`,
    `whatsapp_consent`, `email`, `channel`, `roles`, `venue_id`, `address`
    `{street, postcode, town}`. Le groupe admin et le département ne se
    changent pas par l'API.

  Le Google Sheet est écrit par le même code que les pages : une case
  modifiée dans le Sheet entre-temps n'est pas écrasée (409, et une alerte).
  Une saisie refusée répond 422 avec le message de chaque champ
  (`error.fields`), en anglais comme toute l'API. Un responsable de département n'écrit que ses postes.
- **Documentation** : OpenAPI 3.1 sur `/api/v1/doc` (publique), écrite dans
  `config/api/openapi.yaml`. Ce qui sort de chaque objet est choisi champ par
  champ dans `src/Api/Output.php` : aucune entité n'est sérialisée telle quelle.
  Un test vérifie que chaque route est documentée.

## Interface

L’interface s’appuie sur [ALPS](https://alps.adventist.io), le design system de l’Église adventiste (thème campfire, copié dans `public/alps`, à ne pas modifier).

- **Mise en page** (`templates/base.html.twig`) : la grille ALPS en 7 colonnes. Le contenu occupe les 6 premières (`l-wrap__content`) : en-tête du site (`c-header`), contenu, pied de page (`c-footer`). La 7e est la colonne du sabbat (`l-sabbath`), avec le symbole de l’Église, inchangé, qui mène à la page publique. Chaque page commence par `<twig:EnTete>` : un bandeau `c-page-header__simple` (surtitre, titre, introduction), puis le fil d’Ariane et les actions, puis les messages flash. Sur téléphone, le bouton « Menu » ouvre le tiroir de navigation d’ALPS (`c-drawer`) ; Échap le ferme. Sans JavaScript, le menu de l’en-tête reste affiché. Les pages publiques (`public.html.twig` : page d’accueil, pages personnelles, confidentialité) suivent la même grille, sans menu. La grille est plafonnée à 2000 px et ses colonnes sont marquées d’un filet léger (ALPS les calcule sur toute la largeur de l’écran) ; les blocs s’y posent : texte et formulaires sur 4 colonnes, tableaux sur 6, cartes et événements du planning par tiers. Sur grand écran, Personnes (filtres), Trimestres (plannings, compte Google) et Paramètres (sommaire) gardent un côté toujours visible dans les 2 dernières colonnes.

- **Composants ALPS** (`templates/components/Alps/`) : tout le balisage repris d'ALPS est là, un composant par élément, et seulement là : `Alps:Bouton` (atoms/buttons, `o-button`), `Alps:Surtitre` (`o-kicker`), `Alps:FilAriane` (`c-breadcrumbs`, pages parentes puis page courante), `Alps:Pagination` (`pagination`), `Alps:EnTeteDuSite`, `Alps:LienDuCompte` et `Alps:LienDuMenu` (organisms/global/header, `c-header`). Chacun dit en tête d'où il vient dans le dépôt d'ALPS et sa version : pour suivre une nouvelle version d'ALPS, on met à jour `public/alps` puis ces fichiers. Hors de ce dossier, les pages n'emploient que les classes utilitaires d'ALPS (`u-…`, `l-container`).
- **Composants germ** (`templates/components/`, Symfony UX Twig Component) : `EnTete`, `Section`, `Accordeon`, `Formulaire`, `Champ`, `Coche`, `Alerte`, `Pastille`, `Vide`, `Actions`, `ChoixSheet`, `EtatMeta`, avec les classes de germ (`g-…`) ; ils s'appuient sur les composants ALPS. Une page s’écrit avec eux, par exemple `<twig:Section id="ajout" titre="Relier un trimestre">…</twig:Section>`.
- **Styles** : `assets/styles/germ.css`, avec les couleurs du thème en variables (`--g-…`).
- **JavaScript** : contrôleurs Stimulus dans `assets/controllers/` (tiroir de navigation du téléphone, « Tout déplier », confirmation, copie d’un lien, aperçu d’un message, état d’un modèle chez Meta, sélecteur Google Drive). Les pages restent utilisables sans JavaScript.
- **AssetMapper** sert ces fichiers sans étape de build en développement. Stimulus est copié dans `assets/vendor/` : rien n’est téléchargé au déploiement. Le déploiement lance `php bin/console asset-map:compile`, qui écrit `public/assets/` (ignoré par git).

## Traduction

L’interface existe en français, anglais, allemand, espagnol et portugais
(composant Translation de Symfony). Les données (noms, postes, trimestres,
textes des messages envoyés aux personnes) ne se traduisent pas.

- **Langue** : celle du cookie `langue` si la personne l’a choisie, sinon la
  langue préférée du navigateur parmi les cinq, sinon le français
  (`src/Language/`). Le sélecteur (`<twig:Alps:ChoixDeLangue />`, l’entrée « Langue » à sous-menu de la navigation secondaire d’ALPS) est sur les pages
  publiques et les pages de connexion ; il passe par `/langue/{code}`, qui pose
  le cookie (un an) et revient sur la page, à son adresse dans cette langue.
  Les pages d’administration suivent le même choix.
- **Adresses** : chaque page en a une par langue. En français, les adresses
  d’avant (`/mes-services/…`, `/personnes`) ; dans les autres langues, un
  préfixe et des mots traduits (`/en/my-services/…`, `/de/personen`,
  `/es/personas`). Une adresse en `/en/…` choisit l’anglais ; une adresse
  française suit le navigateur. Quand le cookie dit une autre langue, une page
  demandée en GET est renvoyée vers son adresse dans cette langue : les liens
  déjà envoyés restent bons. Les liens générés suivent la langue de la page ;
  ceux des e-mails et de Telegram, la langue de la personne. Gardent une seule
  adresse : les webhooks (Meta, Telegram), le retour de Google
  (`/google/retour`), `/_deploiement/migrations`, l’API, et le bouton du modèle
  WhatsApp des disponibilités, approuvé chez Meta avec l’adresse française.
  Les droits (`access_control`) se donnent par nom de route, pour les cinq
  adresses à la fois.
- **Clés** : le texte anglais. Dans un gabarit,
  `{{ 'Save'|trans }}` ; avec une variable,
  `{{ 'Hello %prenom%.'|trans({'%prenom%': prenom}) }}` ; un pluriel,
  `'{1} %count% person|]1,Inf[ %count% people'|trans({'%count%': n})`.
  Les composants (`EnTete`, `Section`, `Champ`, `Carte`…) traduisent eux-mêmes
  leurs titres et libellés. Deux formes françaises d’un même texte anglais
  (tutoiement des pages personnelles, vouvoiement de l’administration) ont deux
  clés : la forme vouvoyée finit par « (formal) ».
- **Catalogues** : `translations/messages.{fr,en,de,es,pt}.yaml`, avec les
  mêmes clés. Une clé absente d’un catalogue s’affiche en anglais. Après l’ajout
  d’un texte, `php bin/console debug:translation fr --only-missing` liste ce qui
  manque. `LangueTest` vérifie que chaque traduction garde les variables et le
  balisage de sa clé, et que les cinq catalogues ont les mêmes clés.
  `Traduisible::francais()` donne le texte français d’une clé sans le
  traducteur (journaux, messages d’exception).
- **Contenu des messages** : les textes de l’assistant (modèles WhatsApp
  approuvés en français chez Meta, leurs boutons, les e-mails et Telegram) sont
  du contenu français, pas des clés : `ContenuFrancais` retrouve la clé d’un tel
  texte pour la démonstration de la page d’accueil.
- **Langue de chaque personne** (`Personne::langue`, null : français) : elle
  est retenue quand la personne choisit une langue avec le sélecteur sur ses
  pages personnelles (disponibilités, réglages, services, réponse), ou, sans
  choix, celle de son navigateur quand elle y répond ; une demande
  d’inscription garde la langue de la page, et la création d’un compte de
  responsable celle de son formulaire. Elle se choisit aussi sur la fiche
  (« Langue des e-mails »). Ses pages personnelles s’ouvrent dans cette langue
  quand le navigateur n’a pas de choix, et ses e-mails partent dans cette
  langue (`EnLangue`), quelle que soit celle du responsable qui les envoie :
  invitation à choisir ses messages, invitation comme responsable. L’e-mail
  « mot de passe oublié » part dans la langue de la page où il est demandé.
  Les messages de l’assistant (rappels, disponibilités…) restent les textes de
  Paramètres › Messages, en une seule langue.
- **Ajouter une langue** : son code dans `enabled_locales`
  (`config/packages/translation.yaml`), dans `Languages::NAMES` et dans la
  route de `LanguageController`, son adresse dans chaque `#[Route]`, puis son
  catalogue.
- Les tests envoient `Accept-Language: fr` : le client de test de Symfony
  envoie sinon de l’anglais.

## Thème sombre

L'application suit le réglage du système (`prefers-color-scheme`) : en mode
sombre, `templates/_theme_sombre.html.twig` pose sur `<body>` la classe
`u-theme--dark` d'ALPS, qui fonce ses composants, et `assets/styles/germ.css`
donne aux couleurs de germ (variables `--g-*`) leurs valeurs sombres. Une
nouvelle couleur s'écrit donc avec une variable. Le faux téléphone de la page
d'accueil garde son écran clair.

La lune (ou le soleil) de l'en-tête bascule de l'un à l'autre
(`assets/controllers/theme_controller.js`). Le cookie `germ_theme` ne garde
qu'un choix contraire à la préférence du navigateur : choisir le mode sombre
quand le navigateur est en clair pose `germ_theme=dark`, revenir au clair
l'efface, et la page suit de nouveau le système (de même, à l'inverse, avec
`light`).

## Tests

```bash
php bin/phpunit
```

### Bout en bout (pages publiques)

`e2e/` joue les pages publiques dans un vrai navigateur avec
[Playwright](https://playwright.dev), sur ordinateur et sur téléphone :
la page d'accueil (choix de langue, démonstration, demande d'inscription),
la politique de confidentialité et les pages des liens personnels
(réglages, disponibilités, mes services). Avant chaque scénario,
`e2e/preparer.php` remet la base `germ_e2e` à zéro avec des données
inventées ; le serveur intégré de PHP sert l'application en dev.

```bash
mysql -uroot -e "CREATE DATABASE germ_e2e; GRANT ALL ON germ_e2e.* TO 'germ'@'localhost'"
```

```bash
cd e2e && npm ci && npx playwright install chromium
```

```bash
npx playwright test
```

Une autre base se donne par `E2E_DATABASE_URL`, un autre port par
`E2E_PORT`. La CI les lance dans le job `e2e` ; le déploiement attend qu'ils
passent.
