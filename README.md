# germ

Scheduling tool for a church: suggest who serves at each service, have
the team coordinator approve it, let people know by WhatsApp and
reorganise when someone withdraws. The schedule stays in a Google Sheet,
synchronised both ways.

The first version covers the technical team of the Saturday morning
service: sound, projection (slides) and video.

The technical choices and their reasons are in
[docs/architecture.md](docs/architecture.md).

## Personal data

This repository is **public**. Real schedules contain names, phone numbers
and, by nature, a religious affiliation: sensitive data under the GDPR.
They must never be committed, nor database exports, nor Google or WhatsApp
keys. The `.gitignore` file excludes them; the tests only use invented first
names.

## Development with Docker

```bash
docker compose up --build
```

The application answers on http://localhost:8000. On first start, the empty
database receives **demo data** (invented first names, addresses in Nantes,
two departments, the quarter starting in a month filled in, without a Google
Sheet) with two accounts, password `password`:

- `admin@example.com`, super admin;
- `claire@example.org`, coordinator of the "Sound and video" department.

The `admin` / `germ` fallback account works too (development only).
To reload the demo into an emptied database: `docker compose exec app php
bin/console germ:demo`. The command only exists in dev (`src/Command/DemoCommand.php`):
it is not registered in production. The code is mounted in the container: a
change shows when the page is reloaded. On start, the container installs the
dependencies (the first time, and after each change of `composer.lock`) and
updates the database. The MySQL 8.4 database runs in a second container; its
data is kept in a Docker volume. It can also be reached from your machine on
port 3307 (user `germ`, password `germ`), and in phpMyAdmin on
http://localhost:8080 (already logged in, `compose.override.yaml`).

If the `app` container stops on start with a class not found, reinstall the
dependencies in a separate container:

```bash
docker compose run --rm app composer install
```

On Linux, if your user id is not 1000:

```bash
UID=$(id -u) GID=$(id -g) docker compose up --build
```

Useful commands, in the container:

```bash
docker compose exec app php bin/console
```

```bash
docker compose exec app php bin/phpunit
```

## Development without Docker

PHP 8.2 or later with `pdo_mysql` and `intl`, Composer, and a local MySQL 8.4
whose address goes in `.env.local` (`DATABASE_URL`):

```bash
composer install
```

```bash
php -S localhost:8000 -t public
```

## Test hosting (OVH Perso)

Once, in the OVH customer area:

1. **Multisite**: add `germ.beauvivre.fr`, root folder `germ/public`, with
   the SSL certificate.
2. **FTP**: note the server, the login and the password.
3. **Database**: note the MySQL server address, the database name, the user
   and the password, as well as the MySQL version.

Once, in the repository's `beauvivre` GitHub environment (Settings ›
Environments › beauvivre; the deployment job names it):

- variables: `FTP_SERVER` (for instance `ftp.clusterXXX.hosting.ovh.net`),
  and if needed `FTP_DIR` (default `/germ/`) and `FTP_PROTOCOL` (default
  `ftp`: OVH Perso refuses FTPS);
- secrets:
  - `FTP_USERNAME`, `FTP_PASSWORD`;
  - `APP_SECRET`: a long random string;
  - `GERM_ADMIN_PASSWORD_HASH`: computed with `php bin/console security:hash-password`;
  - `DATABASE_URL`, of the form
    `mysql://USER:PASSWORD@SERVER:3306/DATABASE?serverVersion=8.4.0&charset=utf8mb4`.
    Beware, OVH's Databases screen is misleading: the server is the value of
    the "Database name" column (`USER.mysql.db`), the database bears the
    user's name, and "Server address" (`mysql3xx.eu0xx`) is not used to
    connect. A special character in the password is written encoded, for
    instance `%40` for `@`;
  - optional: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, which are rather
    entered in the application (see below);
  - `DEPLOIEMENT_JETON`: a random string of at least 32 characters, for
    instance obtained with `openssl rand -hex 32`.

Then, each push to `main` runs the tests and, if they pass, uploads the
application by FTP and runs the database migrations (the CI calls
`/_deploiement/migrations` with the token). As long as the configuration is
incomplete, the deployment's "Configuration check" step fails, saying what
is missing. To run a deployment again without a commit: **Actions › Tests
and deployment › Run workflow** tab.

Finally, in the OVH customer area, **Scheduled tasks - Cron**: add
`germ/bin/cron.php`, language PHP 8.3, every hour. It reads the Google
Sheets of the current quarters again. The result of the last run is shown
in **Settings › Hourly task**. OVH disables a task after 10 failures in a
row: a synchronisation error is noted there without failing the task. After
it has been disabled, re-enable it in the Cron tab.

## Connecting to Google Sheets

The application reads and edits the schedule's Google Sheets with their
owner's Google account. Once, on https://console.cloud.google.com:

1. Create a project, for instance "germ".
2. **APIs & Services › Library**: enable **Google Sheets API** and
   **Google Picker API**.
3. **OAuth consent screen**: type "External", name "germ", your address.
   Then **publish the app** (status "In production"): in "Testing" status,
   Google invalidates the authorisation after 7 days. Google will show an
   "unverified app" warning when connecting: that is normal for an app only
   you authorise.
4. **Credentials › Create › OAuth client ID**, type "Web application", with
   these authorised redirect URIs:
   - `https://germ.beauvivre.fr/google/retour`
   - `http://localhost:8000/google/retour`
5. In the application, **Settings** page, "Google application credentials"
   section: paste the client ID and the client secret. The secret is
   encrypted in the database with a key derived from `APP_SECRET` (if
   `APP_SECRET` changes, it must be entered again) and is never shown again.
   Changing the client ID disconnects the Google account.

   Failing that, the application takes `GOOGLE_CLIENT_ID` and
   `GOOGLE_CLIENT_SECRET` from the server configuration (optional).
6. **Credentials › Create › API key**, restricted to Google Picker API and,
   for websites, to `https://germ.beauvivre.fr/*` (and `http://localhost:8000/*`).
   Paste it into the "API key" field of the same credentials. It is not
   secret: the browser receives it to open the picker.

Then, **Quarters** page: **Connect the Google account**, then **Choose in
Google Drive** the quarter's Sheet and link it. The Sheet never creates a
person: it only places those germ already knows. An unknown name is flagged
in "To check", where you can create the person, link this name to an
existing person, or set it aside (a note, a time).

