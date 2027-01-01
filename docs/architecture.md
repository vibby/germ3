# germ architecture

Decisions taken for the first version (V1: sound, projection and video of the
Saturday morning service).

## Technical stack

- **Symfony 7.4** (LTS), PHP 8.2 or later; PHP 8.3 in development and in test.
- **Twig** for the interface, with the Adventist Church's ALPS design system
  (github.com/adventistchurch/alps, version 3.12.2, campfire theme) copied into
  `public/alps/` and served by the application, without a CDN: the pages use
  its classes (`o-button`, `u-spacing`, `u-font--…`, `l-container`…) and
  `assets/styles/germ.css` only keeps what ALPS lacks (germ's mark, schedule
  badges, WhatsApp conversation, tables, rows). `assets/styles/polices.css` for
  Noto Sans and Noto Serif, served from `assets/fonts/` (OFL licence) without
  calling Google Fonts. The Adventist symbol is in
  `templates/home/_symbol.svg.twig`. Stimulus controllers, no JavaScript
  framework.
- **MySQL 8.4** through Doctrine: the database that comes with the OVH
  hosting, and a container of the same version in development and in the CI.
  A database rather than a JSON file because several writes can arrive at the
  same time (WhatsApp reply, agent, coordinator) and the allocation rule is
  written in one query. MySQL rather than SQLite because SQLite advises against
  network file systems, likely on shared hosting, and the OVH database is
  backed up by the host.

## Data: who holds what

| Data | Where | Why |
| --- | --- | --- |
| Who is placed in which slot, on which Saturday | the quarter's **Google Sheet** | coordinators edit it as they do today |
| People, duties and who can hold which duty | MySQL | People and Positions pages |
| Statuses (confirmed, no answer, replaced) | MySQL | they do not exist in the Sheet |
| Availability, service history | MySQL | |
| WhatsApp numbers, people's consent | MySQL | personal data, kept out of the Sheet |
| Log of messages and replacements | MySQL | traceability |

## Synchronisation with Google Sheets

- **One file per quarter**, in a Drive folder. When the next quarter is
  prepared, the application creates the new file by copying the last one.
- **Only coordinators edit the Sheet.**
- **Access**: OAuth with the Google account of the files' owner (permission
  given once from the Settings page, refresh token kept in the database,
  access token cached for 50 minutes). A service account probably has no
  Drive space of its own and could not create the quarterly files in a
  personal Drive. Scope asked for: `drive.file`, which only reaches the files
  chosen in the picker and those germ creates.
- **Code**: `src/Planning/Grid/` reads the grid (taken from the Python import),
  `src/Planning/Sync/Synchronizer.php` does the synchronisation, `src/Google/`
  talks to the API, `src/Planning/Quarter/` prepares the next quarter's Sheet
  (creating a file and copying the sheet; it neither files it in a folder nor
  shares it). The tests use a fake Sheet in memory
  (`tests/Support/FakeSheets.php`).
- **Names**: compared ignoring accents ("Célestin" = "Celestin"), as MySQL
  does. A variant met is kept as an alias.
- **Lookup**: rows by their label ("SONORISATION"), columns by their date,
  never by their position. The application only reads and writes the rows of
  the duties defined on the Positions page (at the start, Sound and Slides /
  video).
- **Sheet → application**: the application keeps a copy of each cell as of the
  last synchronisation. A different cell = a coordinator's change, saved as
  such (the new person receives the request, the old one is notified). An
  unknown name is flagged, never created automatically: the coordinator
  creates the person or links the name to another one.
- **Application → Sheet**: the agent only writes a cell if it is still
  identical to the copy. Otherwise, the human change wins and the coordinator
  is notified.
- **Trigger**: today, the hourly task, the "Sync" button, and a reread before
  each write by the agent. Shared hosting only runs a scheduled task once an
  hour; **to do**: Drive API notifications to `/webhook/drive` to react to a
  change straight away, the hourly task renewing the subscription.

## WhatsApp webhook

- `GET /webhook/whatsapp` answers Meta's challenge if the verification token
  is the right one; `POST` receives messages and delivery states.
- An address without an account: each `POST` must carry `X-Hub-Signature-256`,
  computed over the raw body with the Meta app's secret key. Otherwise, 403.
- Meta may repeat or shuffle notifications: a message is unique by id, and a
  state never goes backwards.
- **Replies** (`src/Whatsapp/Replies.php`): the reminder's buttons and a few
  exact short replies, nothing else. The quoted reminder gives the person and
  the Saturday; without it, there must be a single upcoming Saturday reminded
  and a number that is not shared. The last written reply wins. It changes the
  status in the database, never the Sheet; a withdrawal creates an alert and
  offers the slot to the available people (`src/Whatsapp/Replacements.php`).

## Message texts

- Each assistant message has one text for every channel (Settings ›
  Assistant messages). For WhatsApp, it is submitted to Meta as a template;
  Meta is authoritative, and the database keeps the last text read or
  submitted, for the preview and the reminders' history.
- The variables `{{1}}`, `{{2}}`… and the buttons are fixed: sending and
  understanding the replies depend on them.

## Test hosting: OVH Perso

- `https://germ.beauvivre.fr`, multisite pointing to the `germ/public` folder.
- PHP chosen by `.ovhconfig`. HTTPS forced by `public/.htaccess`.
- **No SSH**: deployment by FTP from GitHub Actions, dependencies prepared by
  the CI. Each version has its own cache folder (`REVISION`, see
  `src/Kernel.php`), since the cache cannot be cleared.
- **No permanent process**: everything happens during requests (WhatsApp and
  Telegram webhooks) or in the hourly task.
- **Migrations without SSH**: after the FTP upload, the CI calls
  `POST /_deploiement/migrations` with the `X-Deploiement-Jeton` header.
  Without a valid token (32 characters or more), the address answers 404.
- **Hourly task**: `bin/cron.php` runs `germ:synchroniser`, which also erases
  WhatsApp messages older than a year.
- The test version is protected by an account. Invented data, or real members
  of the technical team only with their consent.