### Filling the schedule

On a quarter's Schedule page, **Suggest a fill** looks for whom to put in
the free slots of the coming Saturdays, for all the duties of the Positions
page. Each person is only suggested for their roles, in their venue, once a
day at most, avoiding close Saturdays and sharing out the services, previous
quarter included. Retreat Saturdays are left empty.

The proposal can be edited and nothing is written before it is confirmed.
Names already in the Sheet are never replaced. Absences are not handled
yet: they must be corrected in the preview.

### WhatsApp reminders

The application sends reminders with Meta's WhatsApp Cloud API. Once, on
https://developers.facebook.com:

1. Create an app of type "Business" and add **WhatsApp** to it.
2. Add a phone number dedicated to sending, with the church's display name,
   **Eglise Adventiste du Septième Jour de Nantes** (Meta approves it: in
   WhatsApp Manager › Phone numbers › Profile › Display name › Edit), and a
   payment method: Meta charges each message. In the messages, the assistant
   introduces itself by the nickname **Onésime** and says it is an assistant,
   so that nobody takes it for a church member.
3. In the business settings, create a **system user** with access to the
   app, to the WhatsApp account **and to the messaging account**, and
   generate a permanent token with the `whatsapp_business_messaging` and
   `whatsapp_business_management` permissions.
4. In the application, **Settings › WhatsApp** page: enter the number's id
   (Phone number ID), the account's id ("WhatsApp Business Account ID") and
   the token, encrypted in the database like the Google secret.
5. Open **Settings › Assistant messages**, then each message and, under "On
   each channel", **Submit to Meta**: the template (`rappel_planning` for the
   reminder) is created with its buttons. Once approved (the state is shown on
   the same page), send a test from Settings › WhatsApp.

See "Assistant messages" below to change the texts.

**For a first test, without waiting:** Meta provides a free test number and a
temporary token (24 hours) in **WhatsApp › API Setup**. Add your number to
the "To" list, then enter in Settings the `hello_world` template, the test
number's id and this token. The test then sends Meta's "Hello World" message,
in English. Put `rappel_planning` back once your template is approved.

Then, each Saturday's **Reminders** link on the schedule shows the messages
before they are sent. Only people who have a number and whose consent is
ticked in **People** can receive them.

**Receiving replies**, on the live site only (Meta must be able to call it
over HTTPS):

1. In **Settings › WhatsApp › Receiving messages**, enter the Meta app's
   secret key. The application creates a verification token.
2. At Meta, **WhatsApp › Configuration**: paste the callback URL
   (`/webhook/whatsapp`) and the token, confirm, then subscribe to the
   `messages` and `message_template_status_update` fields. The second one
   tells germ when Meta approves, refuses, pauses or disables a language of
   a message: an alert then appears in "To check" on the schedule, for the
   super admins, in their language.
3. In **Settings › Legal information**, enter the data controller's contact
   details: the public privacy page (`/en/privacy`) opens. Give its address
   to Meta (App settings › Basic). In the same place, the publication director
   and the host (name, address, phone) open the legal notice page
   (`/en/legal-notice`), whose publisher is the data controller; the footer
   of the public pages leads to it.
4. Publish the Meta app: before that, real replies are not forwarded.

WhatsApp messages are erased after a year by the hourly task
(`bin/cron.php`), as that page announces: the task must be active.

Messages arrive in the **Messages** page, and the reminders page shows
whether they were delivered, read or refused. A notification without a valid
signature is refused.

If the sender is not known, the **Messages** page offers in "To check" to
create the person or to link them to an existing record, which then receives
their number. Consent to receive reminders is ticked separately.

The reminder's buttons ("I confirm", "I’m no longer available"), or a short
reply such as "oui" or "je ne peux pas", change the person's status on the
Schedule page. A withdrawal is also flagged in "To check". Other messages
are for the coordinator to read. The application does not answer them and
does not change the Google Sheet. A template already approved without
buttons keeps working.

### Assistant messages

**Settings › Assistant messages** lists the messages sent: reminder,
availability link, quarter services, replacement request and reply to
written messages. Each has **one text per language, the same on every
channel**: a person receives it in their language (see "Each person's
language" under Translation). The message's page edits one language at a
time (tabs French, English, Deutsch, Español, Português; `?language=de` in
the address). The starting text of each language is the translation shipped
with the application; a language whose text was changed is marked
"changed". Saving a language publishes it everywhere:

- e-mail and Telegram: the new text goes out straight away;
- WhatsApp: it is submitted to Meta as that language's version of the
  template (same name, Meta codes `fr`, `en`, `de`, `es` and `pt_PT`), with
  its buttons and its example in that language. Until it is approved,
  WhatsApp sends the old text. The page shows the state at Meta of the
  language shown and, if it had to wait (template under review), the button
  to submit later. Meta limits an approved template to one edit per 24 hours
  and 10 per 30 days.

The list of messages shows, for each WhatsApp message, where each language's
version stands at Meta (approved, under review, refused, not submitted, old
text at Meta), and a button that submits every missing language at once;
the languages Meta already has are left alone. It also counts the people
who receive the messages in each language (those with a role; no language
chosen counts as French), to know which languages to check first.

**Review the translations** (button on the list) shows, language by language,
each French text beside its translation: the messages (text and buttons) and
the short sentences sent to people (`Outgoing::SENTENCES`, kept whole by a
test). It downloads as a CSV file with an empty "Correction" column, to send
to a person who speaks the language.

Or **online**: the same page creates a personal link for one language, valid
two weeks (only its fingerprint is kept; it is shown once and can be
withdrawn). Without an account, the person sees each French text and its
translation on a page in their language, corrects them and adds a comment.
Their corrections wait on the review page: **Accept** saves a message's text
in its language tab and submits it to Meta, like a text typed there; a short
sentence is then saved in germ (`Outgoing`, setting `sentence_<language>_…`)
and replaces the one of `translations/messages.<language>.yaml`, provided it
keeps the same `%…%` values. **Refuse** drops it.

Until Meta has approved the version of a person's language (not submitted
yet, under review, paused), their WhatsApp message goes **in English, or
else in French** (Meta error 132001, 132015 or 132016: `TemplateNotInLanguage`),
with the dates in the language sent; e-mail and Telegram have no review and
always go in the person's language. The answers are understood in every
language: the buttons of each version and a few short answers ("yes",
"ja", "sí", "não"…). The text kept in Messages is the one actually sent.

The variables `{{1}}`, `{{2}}`… (first name, date, duties…) are checked for
all channels at once, as are Meta's rules: no variable at the start or at
the end, no two variables side by side, 1,024 characters at most. The
preview shows the message on each channel while it is typed. The buttons
cannot be changed: germ understands these answers. "Restore the original
text" goes back to the text shipped with the application, in the language
shown. The French texts are kept under the setting names of before the
languages (`message_rappel`…), the others with the language at the end
(`message_rappel_de`). The texts do not
name the church: religious affiliation is sensitive data.

A new channel is added with a class that implements
`App\Messaging\Channels\MessageChannel` (picked up on its own), a preview in
`templates/settings/messages/preview/<code>.html.twig`, and its sending in
`Messaging`.

### Messages by e-mail

Each person chooses in their record (**People › Schedule messages**) to
receive messages by **WhatsApp** (default), by **e-mail** or by
**Telegram**. By e-mail, they receive the same texts (reminders,
availability link, quarter services, replacement requests), without a
template to get approved or a cost per message. The e-mail goes out through
`MAILER_DSN` and `MAILER_FROM` (at OVH, sendmail's -1 return code, unreadable
for PHP although the e-mail was sent, counts as sent: see
`OvhSendmailTransport`), like the invitations.

The buttons become personal links to `/reply/…`: a random token, of which
only the fingerprint is kept. Opening the link changes nothing, because some
mail services open links to check them: the page asks to confirm with a
button. What follows is the same as by WhatsApp (withdrawal and replacement
request, first person who accepts, etc.). An e-mail address gives no access
to germ: only an admin logs in.

### Invitation to choose one's messages

In a person's record, fill in their e-mail and tick "Send an invitation to
this address…". They receive a link for them alone (`/signup/…`, valid 30
days, only the token's fingerprint is kept), where they choose their channel
among those germ can use (WhatsApp and Telegram only if they are
configured). For WhatsApp, their number and consent are required; for
Telegram, the page then gives them the button that opens the bot. They can
come back and change their choices as long as the link is valid. It is not
an account: they do not log in to germ.

### Messages written to the bot: personal links

The bot cannot answer written messages (WhatsApp or Telegram). They stay in
Messages for the coordinators, and the person receives, at most once an
hour, a reply with two personal links valid for 30 days:

- "My next services" (`/my-services/…`): their upcoming services, each with
  "I can’t". Like the reminder's button, this frees the slot, notifies the
  coordinator (alert) and offers the slot to the available people;
- "Change my settings" (`/my-account/…`): the same page as the e-mail
  invitation (channel, phone, Telegram).

Short replies ("oui", "tout est bon"…) and replies to replacement requests do
not call for these links.

By e-mail, nobody can write to the bot: **every e-mail** sent to a volunteer
(reminder, availability, replacement, plain word) carries these two links in
its footer.

### Personal calendar

Each person can subscribe their calendar (Google Calendar, iPhone, Mac,
Outlook) to their services: "My services in my calendar" section of their
"My next services" page and of their "Change my settings" page, or a link to
copy on their record in **People**.

- iCal feed `/calendar/{id}/{token}.ics`, read again by the calendar every
  few hours: services of the last two months and upcoming ones, with the
  event's time (two hours) or all day without a time. "Not confirmed yet"
  shows as tentative; a service the person withdrew from disappears.
- The link does not expire. Its token is not stored: it is a signature of the
  id and of a version (`APP_SECRET`). "Create a new link" changes the
  version: the old link stops working. Changing `APP_SECRET` breaks all the
  calendar links.

### Open sign-up

A volunteer can ask to receive the messages themselves, without an account,
in the form on the public home page ("Receive the schedule messages"
section, `/#rejoindre`; the old `/join` address leads there). They give their
name and e-mail; the request appears at the top of the People page. The admin
chooses the matching record (suggested straight away if the name is known)
or creates one, then approves: the address is saved and the invitation to
choose one's messages goes out. Refusing erases the request without writing.

The page answers the same whether the address is known or not, accepts 5
requests per hour per IP address, and keeps robots out with an invisible
field. A request not handled is erased after 90 days.

### Messages by Telegram

A third possible channel, free and without a template to get approved:

1. In Telegram, open **@BotFather**, send `/newbot`, choose a name
   ("Onésime, planning") and a username ending in `bot`.
2. Paste the token given into **Settings › Telegram** and click "Link the
   Telegram bot". germ reads the bot's name and asks Telegram to send the
   replies to `/webhook/telegram`, with a random secret checked on each call.
   The token is encrypted in the settings, like WhatsApp's.
3. In a person's record, "Create the Telegram link" gives a link
   `https://t.me/<bot>?start=…`, valid 30 days, to pass on to them. By
   opening it and pressing "Start", the person links their conversation to
   their record, and their messages go through Telegram. Writing `/stop` to
   the bot unlinks them.

The buttons ("I confirm", "I’ll replace them"…) are under the messages; a
click is only accepted from the conversation of the person the message was
sent to. A text written to the bot by a linked person arrives in the
**Messages** page (marked "Telegram"); one from an unknown conversation is
not kept.

### Development tools

With `GERM_OUTILS_DEV=1` (the case in development), the Settings page offers
**Reset the test data**: replaces quarters, schedule, people, departments and
alerts with the demo data (the same as `germ:demo`), keeps the duties, the
credentials and the Google account, and does not touch the Google Sheets.
The `admin@example.com` and `claire@example.org` accounts (password
`password`) only have this password in development; elsewhere, these records
have none, and you log in with the fallback account. On the hosting, enable
it by adding the `GERM_OUTILS_DEV` = `1` variable in the `beauvivre` GitHub
environment, then redeploying; remove it before putting real data there.

### People, roles and positions

- **First name and surname**: required to save a record, a sign-up request
  or a coordinator account. The **schedule name**, the one in the Google
  Sheet, is taken from them: the first name ("LÉA"); if it is taken, the
  first name and the initial ("LÉA D."); otherwise the full name. A record
  keeps its schedule name as long as it is one of these; if it changes, the
  old one stays among the other spellings. A record created from the Sheet or
  from a message is "to be completed" in the list: its name is suggested as
  the first name. Messages greet people by their first name; lists show the
  first name and the surname.
- **Venues and events**: each week of the Sheet (one column per Saturday)
  holds several events: Saturday morning service, Saturday afternoon,
  Sunday, Wednesday evening in Nantes, services in Nord Loire and Les
  Brouzils. An event has a venue, a day (Saturday + offset) and a section of
  the Sheet: the row that opens it ("EN SEMAINE", "MERCREDI*"); without a
  section, its rows are at the top, with the service. Under "EN SEMAINE" and
  "MERCREDI", the label row carries the dates and the names are on the row
  below.
  Each event has its record (`/fr/evenements/<id>`, from the Events table of
  Positions): name, venue, day, time, section, order. A new day or section
  forgets its positions' schedule in germ, reread at the next sync. An event
  is deleted only without positions.
- Each person has a **place of worship** (Nantes by default). They are only
  suggested, when filling as for a replacement, for duties of their roles
  whose event is in their venue. Availability, asked per Saturday, applies to
  the whole week.

- **Positions** page: add, edit or delete a task. A duty has an event, a role
  (sound, preaching…) whose name it takes, the label of its row in the Sheet
  (column B, in the event's section) and a number of people per week. Several
  duties can ask for the same role: the two "Prise de parole", in Nord Loire
  and Les Brouzils, each draw on the people of their venue who have this
  role. Sound, Slides and Video exist from the start. Duties with the same
  label share the cell: for "DIAPORAMAS PROD. VIDÉO", the first name is on
  slides, the second on video; a dash on the first line leaves slides free.
  On the next synchronisation, a new duty imports its row; the names it does
  not know go to "To check".
- **People** page: the list, 25 per page, can be filtered by name (or another
  spelling, ignoring accents) and by role. There you add, edit or delete a
  person, their other spellings, their phone, their venue and their roles,
  that is what they can do. A person placed in the Sheet without having the
  role is flagged in "To check": you add the role to them, or keep them in
  that slot without giving it. The application, for its part, refuses to take
  them as a replacement.

The phone is kept in international format and opens a WhatsApp conversation
from the list.

### Addresses and people map

A record can carry a **postal address** (three fields: number and street,
postcode, town) and **GPS coordinates**. The address can also be entered,
optionally, on the invitation page and on "Change my settings", and when a
coordinator account is created. If only the town is entered, germ asks IGN
for its postcode and fills it in if there is only one; a postcode alone
likewise gives its town. Otherwise (Nantes has four postcodes, 44470 covers
three towns), a message under the field asks to specify it. A foreign
postcode, or a service that does not answer, blocks nothing. On saving, a
new address (or an address whose GPS fields are left empty) is sent to IGN's
geocoding service (`data.geopf.fr`, Base Adresse Nationale, free and without
a key): only the address goes out, never the name. Coordinates typed or
corrected by hand win; without an address, the coordinates are erased. An
address not found, or a service that does not answer, does not prevent
saving: a message says so.

The **People** page has two views, **List** and **Map**, which keep the same
filters (name, role). The map (super admins only) places all the people of
the filter on the OpenStreetMap plan (Leaflet, copied into
`assets/vendor/leaflet`), with their name, address, roles and a link to their
record. **The church** is marked with a cross: its position comes from the
postal address in Settings (Legal information), geocoded by IGN once, then
kept as long as the address does not change (if the address starts with the
association's name, only its lines with numbers are used). The browser only
asks OpenStreetMap for the tiles shown. The map also lists the addresses
without coordinates. From a record, "see the person on the map" centres the
map on them. The old `/map` address leads there.

### Login

Only people of the **admin group** log in, on `/en/login` (`/fr/connexion` in
French), with their e-mail and password. They only get in through an
**invitation** (below), from the **Coordinators** page (button next to "Add
a person") or from the person's record ("Invite as coordinator", their
address suggested): each chooses their password, which nobody else knows.
The Coordinators page lists the admin group and the pending invitations. On
an admin's record, you change their department; "Demote to plain member" (on
their record or on the Coordinators page) takes them out of the group: their
password is erased, their sessions are closed and their invitations
cancelled; their record stays. Safeguard: a coordinator does not demote
themself (neither "Demote", nor a change of their department, nor deleting
their record, nor an invitation to their own address); another super admin
does it for them. Five failed attempts block the username for a quarter of
an hour.

### Department coordinators and super admins

An admin **without a department** is a **super admin**: they have the whole
tool, as before (existing admins remain so). An admin **attached to a
department** only fills the schedule of their duties:

- on the **Schedule**, they only see the duties of their department, and the
  alerts about them; they can "Suggest a fill", limited to these duties (even
  a forged input writes nothing else);
- they have neither People, nor Positions, nor Quarters, nor Messages, nor
  Settings, nor the quarter's actions (sync, link, unlink, prepare,
  reminders): these pages answer 403. They change their password through
  "Forgot your password?".

Departments are created, renamed and deleted on the **Positions** page
(Departments section). A duty's department is chosen on the duty; a
coordinator's, in their invitation or later on their record (Admin group). A
department that still has coordinators cannot be deleted: without a
department, they would become super admins. Deleting a department cancels
the pending invitations to it, and its duties no longer have a department
(only super admins fill them). Changing a coordinator's department closes
their sessions. The `admin` fallback account is a super admin. The
departments created are also offered for column A of blank Google Sheets
(Settings).

**Invite a coordinator** (at the bottom of the People page, or on their
record): enter their e-mail, and possibly their record if they already have
one. They receive a link for them alone, single-use and valid 24 hours, to
create their account: they choose their password (and their name, if the
record is new) and join the admin group. Pending invitations are cancelled
from the same page; sending one again makes the previous one unusable.

**Forgot your password?** on the login page sends an admin an e-mail with a
single-use link, valid for an hour (3 e-mails per hour at most; nothing is
sent, nor reported, for an unknown address). In production, e-mails go out
through OVH's `mail()` function; for an SMTP server, add the `MAILER_DSN`
secret (for instance `smtp://address:password@ssl0.ovh.net:465`) in the
`beauvivre` GitHub environment. The sender address is the `MAILER_FROM`
variable (`germ@beauvivre.fr` by default).

The `admin` fallback account (whose password's hash is
`GERM_ADMIN_PASSWORD_HASH`) always works on the same form: to create the
first admin, or if nobody remembers their password any more.

### Unlinking a quarter from its Google Sheet

At the bottom of the Schedule page, **Unlink this schedule from its Google
Sheet**: the schedule stays in germ as it is (reminders, confirmations,
replacements, automatic filling included), but germ no longer reads the file
and writes nothing to it any more. The file is not deleted. The quarter keeps
its dates: no other quarter can be created on the same period.

An unlinked quarter can then be **linked to another Google Sheet**, in the
same place on the Schedule page: the chosen file is read entirely and becomes
the schedule's source (its content replaces germ's schedule; Saturdays
missing from the file disappear). If the file cannot be read, or if its
dates are those of another quarter, nothing changes. The quarter after an
unlinked quarter is created as a blank Google Sheet, from the Quarters page.

### Next quarter

On a quarter's Schedule page, **Prepare …** creates the next quarter's
Google Sheet (for instance `PLANNING-2027-T2-AVRIL-MAI-JUIN`). The button
appears two months before that quarter starts; at any time, the Quarters
page also offers **Take over …** the previous quarter (if it is linked), next
to "Create a blank Google Sheet":

- same layout, same coordinators (column A) and same labels (column B);
- title "PLANNING AVRIL MAI JUIN 2027";
- the new quarter's Saturdays (a column is added or removed if there are 13
  or 14), and the week's date rows (Sunday, Wednesday…) realigned the same
  way;
- grid emptied under the Saturdays, merged cells of the grid undone; the
  background colours are kept, to be reviewed by hand;
- footer kept as it is (school holidays to update).

Without a starting quarter, the Quarters page offers **Create a blank Google
Sheet** for the next calendar quarter that does not have one yet: the
schedule's usual layout (`src/Planning/Quarter/BlankTemplate.php`), the dates
and an empty grid. The department of each row (column A) is chosen on the
**Settings** page. The church's name and the footer's contact details are
not in this public repository: they must be entered once in the Sheet, then
**Prepare …** takes them over each quarter. The Sheet never creates people:
create them in germ first, otherwise their names are flagged in "To check".

In both cases, the file is created at the root of the connected account's
Google Drive and is shared with nobody: it must be filed and shared with the
coordinators (that avoids asking for access to the whole Drive).

The permission asked for (`drive.file`) only gives access to the files chosen
in the picker and to those germ creates. Google does not class it among the
sensitive permissions, which avoids its verification procedure. A Sheet
linked before this change (`spreadsheets` permission) must be chosen again in
the picker after reconnecting.

## Automatic quarter preparation

The hourly task also runs the steps that prepare the **next quarter**, on
dates counted from its first day (1 January, April, July or October):

| Due | Step | State |
|---|---|---|
| D-90 | create the Google Sheet (copy of the previous quarter if it is linked, otherwise blank); an alert and an e-mail to the admins give its link, to file in the Drive and share | programmed |
| D-30 | send (WhatsApp, e-mail or Telegram) each volunteer the link to their availability | programmed |
| D-15 | fill the schedule with the availability (no answer: available) and write it to the Google Sheet; the slots left empty are flagged | programmed |
| D-15 | send each placed person their services for the quarter, with "All good" and a link to their availability | programmed |

- Each step is only done once. Its state (done, error, date passed) is shown
  on the **Quarters** page, with a button to run it by hand.
- A missed step (hourly task stopped) is caught up for 7 days; beyond that, it
  waits for a coordinator to run it.
- A step in error stops the following ones and is run again on each pass; the
  error is also shown in Settings › Hourly task. On the Quarters page, it is
  written in the reader's language (only the words of Meta or Google stay
  as they came).
- The automation is **suspended by default**: turn it on on the Quarters
  page. It also controls the automatic reminders.
- A single Google Sheet per period: a Sheet whose dates are already those of
  another quarter is not linked.

### Quarter services (D-15)

`services_du_trimestre` template, to submit from **Settings › Assistant
messages › Quarter services**: the list of the person's services, a "My
availability" link button and an "All good" button.

- "All good" (or "oui", "ok") confirms all their upcoming slots of the
  quarter.
- A person placed nowhere receives nothing.
- If they then say they are "not available" on a Saturday where they are
  placed, it is a withdrawal: the coordinator is notified and the slot is
  offered to the available people (see Replacements).

### Automatic reminders (D-14 and D-3)

With the automation on, the hourly task reminds each person on duty **14
days**, then **3 days** before, between 9 am and 8 pm (Paris time), with the
`rappel_planning` template. A reminder already sent since the due date, even
by hand, is enough; a refused send is tried again the next day. A person who
withdrew is not reminded.

### Thanks for the quarter (D-3 before the next one)

Three days before a quarter ends, each person who served in it receives a word
of thanks with their number of services, in their language and on their
channel: `merci_trimestre` template, to submit from **Settings › Assistant
messages › Thanks for the quarter**. Whoever did not serve receives nothing;
run again, the step does not write twice to the same person. Meta may file
this template as *Marketing* rather than *Utility*.

## Availability

Each volunteer answers for each Saturday **Available**, **Not available** or
**I don't know yet**, on a public page, through a **personal link**
(`/availability/<token>`) valid until the end of the quarter. Without an
answer, they are counted available every Saturday.

- Automatic filling never puts someone on a "not available" Saturday, and
  only puts them on an "I don't know yet" Saturday if nobody else fits.
  Replacement requests can go to people not yet sure: they answer "Not this
  time".

- **Quarters › Availability for …** page: who has answered, the unavailable
  Saturdays, the number of free people per Saturday, and for each person
  **Create a link** (shown only once, to send) or **Revoke**.
- Only the token's SHA-256 fingerprint is in the database. After 30 invalid
  links in ten minutes, an IP address is blocked (429).
- Links and answers are erased a year after the end of the quarter.
- **At D-30**, each volunteer (a person with at least one role) receives
  their link by WhatsApp: `lien_disponibilites` template, with a "My
  availability" button, to submit to Meta from **Settings › Assistant
  messages › Availability link**. The "Link by WhatsApp" column of the
  follow-up shows where each send stands.
- Without a number or consent, or if WhatsApp refuses: an alert lists them, to
  create a link for them by hand. If no send goes through (template not yet
  approved), the step stays in error and is run again every hour; run again,
  it does not write twice to the same person.

## Replacements

When someone answers "I’m no longer available" (or "I can’t") to a reminder,
or says they are unavailable on their page after being placed, germ offers
the slot by WhatsApp to all the people of their venue who have the role, are
available that Saturday (no answer: yes), are not already on duty there and
have given their number and consent.

- Message: `demande_remplacement` template, to submit to Meta from
  **Settings › Assistant messages › Replacement request**, with the
  "I’ll replace them" and "Not this time" buttons.
- The first who accepts takes the slot, in germ and in the Google Sheet; they
  receive a confirmation, the others a thank-you. A late volunteer is thanked
  too.
- Without a volunteer after 48 hours, or on the eve of the Saturday at 8 pm,
  the hourly task closes the request and notifies the coordinator (alert).
- Each step leaves an alert on the Schedule page.

## Exchanges between volunteers

On their services page (`/fr/mes-services/<token>`), a volunteer can **offer an
exchange** of one of their services against a colleague’s: same role both
ways, each free and available on the other’s Saturday, the colleague
reachable. The colleague receives the `proposition_echange` template (to
submit from **Settings › Assistant messages › Exchange of services**) whose
"See the exchange" button opens their own services page, where they
**accept** or say **Not this time**.

- Accepted, both services change hands in germ and in the Google Sheet, as
  confirmed; the coordinator gets an alert and the person who offered a
  message. If the Sheet changed in the meantime, the alert asks to do it by
  hand.
- One offer at a time per service; the person who offered can cancel it. An
  offer whose services have changed, or whose Saturday has passed, is
  cancelled on its own.

## Views for the coordinators

From the Schedule page:

- **Balance of the services** (`/fr/planning/repartition`): per quarter, the
  services of each person by position, the previous quarter and the
  Saturdays they said they were available. *A lot* marks who carries much
  more than the average, *never called* the available people with no
  service. The automatic filling already favours those who served the least
  over the previous 91 days.
- **Who answers** (`/fr/planning/reponses`): the answers to the availability
  requests of the last 4 quarters and to the reminders of the last 6 months;
  first the people who cannot be reached (no number, no consent, last
  message not delivered), then those silent on the last two requests.
- **Print or share** (`/fr/planning/imprimer`): the schedule of a month or a
  quarter, A4 landscape, first names only. A super admin can create a
  **shared link** (`/fr/planning-partage/<token>`), read-only, first names
  only, with the coming weeks, not indexed. Off by default; only its
  fingerprint is stored; a new link stops the old one, **Stop sharing**
  closes it (404). Whoever has the link can open it: share it only with the
  group.

- **History** (`/fr/historique`, super admins; also from a person's record):
  each change of a slot, the latest 200 first, filtered by quarter or name:
  the name before and after, or the answer before and after, and who made
  it, where: a coordinator on the schedule, a program through the API, the
  volunteer with a reply (button, link, page), a replacement, a swap (the
  colleague who accepted), the Google Sheet (read at a sync), or the
  automatic filling. The first import of a quarter or a position, the notes
  and the demo data are not changes. Names are copied, so the history stays
  readable after a deletion; it goes with its quarter. Recorded by a Doctrine
  listener (`App\Planning\History\Recorder`) in the flush of the change;
  the code of a volunteer's action says so with `ChangeContext::during()`.

The first three views keep to the department of a department coordinator.

## API

A JSON API under `/api/v1` gives the schedule to a script or an application
(dashboard, mobile app), without going through the pages. A token reads; a
token with the write right can also fill the schedule.

- **Tokens**: each coordinator creates their tokens on the "API access
  tokens" page (`/en/api-tokens`, linked from Settings, or their name at the
  top of the page for a department coordinator). A token has a name and a
  lifetime (30 days, 3 months, 1 year), and the "Also allow writing" box
  (unticked by default); it is shown only once, only its fingerprint is kept;
  it is revoked with a click. The fallback account has none.
- **Rights**: those of the holder. A super admin reads everything; a
  department coordinator reads the duties of their department and their
  schedule, not the people's records. A holder who is demoted, or without a
  password, loses access.
- **Call**: `curl -H "Authorization: Bearer germ_…" https://…/api/v1/schedule`.
  Answer `{"data": …}`, errors `{"error": {"code", "message"}}` (400, 401,
  403, 404, 405, 409, 410, 422, 429). The API is in English: its old French
  addresses (`/api/v1/planning`…) answer 410, giving the new one. 120
  requests per minute per token. No session or cookie.
- **Reading**: `me`, `me/services`, `quarters`, `schedule` (filters
  `quarter`, `duty`, `from`, `to`), `duties`, `roles`, `events`, `venues`,
  `departments`, `people` (50 per page, filters `name`, `role`). A person's
  phone, e-mail and address only come out when asked for:
  `?fields=contact,address`.
- **Writing** (write token, JSON body):
  - `POST /schedule/assignments` `{"date", "duty_id", "person_id"}`: places a
    person who has the role in a free slot (201);
  - `PUT /schedule/assignments/{id}/person` `{"person_id", "status"?}`:
    replaces the person in a slot;
  - `PUT /schedule/assignments/{id}/status` `{"status"}`: `confirmed`,
    `refused` or `planned`. A withdrawal does as the person's answer would:
    alert, and the slot offered to the available people;
  - `POST /schedule/assignments/{id}/replacement`: asks for a replacement
    (202, `people_reached`);
  - `PATCH /people/{id}` (super admins): `first_name`, `last_name`, `phone`,
    `whatsapp_consent`, `email`, `channel`, `roles`, `venue_id`, `address`
    `{street, postcode, town}`. The admin group and the department cannot be
    changed through the API.

  The Google Sheet is written by the same code as the pages: a cell changed
  in the Sheet in the meantime is not overwritten (409, and an alert). A
  refused input answers 422 with each field's message (`error.fields`), in
  English like the whole API. A department coordinator only writes their
  duties.
- **Documentation**: OpenAPI 3.1 on `/api/v1/doc` (public), written in
  `config/api/openapi.yaml`. What comes out of each object is chosen field by
  field in `src/Api/Output.php`: no entity is serialised as it is.
  A test checks that every route is documented.

## Controllers

`src/Controller` is split by who can reach a page:

- `Public/`: pages open without an account (home, sign-up request, login,
  language, legal pages, forgotten password) and the addresses called by
  other services (WhatsApp and Telegram webhooks, deployment migrations,
  each with its own secret).
- `Token/`: pages whose address holds a personal token (services,
  availability, replies, sign-up, invitation, new password, calendar feed,
  translation review, shared schedule). They use the `PrivatePage` trait: no
  indexing, no cache, no referrer.
- `Admin/`: pages behind the login (coordinators and super admins).
- `Api/`: the JSON API, one controller per entity, on the abstract
  `ApiController` (JSON body, write right, filters, scope).

Logout stays with login in `Public/LoginController`: the firewall handles it.

## Interface

The interface relies on [ALPS](https://alps.adventist.io), the Adventist Church's design system (campfire theme, copied into `public/alps`, not to be modified).

- **Layout** (`templates/base.html.twig`): the ALPS 7-column grid. The content takes the first 6 (`l-wrap__content`): site header (`c-header`), content, footer (`c-footer`). The 7th is the Sabbath column (`l-sabbath`), with the Church's symbol, unchanged, which leads to the public page. Each page starts with `<twig:PageHeader>`: a `c-page-header__simple` banner (kicker, title, introduction), then the breadcrumb and the actions, then the flash messages. On a phone, the "Menu" button opens ALPS's navigation drawer (`c-drawer`); Escape closes it. Without JavaScript, the header's menu stays shown. The public pages (`public.html.twig`: home page, personal pages, privacy) follow the same grid, without a menu. The grid is capped at 2000 px and its columns are marked with a light rule (ALPS computes them over the whole screen width); blocks sit on them: text and forms over 4 columns, tables over 6, cards and schedule events in thirds. On a large screen, People (filters), Quarters (schedules, Google account) and Settings (contents) keep a side that is always visible in the last 2 columns. The records (person, position, event, message) put the record in the first 4 columns and what is around it in the last 2; on a phone, the record first, then its side, "Save", and the deletion.

- **ALPS components** (`templates/components/Alps/`): all the markup taken from ALPS is there, one component per element, and only there: `Alps:Button` (atoms/buttons, `o-button`), `Alps:Kicker` (`o-kicker`), `Alps:Breadcrumb` (`c-breadcrumbs`, parent pages then the current page), `Alps:Pagination` (`pagination`), `Alps:SiteHeader`, `Alps:AccountLink`, `Alps:MenuLink`, `Alps:LanguageChoice` and `Alps:ThemeToggle` (organisms/global/header, `c-header`). Each says at the top where it comes from in the ALPS repository and its version: to follow a new ALPS version, update `public/alps` then these files. Outside this folder, the pages only use ALPS's utility classes (`u-…`, `l-container`).
- **germ components** (`templates/components/`, Symfony UX Twig Component): `PageHeader`, `Section`, `Accordion`, `Form`, `Field`, `Checkbox`, `Alert`, `Badge`, `Empty`, `Actions`, `Card`, `SheetChoice`, `MetaStatus`, with germ's classes (`g-…`); they rely on the ALPS components. A page is written with them, for instance `<twig:Section id="ajout" title="Link a quarter">…</twig:Section>`.
- **Styles**: `assets/styles/germ.css`, with the theme's colours in variables (`--g-…`).
- **JavaScript**: Stimulus controllers in `assets/controllers/` (phone navigation drawer, "Expand all", confirmation, copying a link, message preview, template state at Meta, Google Drive picker, map, home page demo). The pages stay usable without JavaScript.
- **AssetMapper** serves these files without a build step in development. Stimulus is copied into `assets/vendor/`: nothing is downloaded at deployment. The deployment runs `php bin/console asset-map:compile`, which writes `public/assets/` (ignored by git).

## Translation

The interface exists in French, English, German, Spanish and Portuguese
(Symfony's Translation component). Data (names, duties, quarters, texts of
the messages sent to people) is not translated.

- **Language**: that of the `langue` cookie if the person has chosen it,
  otherwise the language of the address, otherwise the browser's preferred
  language among the five, otherwise English (`src/Language/`). The switcher (`<twig:Alps:LanguageChoice />`, the
  "Language" entry with a submenu in ALPS's secondary navigation) is on the
  public pages and the login pages; it goes through `/fr/langue/{code}` (`/en/language/{code}`…), which
  sets the cookie (one year) and goes back to the page, at its address in that
  language. The administration pages follow the same choice.
- **Addresses**: each page has one per language, starting with it, with
  translated words (`/fr/mes-services/…`, `/en/my-services/…`,
  `/de/personen`, `/es/personas`); the address's language is a choice. `/`
  goes to the home page in the visitor's language (cookie, otherwise browser,
  otherwise English). The French addresses of before, without `/fr`, are
  redirected permanently to the same page in the visitor's language (308 for
  a form, which keeps its data): links already sent by WhatsApp, e-mail or
  Telegram, and calendar subscriptions, keep working
  (`src/Language/AddressWithoutLanguage.php`). When the cookie says another
  language, a page requested with GET is redirected to its address in that
  language. Generated links follow the page's language; those
  in e-mails and Telegram, the person's language. Keeping a single address:
  the webhooks (Meta, Telegram), the Google callback (`/google/retour`),
  `/_deploiement/migrations` and the API. The link buttons of WhatsApp
  templates approved before `/fr` keep their address at Meta, redirected. Rights
  (`access_control`) are given by route name, for the five addresses at once.
- **Keys**: the English text. In a template, `{{ 'Save'|trans }}`; with a
  variable, `{{ 'Hello %name%.'|trans({'%name%': name}) }}`; a plural,
  `'{1} %count% person|]1,Inf[ %count% people'|trans({'%count%': n})`. The
  components (`PageHeader`, `Section`, `Field`, `Card`…) translate their
  titles and labels themselves. Two French forms of the same English text
  (informal on the personal pages, formal in the administration) have two
  keys: the formal one ends with "(formal)".
- **Catalogues**: `translations/messages.{fr,en,de,es,pt}.yaml`, with the same
  keys. A key missing from a catalogue shows in English. After adding a text,
  `php bin/console debug:translation fr --only-missing` lists what is
  missing. `LanguageTest` checks that each translation keeps its key's
  variables and markup, and that the five catalogues have the same keys.
  `Translatable::french()` gives a key's French text without the translator
  (logs, exception messages).
- **Message contents**: the assistant's original texts and their buttons
  are written in French in the code (`Reminders::TEXT`…); their translation
  is found through `FrenchContent`, which gives the key of a French text.
  `Templates::template($code, $language)` gives a message in a language. The
  short sentences sent to a person (thanks, confirmations, e-mail subjects,
  calendar) are ordinary keys, translated in their language by `Outgoing`;
  dates and quarters are written in it (`MessageLanguage`).
- **Each person's language** (`Person::language`, null: French): it is
  remembered when the person chooses a language with the switcher on their
  personal pages (availability, settings, services, reply), or, without a
  choice, that of their browser when they answer there; a sign-up request
  keeps the page's language, and the creation of a coordinator account that
  of its form. It can also be chosen on the record ("E-mail language"). Their
  personal pages open in this language when the browser has no choice, and
  their e-mails go out in this language (`InLanguage`), whatever the language
  of the coordinator who sends them: invitation to choose one's messages,
  invitation as coordinator. The "forgot your password" e-mail goes out in
  the language of the page where it is asked for. The assistant's messages
  (reminders, availability, services, replacements, replies) go out in it
  too, on every channel, with the WhatsApp fallback described under
  "Assistant messages".
- **Coordinators' alerts** ("To check" on the Schedule page) keep their
  English key and values (`App\Planning\Alerts`): each coordinator reads
  them in the page's language, with the dates and quarters written in it.
  Their French text is kept too (`Alert::getMessage()`, for logs and the
  alerts of before). The e-mail announcing a new Google Sheet goes out in
  each admin's language. The summaries of the quarter's automatic steps
  (Quarters page) are kept the same way (`App\Planning\Cycle\Summary`) and
  read in the page's language; the hourly task's log stays in French.
- **Adding a language**: its code in `enabled_locales`
  (`config/packages/translation.yaml`), in `Languages::NAMES` and in
  `LanguageController`'s route, its address in each `#[Route]`, then its
  catalogue.
- The tests send `Accept-Language: fr`: otherwise Symfony's test client sends
  English.

## Dark theme

The application follows the system setting (`prefers-color-scheme`): in dark
mode, `templates/_dark_theme.html.twig` puts ALPS's `u-theme--dark` class on
`<body>`, which darkens its components, and `assets/styles/germ.css` gives
germ's colours (`--g-*` variables) their dark values. A new colour is
therefore written with a variable. The home page's fake phone keeps its light
screen.

The moon (or the sun) in the header switches from one to the other
(`assets/controllers/theme_controller.js`). The `germ_theme` cookie only keeps
a choice contrary to the browser's preference: choosing dark mode when the
browser is in light sets `germ_theme=dark`, going back to light erases it, and
the page follows the system again (likewise, the other way round, with
`light`).

## WhatsApp and Telegram demo

When someone the schedule does not know writes to the WhatsApp number, or
opens or writes to the Telegram bot without their personal link, the assistant
answers once a day (`App\Whatsapp\DemoTour`): who it is, the link to the home
page, and a "See a demo" button. The demo then plays, as the invented
volunteer Camille, the classic messages: availability, services of the
quarter, reminder, replacement request, free message. It ends with a "Sign up" link to the
sign-up form of the home page (`/fr#rejoindre`). Each one comes with reply
buttons (interactive messages, allowed within the 24 hours after a message
from the person) and links to the demo pages of the application (`/fr/demo/…`,
`App\Controller\Public\DemoController`): the real availability, "my services"
and settings pages, built in memory. Their forms answer as the real ones do,
but nothing is saved, nothing is sent and no address is looked up. The taps on
the demo buttons are not recorded either; the first message of someone
unknown still is, for the coordinators. The language follows the country code
of the number on WhatsApp, the language of the app on Telegram (English
otherwise). On Telegram, the links are buttons that open the page.

## Tests

```bash
php bin/phpunit
```

Each test starts from the starting positions alone (`App\Tests\Support\EmptyDatabase`):
the schema is built once per run, then each test empties the tables (and
starts the ids again at 1) instead of rebuilding them, which takes 3 ms instead
of about 900. The whole suite runs in under two minutes; in the CI, MySQL
keeps its data in memory.

### Code style and static analysis

The CI's `quality` job runs both; the deployment waits for it.

```bash
vendor/bin/php-cs-fixer fix
```

Symfony's rules (`.php-cs-fixer.dist.php`); `check --diff` only shows what
would change.

```bash
php bin/console cache:warmup --env=test && vendor/bin/phpstan analyse
```

PHPStan at the highest level (`phpstan.dist.neon`), with the Symfony,
Doctrine and PHPUnit extensions, with no baseline: the code and the tests have
no error, and new code adds none. Data from other services (Meta, Google, IGN,
Telegram, JSON settings) is read through `App\Support\Values`, which gives the
type expected or a default. In the tests, `App\Tests\Support\Given` checks
what a test takes as given (an entity found, an e-mail sent, a value of decoded
JSON that is text) and fails at once with a clear message when it is not so.

### End to end and accessibility

`e2e/` plays the public pages in a real browser with
[Playwright](https://playwright.dev), on desktop and on phone: the home page
(language choice, demo, sign-up request), the privacy policy and the
personal link pages (settings, availability, my services). Before each
scenario, `e2e/prepare.php` resets the `germ_e2e` database with invented
data; PHP's built-in server serves the application in dev.

`e2e/tests/accessibility.spec.js` checks with [axe](https://github.com/dequelabs/axe-core)
(WCAG 2.1 A and AA) the public pages, the personal pages and the pages
behind the login (schedule, quarters, people, positions, events, history,
settings, messages and one record of each), on desktop, on phone and in the
dark theme. For the login, `prepare.php` creates a super admin whose
password is drawn for each run. A failure lists each rule broken, with its
elements and, for a contrast, the colours and the ratio. ALPS's orange, red
and gray used as text are darkened in `germ.css` (`--g-orange-text`,
`--g-ok`, `u-color--error`, `u-color--gray`) to reach 4.5:1 on germ's light
backgrounds; the fills keep ALPS's orange.

```bash
mysql -uroot -e "CREATE DATABASE germ_e2e; GRANT ALL ON germ_e2e.* TO 'germ'@'localhost'"
```

```bash
cd e2e && npm ci && npx playwright install chromium
```

```bash
npx playwright test
```

Another database is given by `E2E_DATABASE_URL`, another port by `E2E_PORT`.
The CI runs them in the `e2e` job; the deployment waits for them to pass.
