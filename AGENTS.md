# AGENTS.md — Mappa del progetto per agenti AI

> Questo documento è la **fonte di verità** per qualsiasi agente AI (Claude Code, Codex, Cursor, ecc.) che lavora su questo repository.
> Mantienilo aggiornato a ogni modifica strutturale, ogni nuova fase completata, ogni nuova convenzione introdotta.

Ultimo aggiornamento: **2026-12-27**
Fase corrente: **nessuna in corso** — prossimi candidati nella coda «Da fare» di §7

---

## 1. Visione

Web application personale per la gestione delle finanze:
- Tracking conti, transazioni, categorie
- Budget mensili e transazioni ricorrenti
- Dashboard con report e grafici
- Import/Export (CSV estratti conto)

Uso single-tenant (un utente principale), ma con multi-user scoping già a livello di dati.

## 2. Stack tecnologico

| Componente | Tecnologia | Versione |
|------------|------------|----------|
| Backend API | Laravel | 13.x |
| Auth | Laravel Sanctum (SPA cookie) | — |
| Frontend | Vue 3 + TypeScript | — |
| Build frontend | Vite | — |
| Test frontend | Vitest (devDependency, `npm test`) | 5.x |
| State management | Pinia | — |
| Router | Vue Router | — |
| CSS | TailwindCSS (plugin `@tailwindcss/vite`, config CSS-first in `src/style.css`) | 4.x |
| DB | MySQL | 8.4 |
| Cache/Queue | Redis | 7 |
| Notifiche push | laravel-notification-channels/webpush (su minishlink/web-push) | 13.x |
| 2FA (TOTP + QR) | pragmarx/google2fa + bacon/bacon-qr-code (no Fortify) | 9.x / 3.x |
| Web server | Nginx | 1.30.7 (Alpine, patch fissata: CVE-2026-123007, CVE-2026-123633) |
| PHP runtime | PHP-FPM | 8.5.13 (Alpine, dev, prod e CI allineati). Da 8.5 OPcache è integrato: non va in `docker-php-ext-install` |
| Node runtime | Node | 24 LTS (Alpine) |
| Orchestrazione | Docker Compose | v2 |

## 3. Struttura del repository

```
Finance/
├── AGENTS.md              # ← questo file (mappa per AI)
├── CLAUDE.md              # ← istruzioni specifiche per Claude Code
├── README.md              # documentazione utente
├── Makefile               # comandi shortcut
├── docker-compose.yml     # orchestrazione servizi
├── .env.example           # template variabili host
├── .env                   # variabili reali (gitignored)
├── .gitignore
│
├── backend/               # progetto Laravel 13
│   ├── app/Models/        # User, Account, Category, Transaction, Budget, RecurringTransaction, Tag, CategorizationRule, SavingsGoal, ExchangeRate, InvestmentHolding, InvestmentTransaction, OmiQuotation, Scenario, ScenarioItem, Invitation
│   │   ├── Concerns/      # BelongsToUser (trait: global scope + autofill user_id)
│   │   └── Scopes/        # UserScope (global scope su Auth::id())
│   ├── app/Http/
│   │   ├── Controllers/        # Account, Category, Tag, Transaction, Budget, RecurringTransaction, CategorizationRule, SavingsGoal, ExchangeRate, InvestmentHolding, InvestmentTransaction (nested su holding), Investment (overview), OmiQuotation (import e ricerca zone OMI), Notification, NotificationPreference, Scenario, ScenarioItem (nested), Invitation (solo admin)
│   │   ├── Controllers/Auth/   # AuthController (register/login/logout/me, forgot/reset password, updatePassword, updatePreferences)
│   │   ├── Requests/Auth/      # Register, Login (con throttle), ForgotPassword, ResetPassword, UpdatePassword
│   │   ├── Requests/Account/   # Store/UpdateAccountRequest
│   │   ├── Requests/Category/  # Store/UpdateCategoryRequest (validazione parent_id + ciclo)
│   │   ├── Requests/Tag/       # Store/UpdateTagRequest (unique per user)
│   │   ├── Requests/Transaction/  # Store/UpdateTransactionRequest (transfer rules, owned-by-user)
│   │   ├── Requests/Budget/    # Store/UpdateBudgetRequest (unique categoria/anno/mese)
│   │   ├── Requests/RecurringTransaction/  # Store/UpdateRecurringTransactionRequest (transfer + cadence)
│   │   ├── Requests/CategorizationRule/    # Store/UpdateCategorizationRuleRequest (validazione regex)
│   │   ├── Requests/SavingsGoal/  # Store/Update SavingsGoalRequest
│   │   └── Resources/          # UserResource + Account/Category/Tag/Transaction/Budget/RecurringTransaction/CategorizationRule/SavingsGoal/InvitationResource
│   ├── app/Services/           # RecurringTransactionRunner, CategorizationRuleMatcher, CategorizationRuleApplier, BulkTransactionUpdater, BudgetAlertService, SavingsGoalProgressService, ExchangeRateProvider, CurrencyConverter, ReportService, ExpenseForecastService, InvestmentService, HoldingPositionRecalculator, InvestmentHistoryService, InvestmentPriceFetcher, InvestmentPriceResolver, NotificationScanner, TransactionImportService, TransactionExportService, OmiImportService, RealEstateIndex
│   │   ├── Import/             # ImportReader (abstract) + CsvReader/OfxReader/QifReader + ImportReaderFactory
│   │   └── Prices/             # PriceProvider (interfaccia) + Yahoo/CoinGecko/BorsaItaliana/Teleborsa/IstatHousePriceProvider + YahooSymbolLookup
│   ├── app/Notifications/  # BudgetThresholdNotification, SavingsGoalRiskNotification, InvitationNotification (+ Contracts/Dedupable)
│   ├── app/Console/Commands/   # RunRecurringTransactions (`recurring:run`), ApplyCategorizationRules (`rules:apply`), FetchExchangeRates (`exchange-rates:fetch`), FetchInstrumentPrices (`prices:fetch`), BackfillInstrumentPrices (`prices:backfill`), ScanNotifications (`notifications:scan`), SetAdmin (`user:admin`), DisableTwoFactor (`user:two-factor-disable`)
│   ├── app/Policies/      # OwnedByUserPolicy + per-model policies
│   ├── app/Support/       # FinancialMonth (confini del "mese finanziario", vedi §6), BusinessDay (giorni lavorativi e festivi per nazione), Cadence (scadenza successiva di ricorrenti e scenari), SecurityLog (registro di sicurezza), TransactionFilter (filtri dell'elenco transazioni, condivisi con i totali)
│   ├── database/migrations/
│   ├── database/factories/  # User/Account/Category/Tag/Transaction/Budget/RecurringTransaction/SavingsGoalFactory
│   ├── database/seeders/  # DatabaseSeeder, CategorySeeder (seedFor pubblico)
│   ├── routes/api.php     # rotte API (Sanctum SPA)
│   ├── bootstrap/app.php  # statefulApi() abilitato
│   ├── .env               # config (mysql, redis, sanctum)
│   └── ...
│
├── frontend/              # progetto Vue 3 + TypeScript + Vite
│   ├── Dockerfile         # immagine Node per dev
│   ├── package.json       # vue, vue-router, pinia, axios, tailwindcss
│   ├── vite.config.ts     # alias @, host 0.0.0.0, HMR via nginx :8080
│   ├── tsconfig.json
│   ├── index.html         # meta PWA (manifest, theme-color, apple-touch-icon)
│   ├── public/            # asset statici serviti a root: manifest.webmanifest, icon-192/512.png, sw.js (installabilità + push)
│   └── src/
│       ├── main.ts            # bootstrap (Pinia + Router) + registrazione service worker (solo prod)
│       ├── App.vue            # root + onMounted fetchMe
│       ├── style.css          # Tailwind directives + componenti (btn, input, card, table)
│       ├── lib/api.ts         # axios client (withCredentials, withXSRFToken, ensureCsrf)
│       ├── lib/money.ts       # formatCurrency (Intl, locale it-IT) + CURRENCIES (lista valute)
│       ├── lib/date.ts        # formatDate/formatDateWith/formatMonth + financialMonthStart/Range (vedi §6)
│       ├── lib/push.ts        # Web Push sul dispositivo: stato, attiva/disattiva, prova
│       ├── lib/legal.ts       # dati del titolare e fornitori mostrati in Privacy/Cookie policy
│       ├── lib/categories.ts  # categoryOptions(categories, type): opzioni di select ad albero (Transazioni, Ricorrenti)
│       ├── lib/accounts.ts    # selectableAccounts (conti non archiviati per i form), defaultAccountId
│       ├── lib/budgets.ts     # budgetTotals (senza contare due volte le sottocategorie), daysLeft
│       ├── lib/labels.ts      # TX_TYPE_LABEL / TX_TYPES (etichette italiane dei tipi transazione)
│       ├── lib/chartTheme.ts  # palette e colori unici dei grafici Chart.js
│       ├── types/api.ts       # tipi: User, Account, Category, Tag, Transaction, Budget, RecurringTransaction, Paginated
│       ├── stores/auth.ts     # Pinia: user, login, register, logout, fetchMe
│       ├── stores/menu.ts     # Pinia: NAV_ITEMS + visibilità sezioni menu (localStorage `menu.hidden`)
│       ├── stores/notifications.ts # Pinia: lista notifiche + unreadCount
│       ├── stores/theme.ts    # Pinia: preferenza tema (sistema/chiaro/scuro) + classe .dark
│       ├── theme.css          # variabili RGB della palette, chiara e scura
│       ├── stores/toast.ts    # Pinia: messaggi di feedback (success/error/info), mostrati da ToastHost
│       ├── composables/useCrud.ts  # list/create/update/destroy generico + submitting/fieldErrors
│       ├── composables/useConfirm.ts # confirmAction(): conferma modale al posto di window.confirm
│       ├── composables/useQueryFilters.ts # filtri di lista in query string con debounce
│       ├── composables/useFormDirty.ts # modifiche non salvate di un form in modale
│       ├── router/index.ts    # routes lazy + guard requiresAuth/guest
│       ├── components/AppLayout.vue
│       ├── components/LegalPage.vue + LegalLinks.vue  # layout delle pagine legali pubbliche e link (login, registrazione, sidebar)
│       ├── components/ui/     # CategoryDot.vue (pallino colore categoria), RowActions.vue (pulsanti icona per riga), Amount.vue (importo con segno/colore/cifre tabulari), AppModal.vue (`<dialog>` nativo), AppIcon.vue + icons.ts (path Heroicons outline inline, MIT), FieldError.vue + FormErrors.vue (errori 422 per campo / senza campo), EmptyState.vue, ListSkeleton.vue, SegmentedControl.vue (scelta tra poche opzioni: schede, tipo, periodo), BreakdownList.vue (classifica con quota e barra), ToastHost.vue e ConfirmHost.vue (montati in App.vue)
│       └── views/             # Login, Register, ForgotPassword, ResetPassword, Dashboard, Accounts, Categories, Tags, CategorizationRules, Transactions, Budgets, SavingsGoals, Investments, Recurring, Reports, Stats, Forecast, ImportExport, Notifications, Settings, Invitations (solo admin)
│
├── scripts/               # backup.sh / restore.sh (dump MySQL, vedi §12)
│
├── docker/
│   ├── php/
│   │   ├── Dockerfile     # immagine PHP-FPM custom
│   │   └── php.ini        # tuning PHP
│   ├── nginx/
│   │   └── default.conf   # vhost reverse-proxy + Laravel
│   └── mysql/             # eventuali init.sql/conf
│
└── docs/
    ├── adr/               # decisioni architetturali (NNNN-titolo.md)
    └── analysis/          # analisi per task/estensione (vedi §9 regola 7)
```

## 4. Servizi Docker

| Servizio | Container | Porta host | Porta interna | Ruolo |
|----------|-----------|------------|---------------|-------|
| `nginx` | `finance_nginx` | `127.0.0.1:${APP_PORT:-8080}` | 80 | Entry point HTTP, reverse-proxy a Vite + FastCGI a PHP |
| `php` | `finance_php` | — | 9000 | PHP-FPM, Laravel |
| `queue` | `finance_queue` | — | — | Worker della coda (`queue:listen`, rilegge il codice a ogni job): email e push delle notifiche. Usa l'immagine `finance-php` del servizio `php` |
| `node` | `finance_node` | — | 5173 | Vite dev server (proxato da nginx) |
| `mysql` | `finance_mysql` | `127.0.0.1:${DB_PORT:-3306}` | 3306 | Database |
| `redis` | `finance_redis` | — | 6379 | Cache, queue, sessioni |

Le porte di sviluppo ascoltano solo su `127.0.0.1` (credenziali di default in `.env.example`): per aprire l'app da un altro dispositivo della LAN serve un `docker-compose.override.yml` locale.

**Routing nginx**:
- `/api/*`, `/sanctum/*`, `/storage/*` → Laravel (PHP-FPM)
- Tutto il resto → Vite dev server (Vue SPA)

In **produzione** sostituire il proxy a Vite con il servizio di file statici buildati da `npm run build` (da pianificare in Fase 9).

## 4.1 Setup da zero (post-clone)

Dopo aver clonato il repo su una nuova macchina:

```bash
git clone <repo>
cd Finance

# (opzionale) allinea UID/GID all'utente host
#   Linux user standard: UID=1000 GID=1000 (già default)
#   macOS: edit .env dopo bootstrap → UID=$(id -u) GID=$(id -g) (tipicamente 501/20)

make bootstrap
```

`make bootstrap` esegue in ordine:
1. `cp .env.example .env` e `cp backend/.env.example backend/.env` (solo se mancanti).
2. `docker compose build` (UID/GID nel .env diventano args del build).
3. `docker compose up -d` (tutti i servizi).
4. `composer install` nel container php.
5. `php artisan key:generate` (popola `APP_KEY` in `backend/.env`).
6. `php artisan migrate --seed` (crea schema + utente demo + categorie).
7. Stampa URL e credenziali demo (`demo@finance.local` / `password`).

A fine bootstrap, `http://localhost:${APP_PORT:-8080}` è pronto.

**Comandi atomici** se serve solo un pezzo:
- `make key-generate` — rigenera `APP_KEY` se hai cancellato/sostituito `backend/.env`.
- `make build` — rebuild immagini (necessario dopo modifiche ai Dockerfile o cambi UID/GID).
- `make fresh` — `migrate:fresh --seed` per ripartire da DB vuoto.

**Troubleshooting comune**
- *Errore `No application encryption key has been specified`* → `make key-generate`.
- *Errore `EACCES` nel container `node`* sui `node_modules` → l'entrypoint script chowna il volume al boot, ma serve un'immagine aggiornata: `make build` (o `docker compose build --no-cache node`) dopo un `git pull`.
- *502 Bad Gateway sulla root* → il container `node` non sta servendo Vite. `docker compose logs node` per diagnosi.

## 5. Comandi essenziali

Tutti via `make`:

```bash
make bootstrap       # setup completo post-clone (vedi 4.1)
make up              # avvia stack
make down            # ferma stack
make restart         # riavvia stack
make build           # rebuild immagini
make logs            # tail log
make ps              # stato container
make shell-php       # shell nel container PHP
make shell-node      # shell nel container Node
make shell-mysql     # client MySQL

make key-generate    # genera APP_KEY Laravel

make composer-install
make migrate
make fresh           # migrate:fresh --seed
make seed
make test            # PHPUnit feature tests
make pint            # formatter PHP
make stan            # Larastan / PHPStan
make lint            # ESLint frontend
make type-check      # vue-tsc
make test-fe         # Vitest frontend (src/**/*.test.ts, TZ=America/New_York)
make check           # pipeline completa (pint + stan + test + lint + type-check + test-fe)

make prod-build      # build immagini produzione
make prod-up         # avvia stack produzione
make prod-down       # ferma stack produzione

make backup          # dump gzippato del DB in backups/ (retention 14 giorni)
make restore FILE=backups/finance-....sql.gz   # ripristino (chiede conferma)
```

## 6. Convenzioni di sviluppo

### Backend (Laravel)
- **Periodi mensili**: mai `startOfMonth()/endOfMonth()` nei calcoli di reporting — usare `App\Support\FinancialMonth` (`range`, `forYearMonth`, `fromKey`, `key`), che applica `users.month_start_day`. Un ciclo è etichettato `Y-m`/`(year, month)` del mese in cui **inizia**: con `month_start_day = 27` il periodo `2026-06` va dal 27/06 al 26/07; con `1` l'helper è identico al mese di calendario. Lo start day arriva dall'utente autenticato (i command fanno `Auth::loginUsingId`). Fa eccezione `RecurringTransactionRunner`, dove il mese è la *cadenza* di una ricorrente, non un confine di reporting.
- **Report e istanze condivise**: `ReportService` legge le transazioni con `->toBase()` (niente modelli Eloquent, lo scope utente resta) e tiene cache per istanza: ogni chiave deve comprendere ciò che dipende dall'utente (id, giorno di inizio mese), perché `notifications:scan` usa la stessa istanza per tutti.
- **Conti archiviati ed esclusi**: `is_archived` nasconde il conto dai form e dalla Dashboard ma lo lascia nel patrimonio e nei report, e gli toglie il ruolo di principale (archiviando dalla UI si mettono in pausa, dopo conferma, le ricorrenti che lo usano; l'API accetta ancora movimenti su un conto archiviato); `include_in_net_worth = false` lo toglie dal patrimonio, non da entrate e uscite: nelle proiezioni (`cashFlowForecast`) il patrimonio segue solo i conti inclusi e conta i giroconti da e verso quelli esclusi.
- **Saldi «a oggi»**: Conti e Dashboard passano `as_of` con il giorno del client (il server è in UTC); i movimenti con data futura non sono nel saldo né nel patrimonio attuale.
- **Giorni lavorativi**: una scadenza ricorrente che cade di sabato, domenica o in un festivo nazionale slitta al primo giorno lavorativo successivo con `App\Support\BusinessDay::next()`. Slitta solo la data del movimento (`occurred_at`, `last_run_at`, `next_occurs_on` della Resource): `next_run_at` resta la data teorica e la cadenza avanza da lì, altrimenti la ricorrente scivolerebbe. Runner, `ExpenseForecastService` e `ReportService` applicano la stessa regola. La scadenza successiva si calcola solo con `App\Support\Cadence::advance()`, passando il giorno di `starts_on` come ancoraggio: le cadenze a mesi tornano su quel giorno (limitato alla lunghezza del mese), quindi una mensile del 31 fa 28/2 → 31/3. Festivi per nazione nelle costanti `FIXED`/`EASTER` (oggi solo `IT`); Pasqua calcolata in PHP perché l'immagine non ha `ext-calendar`. Analisi in [RECURRING-BUSINESS-DAYS-ANALYSIS](docs/analysis/RECURRING-BUSINESS-DAYS-ANALYSIS.md).
- **Limiti delle richieste**: tutte le API passano da `throttleApi()` (limiter `api` in [AppServiceProvider](backend/app/Providers/AppServiceProvider.php), 300 richieste al minuto per utente o IP). Le rotte costose hanno un `throttle` proprio con **prefisso** (`throttle:2,1,prices-refresh`): senza prefisso tutti i `throttle` anonimi di un utente condividono lo stesso contatore. Liste: `$this->perPage($request, $default)` del Controller base (tra 1 e 200), mai `$request->integer('per_page')` diretto. Report: `from`/`to` validati e al massimo 10 anni (`ReportController::MAX_RANGE_YEARS`). Frontend: un 429 fuori da `/auth/*` mostra un toast dall'interceptor di `api.ts`.
- **Testo dell'utente in uscita**: descrizioni e nomi arrivano anche dagli import bancari, quindi li scrive la controparte. Nell'export CSV le celle di testo passano da `TransactionExportService::cell()` (apostrofo davanti a `= + - @`, tab e CR, anche dopo un `;` che Excel in italiano usa come separatore, altrimenti Excel le esegue come formule). Le email usano `Markdown::withSecuredEncoding()` (in AppServiceProvider): `[`, `<` e `>` dei valori interpolati vengono neutralizzati, quindi nelle righe delle notifiche non si possono mettere link markdown di proposito; per un link si usa `->action()`. Un'email con grafica propria usa `->markdown('mail.<nome>', [...])` con la vista in `backend/resources/views/mail/` (oggi solo il Riepilogo mensile); l'HTML scritto nel template passa, i valori in `{{ }}` restano neutralizzati. Header comune a tutte le email (logo `icon-192.png` da `FRONTEND_URL` + nome app) in `backend/resources/views/vendor/mail/html/header.blade.php`; gli altri componenti restano quelli di Laravel.
- **Registro di sicurezza**: gli eventi di accesso e di account si scrivono con `App\Support\SecurityLog::record('<area>.<evento>', $userId, $context)` (aggiunge IP, browser e nome della rotta). Eventi attuali: `login.success|failed|lockout|two_factor_required`, `logout.other_devices`, `register` (con `invitation_id` se da invito), `invitation.created|revoked`, `admin.granted_from_console|revoked_from_console`, `two_factor.enabled|disabled|disabled_from_console|failed|lockout|recovery_code_used|recovery_codes_regenerated`, `password.changed|reset`, `notifications.address_changed`. Chiamate esplicite, non listener su `Login`: `rotateRememberToken` rifà `login()` e registrerebbe falsi accessi. Mai password, codici o token nel contesto. Un nuovo evento con dati personali diversi va dichiarato nella Privacy policy.
- **Architettura**: Controller sottile → Service (business logic) → Repository/Eloquent
- **API**: tutte le rotte sotto `/api`, versionate `routes/api.php`
- **Validazione**: Form Request, mai inline nel controller
- **Response**: API Resources, niente array grezzi
- **«Ricordami» e logout**: `users.remember_token` è unico per utente e condiviso dai dispositivi. Il logout usa `logoutCurrentDevice()` (mai `logout()`, che rigenera il token e scollega tutti gli altri dispositivi, PWA compresa); i command che impersonano gli utenti (`notifications:scan`, `rules:apply`) chiudono ogni iterazione con `Auth::forgetUser()` per lo stesso motivo; il cambio password rigenera il token e ri-emette il cookie solo per il dispositivo corrente se lo aveva. Siccome il logout non revoca il token, la revoca passa da `POST /auth/logout-other-devices` (`current_password`, `throttle:5,1`, card «Dispositivi collegati» in Impostazioni): nuovo hash della stessa password (le altre sessioni cadono alla richiesta successiva tramite `AuthenticateSession` di Sanctum) e token ruotato. Durata del cookie: 90 giorni (`auth.guards.web.remember`, in minuti). Analisi in [REMEMBER-ME-ANALYSIS](docs/analysis/REMEMBER-ME-ANALYSIS.md).
- **Auth**: Sanctum SPA cookie (no token bearer per il frontend principale). Nei controller proteggere `session()` con `$request->hasSession()` per supportare client non-stateful e test.
- **Scoping**: modelli di dominio usano il trait `App\Models\Concerns\BelongsToUser` che applica `UserScope` (filtra per `Auth::id()` se autenticato) e auto-popola `user_id` in creazione. Le policy estendono `App\Policies\OwnedByUserPolicy`. Lo scope è *fail-open*: senza utente autenticato (console, coda, tinker) non filtra nulla, quindi i command che leggono dati di dominio fanno `Auth::loginUsingId` per utente. Mai `DB::table()` sulle tabelle di dominio e mai `withoutGlobalScopes()` senza rimettere a mano il filtro su `user_id` (o partire da un ID già validato come dell'utente). `TenantIsolationTest` verifica che i dati di un altro utente non cambino nessuna risposta GET: un nuovo endpoint di lettura va aggiunto alla sua lista `URLS`.
- **Categoria coerente col tipo**: transazioni, ricorrenti e voci degli scenari validano nel `withValidator` (store e update) con [CategoryTypeCheck](backend/app/Support/CategoryTypeCheck.php): un giroconto non ha categoria, entrate e uscite accettano solo categorie dello stesso tipo. In update tipo e categoria mancanti nel payload si leggono dal record, così cambiare solo il tipo è controllato. Errore su `category_id`.
- **Messaggi in italiano**: `APP_LOCALE=it` con traduzioni in `backend/lang/it/` (`validation.php`, `auth.php`, `passwords.php`). `validation.php` contiene solo le regole usate dalle Form Request (le chiavi mancanti ricadono sull'inglese del framework) e la mappa `attributes` campo → nome leggibile: un nuovo campo in una Form Request va aggiunto lì, una nuova regola pure.
- **Code style**: Laravel Pint (preset `laravel`)
- **Test**: PHPUnit / Pest, feature test per ogni endpoint. Test DB su SQLite in-memory (vedi `phpunit.xml`). `phpunit.xml` dà ai test cache di config, rotte ed eventi separate (`APP_*_CACHE`), così un `artisan optimize` in sviluppo non li manda sul MySQL; `Tests\TestCase::setUpTraits()` si ferma prima di `RefreshDatabase` se la connessione non è sqlite in memoria.

### Frontend (Vue)
- **TypeScript** obbligatorio, fermo a **6.0** (`~6.0.3`): la 7.0 non ha l'API JavaScript su cui si basano `vue-tsc` e typescript-eslint (`<6.1`), quindi lint e type-check non partono; Dependabot ignora `typescript >=7`. Si passa alla 7 quando entrambi la supportano. In `tsconfig.json` niente `baseUrl` (deprecato dalla 6): `paths` è relativo al file
- **Composition API** + `<script setup>`
- **State**: Pinia store per dominio (auth, accounts, transactions, …)
- **HTTP**: client axios centralizzato in `src/lib/api.ts` con interceptor CSRF e gestione errori
- **Test**: Vitest in ambiente node, senza DOM né `@vue/test-utils`; file `*.test.ts` accanto al modulo. Coperti `lib/date`, `lib/money`, `lib/api` (interceptor: adapter axios sostituito, router/store con `vi.mock`, `vi.resetModules` per azzerare il flag CSRF), `useCrud` (`@/lib/api` mockato) e `useQueryFilters` (`vue-router` mockato con una route `reactive`, fake timer per il debounce)
- **Formattazione**: punto di verità unico per valuta (`src/lib/money.ts` → `formatCurrency`) e date (`src/lib/date.ts` → `formatDate`, che applica la preferenza `auth.user.date_format`; `formatDateWith` per un formato esplicito; `formatMonth` per i periodi mensili `YYYY-MM` dei report, che deriva il formato mese da quello utente togliendo il giorno). Nessuna view deve formattare date a mano (`toLocaleDateString`, `slice(0, 10)`): l'unica eccezione è `ForecastView.periodLabel` (etichetta mese/anno breve). Gli `<input type="date">` restano nativi (valore ISO): la preferenza agisce solo sul display in lettura. La data di oggi nei form è `todayIso()`, mai `toISOString().slice(0, 10)` (UTC). Il "mese corrente" lato frontend si costruisce con `financialMonthStart`/`financialMonthRange` (stesso `lib/date.ts`), mai con `getMonth()` a mano.
- **Routing**: lazy import per ogni route
- **Stile**: Tailwind utility-first, componenti riusabili in `src/components/ui/`. Colori **semantici** dal blocco `@theme` di [style.css](frontend/src/style.css): `primary` (accento/azioni), `income`, `expense`, `transfer`, `warning`, `danger` — niente `green-600`/`red-600`/`indigo-600` grezzi nel codice nuovo. Grafici: colori e palette solo da [chartTheme.ts](frontend/src/lib/chartTheme.ts) (`paletteColor(i)`, `INCOME_COLOR`, …), mai esadecimali nelle view. **Colore della categoria**: dove compare una categoria (liste, ciambelle, linee di trend) si usa il suo `color` con `paletteColor(i)` solo come ripiego (`c.category_color || paletteColor(i)`), così la stessa categoria ha lo stesso colore in Dashboard, Report e Statistiche; nelle liste il pallino è `<CategoryDot :color>` (grigio se assente). Gli endpoint che restituiscono categorie (`by-category`, `category-trend`, `budgets/alerts`, previsione) espongono `category_color`. Importi in lettura con `<Amount>` (`type` per colore/segno da tipo transazione, `signed` per saldi/P/L): il colore non è mai l'unico segnale, c'è sempre il segno `+`/`−`. Classi `.num` (cifre tabulari), `.input-invalid` + `.field-error` per gli errori di campo.
- **Etichette**: nessun valore enum dell'API in UI. Mappe uniche in [labels.ts](frontend/src/lib/labels.ts): `TX_TYPE_LABEL`, `CATEGORY_TYPE_LABEL`, `ACCOUNT_TYPE_LABEL`, `ASSET_TYPE_LABEL`, `INVESTMENT_SIDE_LABEL`, `RULE_MATCH_LABEL`, `RULE_APPLIES_LABEL`, `RECURRENCE_LABEL`, `CADENCE_LABEL` + `cadenceText(interval, cadence)` ("ogni 2 mesi"), `SCENARIO_CADENCE_LABEL`, `NOTIFICATION_LEVEL_LABEL`. Nelle `<select>` il value resta quello API.
- **Feedback ed errori**: `useCrud` espone `submitting` (disabilitare il submit, testo "Salvataggio…") e `fieldErrors` (422, per campo); `create`/`update` rilanciano l'errore, la view lo intercetta lasciando il form aperto con i dati. Esito delle azioni con `useToastStore().success/error/info`. [api.ts](frontend/src/lib/api.ts) ha un interceptor di risposta: 419 → nuovo cookie CSRF e un retry, 401 su rotta protetta → logout lato client + redirect a login, rete/5xx → toast generico (nessun dettaglio tecnico). Le view non devono duplicare questi toast.
- **Dark mode e tema**: i colori Tailwind `slate`, `surface` (sfondo di card/input/modali, al posto di `white`) e i token semantici puntano a variabili RGB in [theme.css](frontend/src/theme.css), invertite da `:root.dark` (`@custom-variant dark` in style.css): le view non usano classi `dark:`. Regole: sfondo di superficie sempre `bg-surface` (mai `bg-white`), overlay/backdrop `bg-black/…` (`black` e `white` non si invertono, `text-white` resta per il testo su pulsanti pieni); in scuro i token 600/700 diventano chiari per il testo, quindi `.btn-primary`, `.btn-danger` e `bg-primary-600` hanno un override a fondo `style.css`. Preferenza Automatico/Chiaro/Scuro in Impostazioni → [stores/theme.ts](frontend/src/stores/theme.ts) (`localStorage` `theme`, assente = sistema), applicata prima del primo paint da uno script inline in `index.html`; aggiorna anche `meta theme-color` e i default di Chart.js (`syncChartTheme`).
- **Informative legali**: [PrivacyView](frontend/src/views/PrivacyView.vue) e [CookieView](frontend/src/views/CookieView.vue) descrivono dati, cookie, `localStorage` e servizi esterni **reali**. Chi aggiunge un cookie, una chiave di `localStorage`, un servizio esterno (anche lato server) o un nuovo dato personale aggiorna le due pagine e `LEGAL.updatedAt` in [legal.ts](frontend/src/lib/legal.ts). Un cookie non tecnico (es. analytics) rende obbligatorio il banner di consenso.
- **Classi componente** (`.btn-primary`, `.card`, `.input`, …): in `@layer components` di style.css, non come `@utility`, così le utility scritte nel template vincono come in Tailwind 3 (`class="label mb-0"`). Il layer non supporta i variant (`md:card`) né l'`@apply` di un'altra classe componente: la base comune dei pulsanti è l'unica `@utility` (`btn`). Il blocco `@layer base` iniziale rimette il bordo predefinito `gray-200` di v3 e il cursore a manina sui pulsanti.
- **Aiuto contestuale** (sempre visibile, mai tooltip al passaggio del mouse): ogni pagina ha sotto l'`<h1>` un `<p class="page-desc">` con lo scopo in una frase; i campi non ovvi hanno `<p id="hint-<chiave>" class="field-hint">` sotto l'input, collegato con `aria-describedby`; le pagine con concetti non intuitivi (Regole, Import, Obiettivi, Previsioni, Investimenti) hanno un `<details class="help-panel"><summary>Come funziona</summary><ul>…</ul></details>` chiuso di default con 2-4 punti. Testi in seconda persona, concreti sull'effetto, verificati sul comportamento reale del backend.
- **Scorciatoie** (listener in AppLayout, inattive mentre si scrive o con una modale aperta): `N` nuova transazione, `/` focus sul primo `input[type=search]` della pagina; dichiarate con `aria-keyshortcuts` e indicate accanto al comando.
- **Filtri, caricamento, stati vuoti**: i filtri di lista usano [useQueryFilters](frontend/src/composables/useQueryFilters.ts) (valori stringa, default esclusi dall'URL, debounce 300ms, nessun pulsante "Filtra"): Transazioni, Budget (`?period=YYYY-MM` con frecce mese precedente/successivo) e Report. Le liste mostrano `<ListSkeleton>` solo al primo caricamento (`loading && !items.length`), nei ricaricamenti restano visibili in `opacity-60`. Lista vuota con `<EmptyState title="…" :filtered="isFiltered" @reset="…">` + CTA nello slot: con filtri attivi mostra "Nessun risultato con questi filtri" e "Azzera filtri". Testo informativo mai sotto `text-slate-500` (contrasto AA).
- **Form e conferme**: i form di creazione/modifica stanno in `<AppModal v-model="showForm" :title="…">` (finestra centrata da `sm`, a tutto schermo sotto), mai inline nella pagina: struttura `<form>` → `<div class="grid … px-4 py-4 sm:px-6">` campi → `<div class="modal-footer">` Annulla + submit. Errori 422 per campo: `:class="{ 'input-invalid': fieldErrors.<chiave> }"` + `<FieldError :errors="fieldErrors" name="<chiave>" />` sotto l'input; in cima `<FormErrors :errors="fieldErrors" :shown="[…chiavi con FieldError]">` mostra solo gli errori senza un campo nel form. Modifiche non salvate: `const dirty = useFormDirty(form, showForm)` ([useFormDirty.ts](frontend/src/composables/useFormDirty.ts)) + `<AppModal v-slot="{ close }" :dirty="dirty">` con Annulla `@click="close"`: X, click fuori, Esc e Annulla chiedono conferma se il form è cambiato dall'apertura; la chiusura dopo un salvataggio riuscito (`showForm = false`) non chiede nulla. Restano inline solo filtri, form di Impostazioni e righe di inserimento rapido dentro un pannello. Eliminazioni con `await confirmAction(messaggio)` ([useConfirm.ts](frontend/src/composables/useConfirm.ts)), mai `window.confirm`.
- **Responsive / mobile**: layout mobile-first. Sidebar di `AppLayout` diventa drawer < `lg` con topbar + hamburger; le griglie usano breakpoint `sm/md/lg`. Le tabelle dati sono wrappate in `.table-responsive` (utility in `style.css`) che sotto `md` collassa le righe in card stack: ogni `<td>` deve avere `data-label="…"`, la cella delle azioni la classe `actions-cell`. Gli `input/select/textarea` partono da 16px (no zoom iOS), si riducono da `sm` in su. I pulsanti icona (`.icon-btn`, es. `RowActions.vue`) sono 44×44px sotto `sm` (touch target) e tornano 32×32px da `sm` in su. Le view con un form filtri separato (Transazioni, Budget, Report) lo wrappano in `<details class="card filter-panel"><summary>Filtri</summary>…` — collassato di default sotto `md`, sempre visibile da `md` in su (nessun JS, solo CSS in `style.css`). Le view con un'azione di creazione primaria in cima pagina replicano il bottone anche come FAB (`fixed bottom-5 right-5 lg:hidden`, nascosto con `v-if="!showForm"` quando il form è aperto); il contenitore radice della view aggiunge `pb-20 lg:pb-0` per evitare che il FAB copra le azioni dell'ultima riga della lista. **Eccezione**: `TransactionsView`, `InvestmentsView`, `CategorizationRulesView`, `BudgetsView`, `RecurringView`, `AccountsView` e `ForecastView` (tabella «Mese per mese») non usano `.table-responsive` — hanno un doppio markup (`<ul class="md:hidden">` con card per riga sotto `md`, `<table class="hidden md:table">` invariata da `md` in su) perché hanno troppi campi (o widget grafici come la barra di progresso) per il collasso label/valore generico. `TransactionsView`: card con descrizione/categoria come titolo, importo colorato per tipo (verde income, rosso expense) con segno `+`/`−`, bordo laterale colorato. `InvestmentsView`: card con nome/tipo/conto come titolo, valore di mercato in evidenza e P/L colorato (verde/rosso) sotto, bordo laterale colorato in base al segno del P/L. `CategorizationRulesView`: card con nome regola come titolo, condizione/pattern e categoria/priorità come meta, toggle attiva/inattiva e contatore applicazioni a destra, riga in `opacity-60` se la regola è inattiva. `BudgetsView`: card con categoria/periodo come titolo, barra di progresso a piena larghezza sotto (stessa logica colore di `barClass`), speso/budget in piccolo. `RecurringView`: card con descrizione come titolo (pallino verde/grigio per attiva/inattiva), tipo/conto/cadenza/prossima esecuzione come meta, importo in evidenza a destra. `AccountsView`: card con stella "conto principale" + nome come titolo, tipo/valuta come meta, saldo iniziale in evidenza a destra. `ForecastView`: riga per mese con entrate/uscite in piccolo e «Resta» in evidenza a destra (Δ vs baseline sotto, se c'è uno scenario). Le colonne `sticky` delle tabelle a scorrimento orizzontale hanno sempre uno sfondo pieno (`bg-surface` o quello della riga), mai trasparente. Estendere lo stesso pattern ad altre view con tabelle molto dense (molte colonne o widget grafici) invece del collasso generico.

### Git
- Branch: `main` (stabile), feature branch `feat/...`, `fix/...`
- Commit: conventional commits (`feat:`, `fix:`, `chore:`, `docs:`, `refactor:`)

## 7. Stato delle fasi (roadmap)

- [x] **Fase 1** — Setup infrastruttura Docker
- [x] **Fase 2** — Backend foundation (Laravel 11, Sanctum, migrazioni base, model, seeder)
- [x] **Fase 3** — Auth & utenti (controller register/login/logout/me, policy, global scope per user_id)
- [x] **Fase 4** — CRUD conti e transazioni (Account, Category, Tag, Transaction con filtri, tags sync, transfer rules)
- [x] **Fase 5** — Budget & transazioni ricorrenti (CRUD + RecurringTransactionRunner + schedule `recurring:run` giornaliero)
- [x] **Fase 6** — Frontend Vue (bootstrap, auth flow Sanctum SPA, layout + pagine CRUD per tutte le entità)
- [x] **Fase 7** — Dashboard & report (endpoint /api/reports/*, Dashboard KPI + grafici, /reports view)
- [x] **Fase 8** — Import/Export (CSV export, import con preview + mapping colonne)
- [x] **Fase 9** — Qualità, CI, deploy (Larastan livello 5, ESLint/Prettier, GitHub Actions, stack produzione Docker)
- [x] **Estensione** — Statistiche avanzate (saving rate, confronto periodi, trend categorie, cash-flow forecast, top transazioni)
- [x] **Estensione** — Auto-categorizzazione import (regole pattern→categoria applicate in fase di import CSV)
- [x] **Estensione** — Import OFX/QIF (parser dedicati con mapping bloccato) + applicazione retroattiva regole alle transazioni esistenti
- [x] **Estensione** — Alert budget sforati (endpoint `/budgets/alerts`, banner Dashboard, badge colorati in BudgetsView)
- [x] **Estensione** — Dedup import via `external_id` (skip righe già importate o ripetute nel file, counter `duplicates`)
- [x] **Estensione** — Recupero password (endpoint forgot/reset, link SPA, viste dedicate)
- [x] **Estensione** — Obiettivi di risparmio (savings goals collegati a un conto, progresso = flusso netto delle transazioni sul periodo spot/ricorrente calcolato live, operazioni come transazioni reali, indicatore di ritmo)
- [x] **Estensione** — Multivaluta con tassi di cambio (tabella `exchange_rates` popolata da Frankfurter/BCE, conversione "tasso alla data" verso la valuta base utente in tutti i report, transfer cross-valuta con `transfer_amount`)
- [x] **Estensione** — Gestione investimenti (holding per-asset con quantità/costo/prezzo manuale, P/L latente, allocation; valore di mercato che sostituisce il saldo dei conti `investment` nel patrimonio netto)
- [x] **Estensione** — Notifiche (in-app via canale database + email; scanner schedulato per budget sforati/in allerta e obiettivi a rischio overdue/behind, con dedup per chiave/periodo)
- [x] **Estensione** — Preferenze notifiche da interfaccia (pagina Impostazioni: email on/off + destinazione, toggle per tipo, soglia budget configurabile; `users.notification_preferences`)
- [x] **Estensione** — Visibilità sezioni menu da Impostazioni (toggle per voce, preferenza solo-client in `localStorage` `menu.hidden`; Dashboard/Impostazioni sempre visibili)
- [x] **Estensione** — Previsioni: "resta a fine mese" + simulazione scenari (entrate vs uscite mese per mese, baseline + tutti gli scenari attivi a confronto, item con conto/valuta/categoria/cadenza)
- [x] **Estensione** — Usabilità mobile (sidebar a drawer, tabelle a card stack, filtri collassabili, FAB, touch target 44px — convenzioni in §6)
- [x] **Estensione** — Cambio password da Impostazioni (`PUT /auth/password` con `current_password`)
- [x] **Estensione** — PWA installabile (manifest + icone + service worker vuoto per l'installabilità Chrome; nessuna cache offline)
- [x] **Estensione** — Quotazioni obbligazioni/BTP: `asset_type = 'bond'` instradato a [BorsaItalianaProvider](backend/app/Services/Prices/BorsaItalianaProvider.php) (scheda MOT per ISIN, prezzo in % del nominale diviso per 100)
- [x] **Estensione** — Entrate negli scenari (`scenario_items.type` income/expense: gli item income alzano le entrate previste invece delle uscite)
- [x] **Estensione** — Backup DB (`scripts/backup.sh` + `restore.sh`, `make backup`/`make restore`, retention configurabile) e HTTPS dietro reverse proxy (`trustProxies` su reti private + vhost Apache/certbot documentato in §12)
- [x] **Estensione** — Registro movimenti investimenti / PAC: `investment_transactions` (buy/sell con data, quantità, prezzo, commissioni) come sola fonte della posizione. `quantity`, `avg_cost`, `realized_pl`, `net_invested` sull'holding sono cache derivate ricalcolate da [HoldingPositionRecalculator](backend/app/Services/HoldingPositionRecalculator.php) a ogni scrittura; pannello movimenti in [HoldingMovements](frontend/src/components/HoldingMovements.vue). Grafico versato vs valore da [InvestmentHistoryService](backend/app/Services/InvestmentHistoryService.php): serie mensile **in avanti dal primo movimento**, valore alla quotazione più recente `<= punto` con fallback sul costo medio di quel momento (nessun backfill di quotazioni storiche, `last_price` escluso perché è un prezzo di oggi). Decisioni, alternative scartate e percorsi di upgrade aperti in [ADR 0002](docs/adr/0002-registro-movimenti-investimenti.md)
- [x] **Estensione** — "Ricordami" al login (checkbox in [LoginView](frontend/src/views/LoginView.vue), flag `remember` → `Auth::attempt` con recaller cookie: la sessione della PWA sopravvive alla scadenza di `SESSION_LIFETIME`)
- [x] **Estensione** — Rata PAC automatica: una ricorrente può essere collegata a un holding (`recurring_transactions.investment_holding_id`) e a ogni scadenza genera, oltre alla transazione di cassa, l'acquisto sul registro con quote derivate da importo/quotazione — stessa logica del form movimenti in [HoldingMovements](frontend/src/components/HoldingMovements.vue), lato server in [RecurringTransactionRunner](backend/app/Services/RecurringTransactionRunner.php)
- [x] **Estensione** — Costi sugli investimenti: movimento `fee` sul registro (bollo, custodia, gestione: non muove quote, alza `net_invested` e abbassa `realized_pl`) e `recurring_transactions.investment_fees`, commissioni già comprese nella rata PAC e scalate prima di derivare le quote in [RecurringTransactionRunner](backend/app/Services/RecurringTransactionRunner.php)
- [x] **Estensione** — Preferenze di periodo e formato data (`users.date_format` + `users.month_start_day`; helper unici `App\Support\FinancialMonth` lato backend e `lib/date.ts` lato frontend)
- [x] **Estensione** — Asset type `certificate` sugli investment holdings (nuovo valore enum accanto a stock/etf/fund/bond/crypto/commodity/cash/other)
- [x] **Estensione** — Quotazioni certificati SeDeX/Cert-X: `asset_type = 'certificate'` instradato a [TeleborsaProvider](backend/app/Services/Prices/TeleborsaProvider.php) (scheda Teleborsa per ISIN, prezzo in euro per certificato; la sezione certificati di Borsa Italiana risponde 502)
- [x] **Estensione** — Rendimento annualizzato (XIRR, money-weighted) del portafoglio: `xirr_pct` su `/investments/history`, calcolato in [InvestmentHistoryService](backend/app/Services/InvestmentHistoryService.php) sui flussi del registro nella valuta base + valore di oggi come flusso finale; `null` sotto un anno di storico. Accanto, `twr_pct` (time-weighted): Modified Dietz per mese concatenato sugli stessi punti della serie, annualizzato e `null` sotto l'anno. Upgrade U2 dell'[ADR 0002](docs/adr/0002-registro-movimenti-investimenti.md)
- [x] **Estensione** — Grafico versato vs valore per singolo holding: `?holding=` su `/investments/history` restringe la collection di holding in [InvestmentHistoryService](backend/app/Services/InvestmentHistoryService.php); select nell'header del grafico in [InvestmentsView](frontend/src/views/InvestmentsView.vue), l'XIRR in testata resta di portafoglio. Accanto, select di periodo (6 mesi / 1, 3, 5 anni / tutto) filtrata lato client sui punti già caricati. Upgrade U6 e U7 dell'[ADR 0002](docs/adr/0002-registro-movimenti-investimenti.md)
- [x] **Estensione** — Restyling UI/UX ([analisi](docs/analysis/UI-UX-REDESIGN-ANALYSIS.md)): design token semantici, dark mode, form in modale con errori per campo e avviso modifiche non salvate, menu a gruppi, nuova Dashboard, filtri in URL, aiuto contestuale, nuove pagine Categorie e Report, messaggi backend in italiano (`lang/it`), scorciatoie `N` e `/`
- [x] **Estensione** — Coerenza dati ([analisi](docs/analysis/DATA-CONSISTENCY-ANALYSIS.md)): risparmiato degli obiettivi convertito nella valuta dell'obiettivo, dedup CSV via `external_id`, regole mai sui giroconti, categoria coerente col tipo (`CategoryTypeCheck`); diagnosi pre-rilascio in `scripts/diagnose-data-consistency.sql`
- [x] **Estensione** — Privacy e cookie policy ([analisi](docs/analysis/COOKIE-PRIVACY-POLICY-ANALYSIS.md)): pagine pubbliche `/privacy` e `/cookie`, link in login, registrazione e sidebar, nessun banner (solo cookie tecnici)
- [x] **Estensione** — Storico quotazioni (ADR 0002 U1): `prices:backfill` mensile via Yahoo dal primo movimento, solo i buchi, schedulato dopo `prices:fetch`
- [x] **Estensione** — Filtro di periodo lato server sulla serie investimenti (ADR 0002 U7): `from`/`to` opzionali su `/investments/history`, filtrano solo i punti in uscita; il grafico continua a filtrare lato client
- [x] **Estensione** — Autenticazione a due fattori ([analisi](docs/analysis/TWO-FACTOR-AUTH-ANALYSIS.md)): TOTP facoltativo per utente con 8 codici di recupero, login in due passi, gestione da Impostazioni ([TwoFactorCard](frontend/src/components/TwoFactorCard.vue)), command d'emergenza `user:two-factor-disable` — dettagli in §8.1
- [x] **Audit di sicurezza** ([analisi](docs/analysis/SECURITY-AUDIT-ANALYSIS.md)): nessun finding critico o alto; fix in quattro branch. Fatti `fix/auth-hardening` (secondo fattore per rigenerare i codici di recupero, limite per email sul login, risposte uniformi nel recupero password, throttle sul cambio password) e `fix/request-limits` (throttle globale API, periodo massimo dei report, tetti e transazione nell'import, refresh quotazioni limitato all'utente, `per_page` tra 1 e 200, `starts_on` al massimo 5 anni fa) e `fix/output-escaping` (formule neutralizzate nell'export CSV, markdown sicuro nelle email, regex validata anche quando la PATCH cambia solo il pattern), poi `fix/notification-email-change` (password per cambiare l'indirizzo delle notifiche, avviso al vecchio) e `fix/security-logging` (registro di sicurezza su canale dedicato, 90 giorni), `fix/remember-me-revocation` («Esci dagli altri dispositivi», «Ricordami» a 90 giorni) e infine `chore/infra-hardening` (action a SHA con `permissions`, pull delle immagini nel deploy, nginx 1.30 con CSP e `server_tokens off`, niente `X-Forwarded-Host` e `trustHosts`, backup 0600, healthcheck MySQL senza password in argv), `fix/prices-per-provider` (finding 20: quote per provider, batch CoinGecko a blocchi) e `fix/password-uncompromised` (finding 13: `Password::defaults()` con `uncompromised()` solo in produzione, Have I Been Pwned dichiarato nella Privacy)
- [x] **Estensione** — Riepilogo mensile con grafica propria ([MonthlySummaryNotification](backend/app/Notifications/MonthlySummaryNotification.php) + vista `mail.monthly-summary`) e logo nell'header comune delle email; smtp4dev con interfaccia web in dev, test bloccati sul database di sviluppo
- [x] **Fix** — Ricorrenti nei giorni non lavorativi ([analisi](docs/analysis/RECURRING-BUSINESS-DAYS-ANALYSIS.md)): weekend e festivi nazionali italiani fanno slittare il movimento al primo giorno lavorativo successivo, senza spostare la cadenza; stessa regola in previsioni e report
- [x] **Fix** — Ricorrenti a fine mese ([analisi](docs/analysis/RECURRING-MONTH-END-ANALYSIS.md)): le cadenze mensile/trimestrale/annuale tornano sul giorno di `starts_on` dopo un mese più corto (31/1 → 28/2 → 31/3); calcolo unico in `App\Support\Cadence`, usato anche dalle voci degli scenari
- [x] **Estensione** — Stampa dei Report: pulsante «Stampa» in [ReportsView](frontend/src/views/ReportsView.vue) con `window.print()` (PDF via «Salva come PDF» del browser); in stampa intestazione con logo e periodo, totali e grafico entrate/uscite sempre presenti (timeline caricata al clic fuori da «Andamento»), sidebar, header e filtri con `print:hidden`, canvas scalati in `@media print`, tema chiaro forzato in stampa dallo store del tema
- [x] **Estensione** — Immobili negli investimenti (2026-12-09): `asset_type = 'real_estate'`, valore = costo d'acquisto o ultima valutazione manuale rivalutati con l'indice ISTAT IPAB delle abitazioni esistenti, esteso prima del 2010 con la serie nazionale BIS; zona OMI facoltativa da quotazioni caricate dall'utente, con ISTAT prima e dopo i semestri caricati (dettagli in §17)

- [x] **Secondo audit di sicurezza** (2026-10-16, intero repository su `2dfddcb`, verifiche solo sul sorgente e in sandbox offline): nessun finding critico o alto, 8 confermati e corretti in PR singole (#95-#102). Medium: una ricorrente in errore non ferma più `recurring:run` per gli altri utenti (`try/catch` per ricorrente); regex delle regole con `pcre.backtrack_limit` 10.000 e massimo 50 per utente; movimenti di investimento dal 1970 in poi e massimo 200 strumenti per utente (storico mensile). Low: `throttle:5,1` su `PUT notification-preferences` (verifica `current_password`); `App\Support\MailText::escape` sulle righe email con testo salvato (un `\[` riapriva i link markdown); il reset password elimina le push e l'indirizzo di notifica collegati prima (account registrato da altri); `restore.sh` azzera `remember_token`, `sessions` e il DB Redis di default; `FINANCE_REGISTRATION` chiusa se manca. Rivalidati i fix del primo audit: tengono. `composer audit` e `npm audit --omit=dev` puliti; `npm audit` completo segnala 6 advisory solo in devDependencies (braces via Tailwind 3 e `@vue/eslint-config-typescript`, input solo dalle configurazioni del repo), senza fix se non passando a Tailwind 4
- [x] **Ipotesi dell'audit 2026-10-16** (validate il 2026-10-21, tutte confermate, nessuna grave): il logout disattiva le push del dispositivo; nginx e MySQL di sviluppo solo su `127.0.0.1`; formule CSV neutralizzate anche dopo un `;`; `InstrumentPrice::key()` ignora le maiuscole come la collation (un holding `vwce.de` perdeva le quote salvate come `VWCE.DE`). Accettato senza fix: il fetch notturno fa una richiesta per simbolo distinto di tutti gli utenti e il backfill riprova ogni notte i simboli senza quote (tetto: registrazione chiusa e 200 strumenti per utente). Primo restore reale di `restore.sh` su sviluppo riuscito: dati del dump, `remember_token` e `sessions` azzerati, DB Redis svuotato (tolto il falso «AUTH failed» di redis-cli su Redis senza password)
- [x] **Tailwind 4** (2026-10-21): tool ufficiale `@tailwindcss/upgrade` (eseguito in un container `node:24` Debian: su Alpine `tree-sitter` non compila) per i rename nei template, `style.css` ricostruito a mano tenendo le classi componente in `@layer components`; `@tailwindcss/vite` al posto di PostCSS, via `tailwind.config.js`, `postcss.config.js`, `autoprefixer` e l'override di `postcss-selector-parser`. Classi generate confrontate con la build v3: stesse coperture. Browser minimi: Safari/iOS 16.4, Chrome 111, Firefox 128. `npm audit` completo scende da 6 a 4 advisory, tutti braces via `@vue/eslint-config-typescript`
- [x] **Estensione** — Inviti alla registrazione (2026-11-21): ruolo admin da console, link monouso legati a un'email o generici, email e link da copiare, revoca. Dettagli in §8.1 «Inviti»
- [x] **Notifiche** — budget «solo sforato»: nessuna opzione nuova, basta `budget_threshold = 100` (lo stato `exceeded` precede `warning`); indicato nell'aiuto della soglia in Impostazioni
- [x] **Fix** — `LoginTest` instabile: `freezeTime()` nel test del limite per email, il messaggio «Riprova tra 15 minuti» non dipende più dalla velocità della macchina
- [x] **Riconciliazione conto** — scartata il 2026-12-09 (branch `feat/riconciliazione` tenuto su origin come archivio, MR chiusa senza merge): gli estratti importati sono completi da una data in poi, il pregresso si copre con `initial_balance` al giorno prima del primo movimento importato
- [x] **ADR 0002 U3** — `investment_plans` dedicati scartati il 2026-12-09: la rata PAC sulle ricorrenti collegate a un holding copre già il caso
- [x] **Estensione** — Stampa dettagliata dei Report (2026-12-09): tabelle categorie × mesi di uscite ed entrate con sottocategorie e totali di riga e colonna, da `/reports/category-matrix`
- [x] **Estensione** — Calcolo della rata di un mutuo o prestito nelle voci degli scenari (2026-12-22, [analisi](docs/analysis/MORTGAGE-ANALYSIS.md) §3.9): solo frontend, compila il form della voce mensile
- [x] **Uso quotidiano** (2026-12-27): saldo di oggi, archiviazione ed esclusione dal patrimonio in Conti; filtro per categoria, totali, azioni multiple, duplica e inserimento in serie in Transazioni; copia dei budget dal mese prima e totali del mese; dai Report e dai Budget ai movimenti; «In arrivo» e movimenti senza categoria in Dashboard. Fix: `include_in_net_worth` era ignorato, lo speso dei budget sommava valute diverse, il riepilogo mensile usava per tutti la valuta del primo utente, la data proposta nei form era quella UTC. Report: `net-worth` in un solo passaggio (3 query invece di 4 per mese; con conti investimento resta un calcolo per mese)
### Da fare (coda, non ancora analizzati salvo dove indicato)
- [ ] **Multitenant / workspace condivisi** — [analisi](docs/analysis/MULTITENANT_ANALYSIS.md) pronta, nessuna implementazione
- [ ] **Mutui e prestiti nel patrimonio** — [analisi](docs/analysis/MORTGAGE-ANALYSIS.md) pronta, da fare quando c'è un debito reale da inserire
- [ ] **ADR 0002 U5** — aggancio movimento investimento ↔ transazione di cassa (prima decidere chi comanda)
- [ ] **ADR 0002 U4** — FIFO come metodo di costo alternativo (solo se serve per la dichiarazione fiscale)

## 8. Schema dati (implementato in Fase 2)

Tutte le tabelle di dominio hanno `user_id` con `cascadeOnDelete`. Importi `decimal(15,2)`.

| Tabella | Campi principali |
|---------|------------------|
| `users` | `name`, `email` (unique), `password`, `currency` (default `EUR`), `locale` (default `it`), `date_format` (default `d/m/Y`, whitelist in `config/finance.php` → `finance.date_formats`), `month_start_day` (tinyint 1–28, default 1: giorno di inizio del "mese finanziario"), `notification_preferences` (JSON nullable: preferenze notifiche per-utente) |
| `scenarios` | `name`, `description` (nullable), `color` (nullable), `is_active` (default true) |
| `scenario_items` | `scenario_id` (cascade), `type` enum(expense/income) default `expense`, `account_id` (nullable, `nullOnDelete`), `category_id` (nullable, `nullOnDelete`), `description` (nullable), `amount`, `currency` (default `EUR`), `cadence` enum (one_time/monthly/quarterly/yearly), `interval` (default 1), `starts_on`, `ends_on` (nullable) |
| `personal_access_tokens` | Sanctum |
| `accounts` | `name`, `type` (cash/bank/card/investment/other), `currency`, `initial_balance`, `color`, `icon`, `is_archived`, `include_in_net_worth`, `notes` |
| `categories` | `parent_id` (self), `name`, `type` (income/expense), `color`, `icon`, `is_archived`, `sort_order` |
| `tags` | `name`, `color` — unique per `(user_id, name)` |
| `recurring_transactions` | `account_id`, `category_id`, `transfer_account_id`, `investment_holding_id` (nullable, `nullOnDelete`: rata PAC), `investment_fees` (costi della rata, scalati dall'importo prima di derivare le quote), `type`, `amount`, `currency`, `description`, `cadence` (daily/weekly/biweekly/monthly/quarterly/yearly), `interval`, `starts_on`, `ends_on`, `next_run_at`, `last_run_at`, `is_active` |
| `transactions` | `account_id`, `category_id`, `transfer_account_id`, `recurring_transaction_id`, `type`, `amount`, `currency`, `occurred_at`, `description`, `notes`, `external_id` |
| `budgets` | `category_id`, `year`, `month`, `amount` — unique per `(user_id, category_id, year, month)` |
| `tag_transaction` | pivot `transaction_id` + `tag_id` (convenzione Laravel alfabetica) |
| `savings_goals` | `name`, `target_amount`, `currency` (default `EUR`), `account_id` (nullable, `nullOnDelete`), `target_date` (nullable), `recurrence` (none/weekly/monthly/yearly), `start_date` (nullable), `color`, `icon`, `status` (active/completed/archived), `notes` — progresso derivato live dalle transazioni del conto, nessun ledger separato |
| `transactions` (agg.) | aggiunto `transfer_amount` `decimal(15,2)` nullable: importo accreditato sul conto destinazione (valuta destinazione) per i transfer cross-valuta; fallback su `amount` se uguale/null |
| `exchange_rates` | `date`, `currency` (3), `rate` `decimal(20,10)` = unità di valuta per 1 unità pivot (EUR). Unique `(date, currency)`. Dato **globale** (no `user_id`, no global scope) |
| `investment_holdings` | `account_id` (cascade, conto `investment`), `name`, `symbol` (nullable), `asset_type` (stock/etf/fund/bond/crypto/commodity/certificate/real_estate/cash/other), `currency`, `quantity` `decimal(24,8)`, `avg_cost` `decimal(24,8)`, `last_price` `decimal(24,8)` nullable, `last_price_at`, `notes` |
| `investment_transactions` | `investment_holding_id` (cascade), `side` enum(buy/sell/fee: `fee` è un costo puro, quantità e prezzo a 0), `occurred_at` (date), `quantity` `decimal(24,8)`, `price` `decimal(24,8)`, `fees` `decimal(15,2)`, `notes`, `needs_confirmation` (bool: rata PAC automatica stimata sulla quotazione del giorno di addebito, la banca esegue con ritardo variabile; badge "Da confermare" in HoldingMovements, azzerato da qualsiasi PATCH del movimento). Index `(investment_holding_id, occurred_at, id)` = ordine di ricalcolo |
| `omi_quotations` | `user_id` (cascade), `semester` (date: 1/1 o 1/7), `link_zona`, `comune`, `prov`, `zona`, `zona_descr` (nullable), `cod_tip`, `tipologia`, `stato` (OTTIMO/NORMALE/SCADENTE), `compr_min`/`compr_max` `decimal(10,2)` €/m², `sup_nl` (L lorda / N netta, superficie di riferimento). Unique `(user_id, link_zona, cod_tip, stato, semester)`. Per utente perché arriva da un upload |
| `investment_holdings` (agg.) | `omi_zone` (LinkZona), `omi_type` (Cod_Tip), `omi_state`, nullable: zona OMI degli immobili, azzerati dal hook `saving` se il tipo non è `real_estate` o manca la zona; `surface_sqm` `decimal(8,2)` nullable, solo per il confronto con la media OMI (azzerata se il tipo non è `real_estate`) |
| `investment_holdings` (agg.) | `realized_pl` e `net_invested` `decimal(15,2)`: cache derivate dal registro (P/L chiuso sulle vendite, cassa netta immessa). **Non si scrivono da API**: `quantity` e `avg_cost` sono usciti da `UpdateInvestmentHoldingRequest` |
| `notifications` | Tabella standard Laravel (`uuid` id, `type`, `notifiable` morph, `data` json, `read_at`). In-app notifications via canale database |

### Eloquent models e relazioni

- **User** → hasMany Account, Category, Transaction, Budget, RecurringTransaction, Tag
- **Account** → belongsTo User, hasMany Transaction
- **Category** → belongsTo User, parent (self), hasMany children/transactions/budgets
- **Transaction** → belongsTo User/Account/Category/transferAccount/recurringTransaction, belongsToMany Tag
- **Budget** → belongsTo User/Category
- **RecurringTransaction** → belongsTo User/Account/Category/transferAccount, hasMany Transaction
- **Tag** → belongsTo User, belongsToMany Transaction

### Seeder

`CategorySeeder` popola 11 categorie di spesa + 5 di entrata per ogni utente. Espone `seedFor(User)` riusato da `AuthController::register`.
`DatabaseSeeder` crea un utente demo `demo@finance.local` / `password` + 2 conti di esempio.

## 8.1 Endpoint Auth (Fase 3)

| Metodo | Path | Middleware | Note |
|--------|------|------------|------|
| GET | `/sanctum/csrf-cookie` | — | Pre-flight CSRF (gestito da Sanctum) |
| GET | `/api/auth/registration` | — | `{enabled}`: stato del flag `finance.registration` (env `FINANCE_REGISTRATION`, default false; `true` nel template di sviluppo); il frontend nasconde il link «Registrati» e il form |
| POST | `/api/auth/register` | — | Crea utente, esegue `CategorySeeder::seedFor`, fa login, ritorna `UserResource` (201). Con `FINANCE_REGISTRATION=false` → 403 «Registrazione disattivata.», controllato in `RegisterRequest::authorize()` prima della validazione (niente `unique:users` che riveli le email esistenti) |
| GET | `/api/auth/invitations/{token}` | `throttle:10,1` | `{email, expires_at}` per precompilare la registrazione (`email` null = link generico). 404 «Invito non valido o scaduto.» uguale per token inesistente, scaduto, usato o revocato |
| GET/POST/DELETE | `/api/invitations[/{id}]` | `auth:sanctum`, `can:admin` | Gestione inviti (vedi **Inviti** sotto). POST `{email?, send_email?}` → 201 con `url` ed `email_sent` oltre a `data` |
| POST | `/api/auth/login` | — | Throttle 5 tentativi/IP+email al minuto e 10 per sola email in 15 minuti (brute force da più IP), ritorna `UserResource`. `remember` (bool, opzionale) attiva il recaller cookie di Laravel: alla scadenza della sessione l'utente viene ri-autenticato senza reinserire la password |
| POST | `/api/auth/forgot-password` | `throttle:5,1` | Invia link reset (Password broker). Risposta sempre `passwords.sent`, anche per email inesistente o in throttle del broker (no enumeration), 200 |
| POST | `/api/auth/reset-password` | `throttle:5,1` | `token`, `email`, `password` (confirmed). 200 su successo, 422 con lo stesso messaggio `passwords.token` per token non valido ed email inesistente |
| POST | `/api/auth/logout` | `auth:sanctum` | Logout web + sanctum, invalida sessione, 204 |
| POST | `/api/auth/logout-other-devices` | `auth:sanctum`, `throttle:5,1` | `current_password` → 204. Scollega gli altri dispositivi, compresi quelli con «Ricordami» (vedi §6) |
| GET | `/api/auth/me` | `auth:sanctum` | Ritorna utente corrente |
| PUT | `/api/auth/password` | `auth:sanctum`, `throttle:5,1` | Cambio password da autenticato: `current_password` (regola `current_password`), `password` (confirmed + `Password::defaults()`). 200 con messaggio, 422 se la password attuale non combacia |
| PUT | `/api/auth/preferences` | `auth:sanctum` | Aggiorna le preferenze utente (`date_format` sulla whitelist `finance.date_formats`, `month_start_day` 1–28; entrambi opzionali), ritorna `UserResource` |

| POST | `/api/auth/two-factor-challenge` | `throttle:5,1` | Secondo passo del login: `code` (6 cifre) o `recovery_code`. L'utente arriva solo dalla sessione (`LoginRequest::TWO_FACTOR_SESSION_KEY`, 5 minuti), mai dal body. Ritorna `UserResource` e rispetta il `remember` del primo passo; 422 su `email` se il login in attesa manca o è scaduto. Oltre al throttle per IP, 5 codici errati per utente → blocco di 15 minuti (RateLimiter `two-factor:{id}`) |
| POST | `/api/auth/two-factor` | `auth:sanctum`, `throttle:5,1` | `current_password` → `{secret, otpauth_url, qr_svg}`; segreto non confermato. 409 se già attiva |
| POST | `/api/auth/two-factor/confirm` | `auth:sanctum`, `throttle:5,1` | `code` → `{recovery_codes}` (unica volta in chiaro); rigenera il `remember_token` come il cambio password |
| DELETE | `/api/auth/two-factor` | `auth:sanctum`, `throttle:5,1` | `current_password` **e** `code` o `recovery_code` (stesso limite per utente della challenge), 204 |
| POST | `/api/auth/two-factor/recovery-codes` | `auth:sanctum`, `throttle:5,1` | `current_password` **e** `code` o `recovery_code`, come la disattivazione (codici nuovi equivalgono a un accesso senza telefono) → nuovi `{recovery_codes}`, i vecchi non valgono più |

**Autenticazione a due fattori**: [TwoFactorAuthenticator](backend/app/Services/TwoFactorAuthenticator.php). Con 2FA confermata `POST /auth/login` non fa entrare e risponde `{two_factor: true}` (200, nessun utente): [LoginRequest](backend/app/Http/Requests/Auth/LoginRequest.php) usa `validate()` + `login()` al posto di `attempt()`. Colonne su `users`: `two_factor_secret` (cast `encrypted`), `two_factor_recovery_codes` (`encrypted:array` di hash sha256), `two_factor_confirmed_at` (la 2FA conta solo se valorizzato), `two_factor_last_timestep` (un codice già accettato non vale due volte; verifica e consumo dei codici di recupero sulla riga in `lockForUpdate`, così due richieste parallele con lo stesso codice non passano entrambe); tutte in `$hidden`, scritte solo con `forceFill`. `UserResource.two_factor_enabled`. Frontend: secondo passaggio dentro [LoginView](frontend/src/views/LoginView.vue), card in Impostazioni. **Deploy**: segreti cifrati con `APP_KEY` — ruotandola mettere la vecchia in `APP_PREVIOUS_KEYS`, e un restore su un ambiente con chiave diversa rompe la 2FA. Il TOTP dipende dall'ora del server (NTP sul VPS). Telefono e codici persi: `docker compose exec php php artisan user:two-factor-disable {email}`.

**Inviti**: link di registrazione monouso, validi anche con `FINANCE_REGISTRATION=false`. Ruolo: `users.is_admin` (non fillable, default false), assegnato **solo da console** con `php artisan user:admin {email}` (`--revoke` per toglierlo); gate `admin` in [AppServiceProvider](backend/app/Providers/AppServiceProvider.php), `UserResource.is_admin`. Tabella `invitations`: `email` (nullable = link generico, salvata in minuscolo), `token_hash` (sha256, il token in chiaro esce solo nella risposta del POST), `invited_by`, `expires_at` (`finance.invitations.expires_days`, env `FINANCE_INVITATION_DAYS`, default 7), `accepted_at`, `accepted_user_id`. Stato derivato (`pending|accepted|expired`) in `Invitation::status()`; revoca = DELETE della riga. Link `{FRONTEND_URL}/register?invite=…`. `POST /auth/register` accetta `invitation_token`: con il token `RegisterRequest::authorize()` ignora il flag globale e verifica l'invito (403 «Invito non valido o scaduto.»), un invito legato rifiuta un'email diversa (422 su `email`); l'invito è riletto in `lockForUpdate` dentro la transazione di registrazione, quindi due registrazioni parallele con lo stesso link non passano entrambe. Email di invito ([InvitationNotification](backend/app/Notifications/InvitationNotification.php)) **sincrona**, non in coda: se SMTP fallisce l'invito resta valido, `email_sent: false` e l'admin copia il link. Con `MAIL_MAILER=log|array` l'invio è saltato (`email_sent: false`): non recapitano nulla e `log` scriverebbe il token in chiaro nei log. Frontend: [InvitationsView](frontend/src/views/InvitationsView.vue) (`/invitations`, `meta.admin`), raggiungibile dal menu utente e da una card in Impostazioni; [RegisterView](frontend/src/views/RegisterView.vue) legge `?invite=` e blocca l'email se l'invito è legato.

**Recupero password**: usa il Password broker di Laravel (tabella `password_reset_tokens` già presente, `User` eredita `CanResetPassword`). Il link di reset punta alla SPA (`{FRONTEND_URL}/reset-password?token=…&email=…`) via `ResetPassword::createUrlUsing` in [AppServiceProvider](backend/app/Providers/AppServiceProvider.php); config `app.frontend_url`. Email in `MAIL_MAILER=log` in dev (finiscono in `storage/logs/laravel.log`); in produzione configurare SMTP. Frontend: viste [ForgotPasswordView](frontend/src/views/ForgotPasswordView.vue) (`/forgot-password`) e [ResetPasswordView](frontend/src/views/ResetPasswordView.vue) (`/reset-password`), link in LoginView. `throttle:5,1` senza nome conta per IP sull'insieme delle rotte anonime che lo usano (register, forgot, reset): oltre 5 richieste al minuto → 429.

## 8.2 Endpoint CRUD (Fase 4)

Tutte le rotte sotto `auth:sanctum`. Index in paginazione (default 25, override `?per_page`).

### Accounts — `apiResource('accounts')`
| Metodo | Path | Query / Body |
|--------|------|--------------|
| GET | `/api/accounts` | filtri `type`, `archived` (bool); `with_balance=1` aggiunge `balance` (valuta del conto) e `balance_base` al giorno `as_of` (default oggi, UTC) |
| POST | `/api/accounts` | `name`, `type` (cash/bank/card/investment/other), `currency`, `initial_balance`, ... |
| GET | `/api/accounts/{account}` | — |
| PATCH/PUT | `/api/accounts/{account}` | campi `sometimes` |
| DELETE | `/api/accounts/{account}` | 204 |

### Categories — `apiResource('categories')`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/categories` | filtri `type` (income/expense), `archived`, `parent_id` |
| POST | `/api/categories` | `parent_id` deve essere stesso utente + stesso `type` |
| PATCH | `/api/categories/{category}` | impedito `parent_id == self` e cicli gerarchici |
| DELETE | `/api/categories/{category}` | transazioni associate mantengono `category_id` null (FK `nullOnDelete`) |

### Tags — `apiResource('tags')`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/tags` | — |
| POST/PATCH | `/api/tags`, `/api/tags/{tag}` | `name` unique per `user_id` |
| DELETE | `/api/tags/{tag}` | rimuove le associazioni pivot a cascata |

### Transactions — `apiResource('transactions')`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/transactions` | filtri `account_id` (anche transfer_account_id), `category_id` (`none` = senza categoria, giroconti esclusi; `subcategories=1` comprende le figlie), `type`, `from`, `to` (date), `tag_id`, `search` (parole chiave su `description`, AND tra i termini, `LIKE` con escape). Sort `occurred_at` DESC, eager-load `tags`. Paginato (`per_page` default 25, `page`) |
| GET | `/api/transactions/summary` | stessi filtri → `{count, base_currency, income, expense, net, transfers}` su tutte le pagine; `transfers` = giroconti ricevuti meno inviati, solo con `account_id` (altrimenti null) |
| POST | `/api/transactions/bulk` | `action` (categorize/add_tags/delete), `ids` (max 200), `category_id` (null = togli) o `tag_ids` → `{affected, skipped}`: la categoria si applica solo alle transazioni del suo tipo |
| POST | `/api/transactions` | `account_id`, `type`, `amount` (>0), `occurred_at`, `category_id?`, `transfer_account_id?` (richiesto se `type=transfer`, diverso da `account_id`), `tag_ids?` |
| PATCH | `/api/transactions/{transaction}` | sync `tags` se `tag_ids` presente nel body |
| DELETE | `/api/transactions/{transaction}` | 204 |

Validazione di appartenenza: tutti i `*_id` riferiti a risorse di dominio passano per `Rule::exists` filtrato su `Auth::id()`.

## 8.3 Endpoint Budget & Ricorrenti (Fase 5)

### Budgets — `apiResource('budgets')`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/budgets` | filtri `year`, `month`, `category_id`. Ogni risorsa include `spent` = somma `expense` per (category, year, month), **incluse le sotto-categorie dirette** (una query per periodo) |
| GET | `/api/budgets/alerts` | filtri `year`, `month` (default mese corrente). Ritorna `[{budget_id, category_id, category_name, category_color, year, month, amount, spent, percent, status}]` per i soli budget in `warning` (≥80%) o `exceeded` (≥100%), ordinati per `percent` desc. Rotta registrata **prima** dell'`apiResource` |
| POST | `/api/budgets/copy` | `from_year`, `from_month`, `to_year`, `to_month` → `{created}`; le categorie che hanno già un budget non cambiano |
| POST | `/api/budgets` | unique (`user_id`, `category_id`, `year`, `month`) verificato in validation + DB |
| PATCH | `/api/budgets/{budget}` | stessa unicità in update |
| DELETE | `/api/budgets/{budget}` | 204 |

Alert calcolati da [BudgetAlertService](backend/app/Services/BudgetAlertService.php) (`WARNING_THRESHOLD = 80`): `spentByCategory()` (condiviso con `BudgetController`) somma le `expense` del mese della categoria e delle sue sotto-categorie dirette (due query: figlie + somme per categoria, valuta e giorno, convertite nella valuta dell'utente); con budget sia sul padre sia sulla figlia la spesa della figlia conta in entrambi; `amount=0` con speso>0 → `exceeded`. Frontend: banner "Alert budget" in [DashboardView](frontend/src/views/DashboardView.vue) (mese corrente) + barra/badge colorati (ambra ≥80%, rosso ≥100%) in [BudgetsView](frontend/src/views/BudgetsView.vue).

### Recurring transactions — `apiResource('recurring-transactions')`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/recurring-transactions` | filtri `account_id`, `type`, `active`. Ordinato per `next_run_at` |
| POST | `/api/recurring-transactions` | obbligatori `account_id`, `type`, `amount`, `cadence`, `starts_on` (al massimo 5 anni nel passato: l'arretrato lo genera il job notturno; lo stesso limite vale per `next_run_at` in PATCH). `interval` default 1, `next_run_at` default `starts_on`, `is_active` default true. Stesse regole transfer di Transaction |
| PATCH | `/api/recurring-transactions/{recurring_transaction}` | parametro di rotta `recurring_transaction` |
| DELETE | `/api/recurring-transactions/{recurring_transaction}` | 204 |

### Runner ricorrenti

- Service `App\Services\RecurringTransactionRunner::run(?Carbon $until)`: cicla su tutte le ricorrenti attive con `next_run_at <= $until`, materializza Transaction collegate (`recurring_transaction_id` impostato), aggiorna `last_run_at`, calcola `next_run_at` secondo `cadence`/`interval` (`daily/weekly/biweekly/monthly/quarterly/yearly`) con [Cadence](backend/app/Support/Cadence.php): `*NoOverflow` per evitare salti di mese e ritorno al giorno di `starts_on` dopo i mesi corti. Se `ends_on` superato → `is_active=false`. Itera finché c'è backlog.
- Se la ricorrente ha `investment_holding_id`, ogni occorrenza registra anche un movimento `buy` sull'holding con `quantity = importo / quotazione della data` (prezzo da [InvestmentPriceResolver](backend/app/Services/InvestmentPriceResolver.php), fallback `effectivePrice()`; importo convertito se la valuta differisce). Prezzo non disponibile o ≤ 0 → solo il movimento di cassa. La posizione è ricalcolata una volta a fine backlog.
- Scadenza in un giorno non lavorativo (weekend o festivo nazionale, [BusinessDay](backend/app/Support/BusinessDay.php)): il movimento viene registrato con la data del primo giorno lavorativo successivo e solo quando quella data arriva; `next_run_at` avanza dalla data teorica.
- Command Artisan `php artisan recurring:run [--date=YYYY-MM-DD]`.
- Schedule giornaliero in [routes/console.php](backend/routes/console.php) alle 02:00 (richiede `php artisan schedule:work` o cron `php artisan schedule:run` ogni minuto in produzione — da pianificare in Fase 9).

## 9. Frontend (Fase 6)

### Stack runtime
- Vue 3 + `<script setup>` + TypeScript, Vite 8, Pinia, Vue Router 4, Axios, TailwindCSS 4.
- Container `node` espone `:5173`, nginx proxa la root a Vite e `/api/*`,`/sanctum/*` a Laravel.

### Auth (Sanctum SPA cookie)
1. Allo startup `App.vue` chiama `auth.fetchMe()` per ripristinare la sessione.
2. Il primo POST/PUT/PATCH/DELETE invoca `ensureCsrf()` che fa GET `/sanctum/csrf-cookie`.
3. axios è configurato con `withCredentials: true` e `withXSRFToken: true`: invia automaticamente `X-XSRF-TOKEN` letto dal cookie.
4. Login/register settano `user` nello store, logout azzera lo stato.
5. Router guard:
   - `requiresAuth` → redirect a `/login?redirect=…` se non autenticato.
   - `guest` (login/register) → redirect a `/` se già autenticato.

### Rotte frontend
| Path | View | Note |
|------|------|------|
| `/login` | LoginView | precompila `demo@finance.local` / `password` per il seed locale |
| `/register` | RegisterView | conferma password obbligatoria; frase informativa con link a privacy e cookie policy (nessuna checkbox: la base giuridica è il contratto) |
| `/privacy`, `/cookie` | PrivacyView, CookieView | pagine legali **pubbliche per tutti** (né `guest` né `requiresAuth`), prima del catch-all |
| `/` | DashboardView | KPI del mese con confronto, ultime 5 transazioni, movimenti del mese senza categoria, ricorrenti in arrivo (30 giorni), budget in allerta, conti, grafici |
| `/accounts` | AccountsView | CRUD, saldo di oggi, archivia/riattiva, esclusione dal patrimonio |
| `/categories` | CategoriesView | CRUD + parent select filtrato per type |
| `/tags` | TagsView | CRUD + swatch colore |
| `/transactions` | TransactionsView | CRUD + filtri (conto, categoria con o senza sottocategorie, type, range date, ricerca descrizione, tag), totali dei movimenti filtrati, azioni multiple sulla pagina (`BulkTransactionBar`: categoria, tag, elimina; fino a 200 righe per pagina), duplica, «Crea e aggiungi altra», paginazione (prev/next), supporto transfer. Tag associabili nel form (chip multi-selezione → `tag_ids`) e mostrati come badge colorati in tabella |
| `/budgets` | BudgetsView | periodo con frecce mese, progresso barra con `spent / amount`; ambra dalla soglia `notification_preferences.budget_threshold` (la stessa di Dashboard e notifiche), rosso dal 100% |
| `/recurring` | RecurringView | CRUD ricorrenti, mostra `next_run_at` e flag `is_active`. Categoria (non per i giroconti) copiata dal runner su ogni transazione generata e usata da Previsioni per le uscite ricorrenti |

### Menu / sidebar (AppLayout)
- Le voci del menu hanno fonte unica in [stores/menu.ts](frontend/src/stores/menu.ts) (`NAV_ITEMS`, con `group` e `icon`; ordine dei gruppi in `NAV_GROUPS`: Panoramica, Movimenti, Pianificazione, Patrimonio, Analisi, Configurazione). Un gruppo senza voci visibili non viene mostrato. I `name` sono le rotte e le chiavi di `menu.hidden`: non rinominarli.
- [AppLayout](frontend/src/components/AppLayout.vue): sidebar chiara (sticky da `lg`, drawer sotto) e topbar sticky su tutte le larghezze con hamburger + titolo pagina (< `lg`), "+ Transazione" (da `lg`, link a `transactions?new=1`: [TransactionsView](frontend/src/views/TransactionsView.vue) apre la modale e toglie il parametro), campanella notifiche con pallino non lette, menu utente (`<details>`, da `lg`) con Impostazioni ed Esci; sotto `lg` Esci sta in fondo al drawer. Icone solo da `AppIcon` (aggiungere un path in `icons.ts`, niente librerie di icone).
- Visibilità configurabile dall'utente in **Impostazioni** (card "Sezioni del menu"): ogni voce può essere disattivata, lo store `menu` filtra `NAV_ITEMS` in modo reattivo (sidebar + drawer mobile). `dashboard` e `settings` sono in `ALWAYS_VISIBLE` (non disattivabili, per non bloccare l'accesso alle Impostazioni).
- **Preferenza solo-client per dispositivo**, persistita in `localStorage` (`menu.hidden`, array di route name) — stesso approccio del tema (`theme`). Nessuna rotta protetta: le view restano raggiungibili via URL, si nasconde solo la voce di menu.

### Fix backend collegati
- `routes/web.php` espone una rotta nominata `login` che ritorna JSON 401 (evita `RouteNotFoundException` quando `auth:sanctum` cerca di redirigere richieste non-JSON).
- `bootstrap/app.php`: `shouldRenderJsonWhen` e custom render per `AuthenticationException` su path `api/*`.

### PWA (installabile)
L'app si installa sulla home screen e parte a schermo pieno (`display: standalone`). Tutto statico in `frontend/public/`, servito da Vite in dev e copiato in `dist/` dalla build:
- `manifest.webmanifest` — nome, `start_url` `/`, `theme_color` `#ffffff` (come la topbar bianca, così la barra di stato Android si fonde con l'header; in dark mode il `meta theme-color` passa a `#0f172a` a runtime), `background_color` `#f8fafc`, icone 192/512 + una `maskable`.
- `icon-192.png` / `icon-512.png` — **segnaposto** generati a mano (barre bianche su fondo indigo, full-bleed perché le maskable vengono ritagliate dall'OS): sostituibili con un'icona vera senza toccare altro.
- `sw.js` — service worker registrato solo in produzione da [main.ts](frontend/src/main.ts): handler `fetch` vuoto (criterio di installabilità di Chrome, che altrimenti non offre "Installa app" su Android; iOS installa col solo manifest) e handler **`push`** (mostra la notifica e manda `notifications:refresh` alle finestre aperte, che ricaricano lista e badge) e **`notificationclick`** (porta in primo piano o apre l'app sull'`url` della notifica). Nessuna cache: un'app di dati vive di richieste fresche, e una cache offline darebbe solo saldi vecchi da debuggare. In sviluppo non c'è SW, quindi le push si provano solo sulla build di produzione.
- [index.html](frontend/index.html) — `theme-color`, `manifest`, `apple-touch-icon` e i meta `apple-mobile-web-app-*` (iOS non legge il manifest per lo schermo pieno).
- [docker/nginx/prod.conf](docker/nginx/prod.conf) — `location = /manifest.webmanifest` con `default_type application/manifest+json`: nginx non conosce quell'estensione e lo servirebbe come `application/octet-stream`, con Chrome che ignora il manifest. Va corretto in una location dedicata perché un blocco `types { }` nel `server` sostituirebbe l'intera mappa MIME.

## 10. Report & dashboard (Fase 7)

### Endpoint (`auth:sanctum`)
Tutti i range accettano `?from=YYYY-MM-DD&to=YYYY-MM-DD`; se omessi: default mese corrente (summary/by-category) o ultimi 12 mesi (timeline/net-worth).

| Metodo | Path | Risposta |
|--------|------|----------|
| GET | `/api/reports/summary` | `{from, to, income, expense, net, net_worth, accounts: [{id, name, currency, balance, balance_base, is_archived, include_in_net_worth}]}`; saldi e patrimonio a fine periodo o, se non è finito, al giorno `as_of` (default oggi) |
| GET | `/api/reports/by-category?type=expense\|income` | `[{category_id, category_name, total}]` ordinato per total desc |
| GET | `/api/reports/by-tag?type=expense\|income` | `[{tag_id, tag_name, tag_color, total}]` ordinato per total desc. Join su `tag_transaction`, somma per tag delle transazioni del tipo nel range |
| GET | `/api/reports/timeline` | `[{period: "YYYY-MM", income, expense, net}]` |
| GET | `/api/reports/net-worth` | `[{period: "YYYY-MM", net_worth}]` cumulato a fine mese dei conti con `include_in_net_worth` |
| GET | `/api/reports/category-matrix?type=expense\|income` | `{periods, rows: [{category_id, category_name, category_color, values, total, children}], totals, total}`: tutte le categorie del tipo × mesi finanziari (default 12 mesi). Le sottocategorie stanno in `children` e si sommano nella principale; i movimenti diretti su una principale con figlie vanno nella figlia «Altro»; «Senza categoria» ha `category_id` null. Usato dalla stampa dettagliata |

Logica in [ReportService](backend/app/Services/ReportService.php). Saldo per conto = `initial_balance + Σ income (account_id) - Σ (expense+transfer con account_id) + Σ transfer con transfer_account_id`. Il patrimonio è la somma dei saldi dei conti con `include_in_net_worth`: i giroconti si compensano solo tra due conti inclusi.

### Frontend
- Libreria: `chart.js` + `vue-chartjs`.
- [DashboardView](frontend/src/views/DashboardView.vue): KPI patrimonio netto + entrate/uscite/risparmio del mese con delta % vs mese precedente (penultimo punto di `/reports/timeline`, che termina sul mese finanziario corrente: nessuna query extra; colore del delta per significato, uscite in aumento = rosso) e `saving_rate`. Colonna principale: ultime 5 transazioni (`/transactions?per_page=5`, in `Promise.all`) e bar entrate/uscite 12 mesi; laterale: budget in allerta con barra di progresso (`/budgets/alerts`), conti, donut spese per categoria. Stati vuoti con CTA, skeleton al caricamento.
- [CategoriesView](frontend/src/views/CategoriesView.vue) (`/categories`): schede Uscite/Entrate con conteggio (`?type=`), albero a due livelli (principali + sottocategorie rientrate) con lo stesso markup su mobile e desktop, pulsante "+" per aggiungere una sottocategoria alla riga, colore da `CATEGORY_PALETTE` (campioni radio). Padre selezionabile solo tra le principali dello stesso tipo. La conferma di eliminazione dichiara gli effetti: transazioni senza categoria, sottocategorie promosse, budget e regole eliminati a cascata.
- [ReportsView](frontend/src/views/ReportsView.vue) (`/reports`): schede **Categorie / Tag / Andamento** (`?tab=`), tipo Uscite/Entrate (`?type=`, solo Categorie e Tag) e periodo rapido `?period=month|3m|12m|year|custom` (mesi finanziari, anno solare; `custom` usa `?from=&to=`) via `useQueryFilters`. Ogni scheda carica solo i suoi endpoint (Andamento = timeline + net-worth, il più costoso). Categorie/Tag: ciambella senza legenda + `BreakdownList` (importo, % e barra, fa da legenda) con il totale del periodo; colore = `category_color`/`tag_color` o `paletteColor(i)`. Andamento: KPI entrate/uscite/saldo del periodo, bar mensile, line patrimonio netto. «Stampa dettagliata» tiene intestazione, KPI e bar e al posto della scheda aperta stampa due tabelle categorie × mesi (uscite ed entrate, [CategoryMatrixTable](frontend/src/components/CategoryMatrixTable.vue)) su pagine orizzontali: pagina con nome `@page landscape` in `style.css` (dove il browser non supporta le pagine con nome si stampa in verticale). I vecchi toggle "Report visibili" (`localStorage` `reports.visible`) sono stati rimossi.

## 11. Import / Export CSV (Fase 8)

### Endpoint (`auth:sanctum`)
| Metodo | Path | Risposta / Body |
|--------|------|-----------------|
| GET | `/api/transactions/export` | Stream `text/csv` con header `Content-Disposition: attachment`. Filtri: `account_id`, `type`, `from`, `to`. Colonne: `occurred_at,type,amount,currency,account,transfer_account,category,description,notes,external_id` |
| POST | `/api/transactions/import/preview` | multipart `file` (CSV/OFX/QIF ≤ 5MB). Ritorna `{format, mapping_locked, headers, sample (max 10 righe), suggested: {...}}`. Per OFX/QIF `mapping_locked=true` e `suggested` mappa i campi fissi del formato |
| POST | `/api/transactions/import` | multipart `file`, `account_id`, `mapping[date]`, `mapping[amount]`, `mapping[description]?`, `mapping[type]?`, `mapping[category]?`, `date_format?` (default `Y-m-d`). La valuta è sempre quella del conto. Massimo 5.000 righe (`TransactionImportService::MAX_ROWS`, oltre → 422 su `file`); i CSV oltre 100 colonne sono rifiutati già in preview. Ritorna `{imported, skipped, duplicates, auto_categorized, errors: [{row, message}]}` |

### Formati supportati
**CSV + OFX 2.x/SGML + QIF.** Il rilevamento del formato avviene per estensione (`.csv`/`.ofx`/`.qfx`/`.qif`) con fallback su content-sniff dei primi 512 byte ([ImportReaderFactory](backend/app/Services/Import/ImportReaderFactory.php)). Ogni formato ha un reader dedicato che estende [ImportReader](backend/app/Services/Import/ImportReader.php):
- [CsvReader](backend/app/Services/Import/CsvReader.php): auto-detect delimitatore, mapping colonne scelto dall'utente (`mapping_locked=false`).
- [OfxReader](backend/app/Services/Import/OfxReader.php): estrae i blocchi `<STMTTRN>` (regex robusta su XML e SGML), normalizza `DTPOSTED→date` (ISO), `TRNAMT→amount`, `NAME/MEMO→description`, `TRNTYPE→type` (fallback dal segno), `FITID→external_id`. `mapping_locked=true`.
- [QifReader](backend/app/Services/Import/QifReader.php): parsing line-oriented (`D/T/P/M`, terminatore `^`), date in formati eterogenei (europeo prima dell'americano, ISO se vuoto→riga scartata), `notes` dal memo. `mapping_locked=true`.

I file non UTF-8 (ISO-8859-1) vengono convertiti. Validazione MIME estesa nei 3 endpoint import.

**Dedup**: in `import()` le righe con `external_id` non vuoto già presente per l'utente (preload via `pluck`+`flip`, global scope per-utente) o ripetuto nello stesso file vengono saltate e contate in `duplicates` (distinto da `skipped`, che resta per i soli errori). Le righe senza `external_id` (CSV senza la colonna "ID univoco" mappata, QIF) non sono deduplicate. Per i CSV `CsvReader::suggestedMapping` propone `external_id` sugli header `external_id`/`id univoco`/`id operazione` (quindi reimportare un export dell'app non crea doppioni); `mapping.external_id` è validato in preview-predictions e commit.

### Logica
- [TransactionExportService](backend/app/Services/TransactionExportService.php): stream via `php://output` con `fputcsv`, chunk 500, scoping per user via global scope.
- [TransactionImportService](backend/app/Services/TransactionImportService.php): delega la lettura al reader della factory; quando `mapping_locked` forza il mapping ai campi normalizzati e `date_format=Y-m-d`. Parse importo in stile italiano (`1.234,56`) e standard, inferenza `type` da segno, match categoria per nome (case-insensitive), popolamento `external_id`/`notes` quando disponibili. Righe vuote ignorate, errori per riga raccolti senza interrompere il batch. L'import gira in una sola transazione DB; ogni riga rispetta i limiti di `StoreTransactionRequest` (importo > 0 e entro il massimo, `external_id` ≤ 255; descrizione e note troppo lunghe vengono accorciate). Gli errori attesi usano `ImportRowException` e arrivano al client così come sono; ogni altra eccezione finisce nei log e al client arriva solo «Riga non importabile.».
- `mapping` suggerito su euristica per chiavi `data/date/occurred`, `importo/amount/value`, `descrizione/description/causale/memo`, `tipo/type`, `categoria/category`.

### Frontend
- [ImportExportView.vue](frontend/src/views/ImportExportView.vue) — accessibile da `/import-export` nella sidebar.
- Export: filtri (conto/tipo/range), download diretto del blob CSV.
- Import: upload file → analizza → preview tabella + select mapping per ogni campo → conferma → mostra count import/skip + dettaglio errori per riga.

## 12. Qualità & CI (Fase 9)

### Static analysis & lint
- **Backend**: `larastan/larastan` con `backend/phpstan.neon` livello 5. Modelli annotati con `@property`, Resource con `@mixin {Model}`. Eseguito via `make stan`.
- **Frontend**: ESLint 9 (flat config) + `@vue/eslint-config-typescript` + `@vue/eslint-config-prettier` (`frontend/eslint.config.js`), Prettier (`frontend/.prettierrc.json`). Script `npm run lint`, `lint:fix`, `format`, `type-check`. Esposti via `make lint` / `make type-check`.
- Aggregato: **`make check`** lancia pint → stan → test → lint → type-check.

### CI — GitHub Actions
[.github/workflows/ci.yml](.github/workflows/ci.yml) — trigger su `push`/`pull_request` su `master` e `workflow_call` (la richiama il deploy). Due job:
- **backend**: PHP 8.5 + estensioni, cache vendor, `pint --test`, `phpstan analyse`, `php artisan test` (SQLite in-memory da `phpunit.xml`).
- **frontend**: Node 24 con cache npm, `npm ci`, `type-check`, `lint`, `test` (Vitest), `build`.

[.github/dependabot.yml](.github/dependabot.yml) — PR settimanali per composer (`backend/`), npm (`frontend/`) e GitHub Actions; minor/patch raggruppate in una PR per ecosistema, major una per PR. Eccezioni i gruppi npm `eslint` (eslint + plugin/config) e `vue-core` (vue, vue-router, pinia, `@vue/*`), aggiornati insieme anche sulle major perché hanno peer dependency incrociate: una PR singola (es. eslint 10 senza `@vue/eslint-config-typescript` 14.9, vue-router 5 senza Pinia 3) lascia `npm ci` in ERESOLVE. Le immagini Docker non sono incluse: le major di Node/PHP/MySQL si aggiornano a mano.

### Stack produzione
File:
- [docker/php/Dockerfile.prod](docker/php/Dockerfile.prod) — multi-stage (vendor install + runtime), opcache + JIT in [php.prod.ini](docker/php/php.prod.ini), composer `--no-dev --classmap-authoritative`, codice copiato (no volume mount).
- [docker/nginx/Dockerfile.prod](docker/nginx/Dockerfile.prod) — multi-stage: stage 1 builda la SPA (`npm ci && npm run build`), stage 2 nginx serve `dist/` + proxy FastCGI verso PHP.
- [docker/nginx/prod.conf](docker/nginx/prod.conf) — SPA fallback su `index.html`, cache 30d su `/assets/*` (asset Vite hash-immutable), API routing identico al dev.
- [docker-compose.prod.yml](docker-compose.prod.yml) — servizi `nginx`, `php`, `scheduler` (`php artisan schedule:work`), `mysql`, `redis`. Volume `laravel_app` condiviso tra php/nginx/scheduler (read-only su nginx). Niente container `node` in prod.
- [.env.production.example](.env.production.example) — template: su ogni host (VPS, Raspberry) si copia in `.env.production` e si compila. **`.env.production` non è nel repository** (`.gitignore`, de-tracciato il 2026-10-02: conteneva la configurazione del Raspberry con i segreti in chiaro): ogni host ha il suo, con dominio, segreti e chiavi VAPID.

Target Makefile: `make prod-build`, `make prod-up`, `make prod-down`.

### Cron host (alternativa a scheduler container)
Su VM senza container scheduler, usare cron host:
```
* * * * * docker compose -f /path/to/docker-compose.prod.yml exec -T php php artisan schedule:run >> /dev/null 2>&1
```

### Deploy su Raspberry Pi (LAN, multi-progetto)
Impianto condiviso **fuori dal repo**, in `~/Progetti/infra/` (repo a parte): **Traefik** (unico entry point :80, routing per `Host`, discovery via label Docker) + **Pi-hole** (DNS locale). Rete Docker esterna `proxy` condivisa tra l'infra e ogni progetto.
- Setup una-tantum: `docker network create proxy`, poi `docker compose -f ~/Progetti/infra/docker-compose.yml up -d`.
- DNS: Pi-hole risolve `*.pi.lan` → IP Pi via `infra/pihole/pi-local.conf` (unico valore da tarare: l'IP). I client LAN usano la Pi come DNS.
- finance gira dietro Traefik: [docker-compose.prod.yml](docker-compose.prod.yml) — nginx senza `ports`, label `Host(finance.pi.lan)`, su reti `finance` + `proxy`. Config LAN (HTTP, `SESSION_SECURE_COOKIE=false`, host `finance.pi.lan`) in `.env.production`.
- Nuovo progetto = stesso schema: nginx senza porte pubbliche + label `Host(altro.pi.lan)` + rete `proxy`. Nessuna modifica a Traefik.
- Requisito: Raspberry Pi OS **64-bit** (le immagini mysql:8.4 ecc. sono arm64).

### Deploy su VPS (Apache host come reverse proxy)
Per VPS con Apache già in produzione: [docker-compose.vps.yml](docker-compose.vps.yml) — stesso stack prod (immagini `Dockerfile.prod`, SPA buildata, `scheduler`, `queue` worker) ma nginx esposto solo su `127.0.0.1:${APP_PORT:-8080}`; Apache termina TLS e proxa il dominio pubblico verso quella porta (`ProxyPass / http://127.0.0.1:8080/` + `ProxyPreserveHost On`). Nessuna label Traefik, nessuna rete `proxy`. Richiede `.env.production` (env dei container) e variabili `DB_*` nell'`.env` di progetto per l'interpolazione compose — senza default: il compose fallisce se mancano.

**Log**: `php`, `scheduler` e `queue` montano il volume `laravel_logs` su `storage/logs`, quindi i log sopravvivono ai deploy. Con `LOG_STACK=daily` in `.env.production` c'è un file `laravel-YYYY-MM-DD.log` al giorno, tenuto 14 giorni (`LOG_DAILY_DAYS`). Lettura: `docker exec finance_vps_php tail -n 100 storage/logs/laravel-$(date +%F).log` (lo scheduler scrive nello stesso volume, es. i warning di `prices:fetch`). **Registro di sicurezza**: canale `security`, file `security-YYYY-MM-DD.log` nello stesso volume, tenuto 90 giorni (`LOG_SECURITY_DAYS`, dichiarato nella Privacy policy). Lettura: `docker exec finance_vps_php grep login.failed storage/logs/security-$(date +%F).log`.

Deploy automatico: [.github/workflows/deploy.yml](.github/workflows/deploy.yml) parte **solo su push di un tag `v*`** (anche quello creato pubblicando una release GitHub), rilancia la CI come job richiamato e solo se verde via SSH esegue `git fetch --tags` + `git checkout --detach` del tag (l'host resta in detached HEAD sul tag deployato) → `up -d --build` con `APP_VERSION=<tag>` (build arg di `docker/nginx/Dockerfile.prod` → `VITE_APP_VERSION`, mostrata in fondo alla sidebar; `dev` se assente) → **backup** → **`artisan migrate --force`** → **health check** `GET /up` dal container nginx (instradato a PHP-FPM in `docker/nginx/prod.conf`, fino a 20 tentativi ogni 3s: se l'app non risponde il deploy fallisce). Attorno al pull salva e ripristina `.env.production` (con `trap` su `EXIT`, quindi anche se il deploy fallisce): il file dell'host non viene mai toccato da git. Le migration sono l'unico passo non reversibile con un `git revert`, per questo il dump viene fatto subito prima e `set -e` interrompe il deploy se il backup fallisce. Il passo `migrate` mancava fino al 2026-09-03: le colonne nuove non arrivavano in produzione e le scritture rispondevano 500 (sintomo: "Salvataggio non riuscito" salvando le preferenze).

### HTTPS
Il TLS **non** termina nel container nginx (che resta in HTTP su :80): lo termina il proxy davanti, diverso per ambiente.

Lato applicazione serve una cosa sola, già configurata: `trustProxies` in [bootstrap/app.php](backend/bootstrap/app.php) limitato a loopback + reti private (`10/8`, `172.16/12`, `192.168/16`). Senza, Laravel vede `http`, genera redirect e link di reset password in chiaro e attribuisce il rate limit all'IP del proxy invece che al client. La restrizione alle reti private evita che gli header `X-Forwarded-*` siano credibili se il container venisse mai esposto direttamente. `X-Forwarded-Host` non è accettato (i proxy preservano l'host) e `trustHosts` ammette solo l'host di `APP_URL` più `127.0.0.1` per l'health check: cambiando dominio va aggiornato `APP_URL`, altrimenti le richieste rispondono 404. Test: [TrustedProxyTest](backend/tests/Feature/TrustedProxyTest.php).

**VPS (Apache host)** — Apache termina TLS e deve dichiarare lo schema originale:
```apache
<VirtualHost *:443>
    ServerName finance.example.com
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto "https"
    Header always set Strict-Transport-Security "max-age=31536000"
    ProxyPass        / http://127.0.0.1:8080/
    ProxyPassReverse / http://127.0.0.1:8080/
    # SSLCertificateFile/KeyFile: gestiti da certbot
</VirtualHost>
```
Header di sicurezza: HSTS qui (chi termina il TLS), CSP (`script-src 'self'`: niente script inline in `index.html`, vanno in `frontend/public/`), `nosniff` e `Referrer-Policy` in [prod.conf](docker/nginx/prod.conf) (una location con un proprio `add_header` non li eredita: ripeterli). Registrazione chiusa di default (`FINANCE_REGISTRATION` mancante = false): per creare il proprio utente metterla a `true` in `.env.production`, registrarsi, poi rimetterla a `false` (aperta, il form rivela quali email hanno un account). Per far entrare altri senza riaprirla: `docker exec finance_vps_php php artisan user:admin {tua-email}`, poi Inviti dal menu utente. Richiede `a2enmod proxy proxy_http headers ssl`; certificato con `certbot --apache -d finance.example.com` (rinnovo automatico via timer systemd). Il vhost `:80` fa solo redirect a `:443`. In `.env.production`: `APP_URL`/`FRONTEND_URL` in `https://`, `SESSION_SECURE_COOKIE=true` (già nel template).

**Raspberry Pi (Traefik, LAN)** — l'impianto è nel repo `infra` fuori da qui: aggiungere l'entrypoint `:443` e, non essendo `*.pi.lan` risolvibile da Let's Encrypt, un certificato self-signed (o una CA locale da installare sui client). Finché resta in LAN, HTTP + `SESSION_SECURE_COOKIE=false` è la config supportata.

### Backup
[scripts/backup.sh](scripts/backup.sh) — `mysqldump --single-transaction` gzippato in `backups/` (gitignored), nome `finance-YYYYMMDD-HHMMSS.sql.gz`, retention `BACKUP_KEEP_DAYS` (default 14). Le credenziali sono lette dall'env del container (`MYSQL_PWD`), non passano dalla riga di comando dell'host. Il dump viene scritto in `.part` e promosso solo se termina con `-- Dump completed`: un file troncato non sostituisce mai un backup valido, e lo script esce **1** (niente `.part` residuo).

[scripts/restore.sh](scripts/restore.sh) — ripristino dal dump, con conferma esplicita (`-y` per saltarla in automatismi). Dopo l'import azzera `remember_token`, svuota la tabella `sessions` e il DB Redis di default (`REDIS_DB`: sessioni e code): il dump riporta password e token di quando è stato fatto, e senza questo passo un «Esci dagli altri dispositivi» successivo al dump verrebbe annullato. Tutti devono rifare l'accesso.

```bash
make backup                                     # stack di sviluppo
make restore FILE=backups/finance-....sql.gz    # ripristino

# altri stack: variabili native di compose, nessun flag negli script
COMPOSE_FILE=docker-compose.vps.yml COMPOSE_ENV_FILES=.env.production ./scripts/backup.sh
```

Cron host (dump alle 03:15):
```
15 3 * * * cd /srv/finance && COMPOSE_FILE=docker-compose.vps.yml COMPOSE_ENV_FILES=.env.production ./scripts/backup.sh >> /var/log/finance-backup.log 2>&1
```

**Copia fuori sede**: `BACKUP_OFFSITE_CMD` (vuota = spenta) è un comando `sh` eseguito dopo il dump con il file in `$1`, es. `rclone copy "$1" finance-crypt:` o `rsync -a "$1" backup@nas:/backups/finance/`. Va messa **solo nella riga di cron**, così il backup del deploy resta locale e un remote irraggiungibile non blocca il rilascio. Se la copia fallisce lo script esce 1 ma il dump locale resta valido. La retention remota è a carico della destinazione (lifecycle del bucket, `rclone delete --min-age`…). I dump contengono tutti i dati finanziari: verso storage di terzi usare un remote rclone `crypt` o cifrare prima.

**Redis non viene salvato**: contiene solo cache, sessioni e code — dati derivati, ricostruibili. Quando arriveranno gli allegati alle transazioni, aggiungere al backup un tar di `storage/app`.

## 13. Statistiche avanzate (estensione)

### Endpoint `auth:sanctum`
| Metodo | Path | Risposta |
|--------|------|----------|
| GET | `/api/reports/period-comparison?unit=month\|year&reference=YYYY-MM-DD` | `{unit, current, previous, delta: {income, income_pct, expense, expense_pct, net}}`. Default `unit=month`, `reference=now`. |
| GET | `/api/reports/category-trend?from=&to=&type=expense\|income&top=5` | `{periods: ["YYYY-MM",…], categories: [{category_id, category_name, values: [string,…]}]}` per top N categorie. |
| GET | `/api/reports/top-transactions?from=&to=&type=&limit=10` | `[{id, occurred_at, type, amount, currency, account_name, category_name, description}]` ordinato per amount desc. `type` opzionale (income/expense/transfer). |
| GET | `/api/reports/cash-flow-forecast?months=6` | `[{period, income, expense, net, projected_net_worth, historical_net, projected_net_worth_with_history}]` — proiezione mensile basata sulle ricorrenti income/expense attive (ignora transfer). Patrimonio proiettato = patrimonio attuale + Σ net mensili. `historical_net` = mediana mensile entrate − mediana mensile uscite **non ricorrenti** (`recurring_transaction_id IS NULL`) degli ultimi 12 mesi finanziari chiusi (dal primo mese con dati); `projected_net_worth_with_history` la somma ogni mese al net. Investimenti non proiettati (crescita esclusa). |

Inoltre `summary` ora include `saving_rate` = `(income - expense) / income * 100` (formato `xx.xx`, `0.00` se income = 0).

### Logica (in [ReportService](backend/app/Services/ReportService.php))
- `periodComparison`: confronta totali income/expense/net del periodo `current` con il `previous` equivalente. Calcola delta assoluto e percentuale (`null` se previous = 0). Per `month` usa `start/endOfMonth` + `subMonthNoOverflow`; per `year` `start/endOfYear` + `subYearNoOverflow`.
- `categoryTrend`: identifica le top N categorie per totale nel range (SQL `GROUP BY category_id ORDER BY SUM DESC LIMIT N`), poi crea una serie mensile per ognuna con bucket inizializzati a 0 (mesi senza dati = 0). Le 12 colorate via palette frontend.
- `topTransactions`: ordina per `amount DESC`, opzionalmente filtra per `type`. Risolve `account_name` e `category_name` con un singolo `whereIn`.
- `cashFlowForecast`: parte dal mese corrente per N mesi (1–24). Itera ogni ricorrente attiva chiamando `advance($cadence, $interval)` (match esaustivo come il runner), incrementa i buckets mensili. Patrimonio proiettato cumulato a partire da `cumulativeBalance(now - 1 day)`.

### Frontend
- [StatsView.vue](frontend/src/views/StatsView.vue) (`/stats` in sidebar):
  1. **Confronto periodi** — 3 KPI card (income/expense/net) con valore corrente, precedente, delta assoluto e %, colore semantico (spese in verde se calano, in rosso se salgono).
  2. **Trend top 5 categorie** — Line chart multi-serie con switch type expense/income.
  3. **Cash flow forecast** — Line con 2 assi: net mensile previsto (sx) e patrimonio proiettato (dx), più le varianti tratteggiate "con storico". Selector 1–24 mesi.
  4. **Top transazioni del mese** — tabella ordinata, filtro type.

## 14. Auto-categorizzazione import (estensione)

### Endpoint `auth:sanctum`
| Metodo | Path | Risposta / Body |
|--------|------|-----------------|
| GET | `/api/categorization-rules` | Lista paginata. Filtri: `is_active`, `category_id`. Ordine `priority asc, id asc`. Eager-load `category` |
| POST | `/api/categorization-rules` | `category_id`, `name`, `match_type` (contains/starts_with/equals/regex), `pattern`, `applies_to_type?` (any/income/expense), `priority?`, `is_active?` |
| GET | `/api/categorization-rules/{id}` | — |
| PATCH | `/api/categorization-rules/{id}` | Campi `sometimes`. Stessa validazione regex su update |
| DELETE | `/api/categorization-rules/{id}` | 204 |
| POST | `/api/transactions/import/preview-predictions` | multipart `file` + `mapping[*]`. Ritorna `[{category_id, category_name, rule_id}]` per le prime 50 righe — usato dalla UI per mostrare la colonna "Categoria suggerita" |
| POST | `/api/categorization-rules/apply` | Applicazione retroattiva. Body: `{dry_run: bool, only_uncategorized?: bool, account_id?, from?, to?}`. Ritorna `{matched, updated, by_rule: [{rule_id, name, count}], sample (max 50)}`. Rotta registrata **prima** dell'`apiResource` per non collidere con `/{id}` |

### Schema `categorization_rules`
- `user_id` (cascade), `category_id` (cascade), `name (120)`, `match_type` enum, `pattern (255)`, `applies_to_type` enum default `any`, `priority` smallint default 100, `is_active` boolean default true, `times_applied` unsigned int, `last_applied_at` timestamp nullable.
- Indice `(user_id, is_active, priority)` per il path di matching.

### Logica
- [CategorizationRuleMatcher](backend/app/Services/CategorizationRuleMatcher.php): carica una volta le regole attive ordinate per `priority asc`, per ogni descrizione confronta in mb_strtolower con `str_contains`/`str_starts_with`/`equals`/regex (`/.../iu`). Filtra per `applies_to_type` quando `≠ any`. Un giroconto (`type = transfer`) non corrisponde mai a nessuna regola: vale anche per l'applicazione retroattiva. Espone `recordHit(rule)` + `flushHits()` per aggregare gli increment di `times_applied` (single `UPDATE` per regola a fine import).
- [TransactionImportService::import()](backend/app/Services/TransactionImportService.php) usa il matcher come **fallback** quando il mapping CSV non risolve già la categoria. Ritorno arricchito con `auto_categorized`.
- La validazione regex avviene a livello di FormRequest (`Store/UpdateCategorizationRuleRequest`): pattern malformato → `422` con errore su `pattern`.
- [CategorizationRuleApplier](backend/app/Services/CategorizationRuleApplier.php): applica le regole alle transazioni esistenti (filtri `only_uncategorized` default true, `account_id`, `from`, `to`). `chunk(500)`, aggiornamento in batch raggruppato per `category_id`, `times_applied` incrementato solo in commit (non dry-run). Dry-run non scrive nulla e ritorna `matched` + `by_rule` + `sample`.
- Comando artisan `php artisan rules:apply [--dry-run] [--only-uncategorized=true] [--user=] [--account=] [--from=] [--to=]`: itera sugli utenti con `Auth::loginUsingId` + `Auth::forgetUser()` tra iterazioni per non fare leak del global scope (mai `Auth::logout()`, vedi «Ricordami e logout» in §6).

### Frontend
- [CategorizationRulesView.vue](frontend/src/views/CategorizationRulesView.vue) (`/categorization-rules` in sidebar tra Tag e Budget) — CRUD inline, select categoria filtrata per `applies_to_type`, swatch colore, toggle attiva, contatore `times_applied`. Bottone "Applica alle transazioni esistenti" → modale con filtri (only_uncategorized/conto/range) → dry-run (tabella `by_rule` + sample) → conferma commit con reload lista.
- [ImportExportView.vue](frontend/src/views/ImportExportView.vue) — dopo la preview chiama `preview-predictions` e mostra una colonna "Categoria suggerita" nella tabella sample; il watcher ricalcola le predictions quando l'utente modifica il mapping. Riepilogo finale include `auto_categorized` + link a `/categorization-rules`. Per OFX/QIF (`mapping_locked`) nasconde il form di mapping e mostra il formato rilevato.

## 15. Obiettivi di risparmio (estensione)

Savings goals **derivati dalle transazioni** (nessun ledger separato): ogni goal è collegato a un conto (`account_id`) e il progresso è il **flusso netto** su quel conto nel periodo di riferimento, calcolato live a ogni lettura (entrate + transfer in entrata − uscite − transfer in uscita). Periodo:
- `recurrence = none` (spot) → finestra `[start_date, target_date]` (estremi opzionali; entrambi null = tutto lo storico del conto);
- `recurrence = weekly|monthly|yearly` (ricorrente) → periodo corrente che contiene "oggi" (es. mese corrente), derivato al volo senza cron.

Le operazioni si registrano come **normali transazioni** sul conto: compaiono anche nei movimenti generali e muovono il progresso, senza doppia registrazione. Indicatore di **ritmo** opzionale quando il periodo ha una fine.

### Endpoint `auth:sanctum`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/savings-goals` | Lista paginata. Filtro `status` (active/completed/archived). Ordine: stato (active→completed→archived) poi `target_date`, `name`. Ogni risorsa include `saved`, `progress`, `remaining`, `period_start`, `period_end`, `pace` |
| POST | `/api/savings-goals` | `name`, `target_amount` (>0), `currency?`, `account_id?` (owned-by-user), `recurrence?` (none/weekly/monthly/yearly), `target_date?`, `start_date?`, `color?`, `icon?`, `status?`, `notes?` |
| GET | `/api/savings-goals/{savings_goal}` | — |
| PATCH | `/api/savings-goals/{savings_goal}` | campi `sometimes` |
| DELETE | `/api/savings-goals/{savings_goal}` | 204 (le transazioni del conto non vengono toccate) |

Le operazioni di versamento/prelievo passano dall'endpoint transazioni esistente (`POST /api/transactions`), con `account_id`/`transfer_account_id` puntati al conto del goal.

### Logica
[SavingsGoalProgressService](backend/app/Services/SavingsGoalProgressService.php)`::attachProgress(array $goals, ?Carbon $now)`: per ogni goal risolve il periodo (spot da `start_date`/`target_date`, ricorrente da `$now`) e calcola `saved` con una query `SUM(CASE …)` firmata sulle transazioni del conto (`account_id` **o** `transfer_account_id`, transfer in entrata con `COALESCE(transfer_amount, amount)`, coerente con i saldi di ReportService); se la valuta del conto collegato differisce da quella del goal, `saved` è convertito nella valuta del goal con `CurrencyConverter` al tasso di oggi (conti caricati con un solo `loadMissing('account')`); attacca `progress` (0..100 cap), `remaining` (≥0), `period_start`/`period_end` e `pace`. Il `pace` (solo se il periodo ha una fine) espone `days_left`, `months_left`, `required_per_month` e `status`: `completed` (saved ≥ target), `overdue` (periodo finito e non raggiunto), altrimenti `on_track`/`behind` confrontando la frazione di tempo trascorsa (da `period_start`/`created_at` alla fine periodo) con la frazione di importo accumulata.

### Frontend
[SavingsGoalsView.vue](frontend/src/views/SavingsGoalsView.vue) (`/savings-goals` in sidebar, voce "Obiettivi" tra Budget e Ricorrenti): griglia di card con barra di progresso (colore per `pace.status`), badge stato/ricorrenza/conto + ritmo, importo accumulato/obiettivo. Filtro per stato. Form inline create/edit (conto collegato, ricorrenza, inizio/scadenza solo per i goal spot). **Modale "Operazioni"** per ogni goal con conto: aggiunta operazione con selettore tipo (trasferimento da altro conto / entrata / uscita) via `POST /api/transactions` + lista delle transazioni del conto nel periodo, con eliminazione; ogni modifica ricarica lista goal e operazioni per aggiornare il progresso.

## 16. Multivaluta con tassi di cambio (estensione)

Conversione **reale** verso la **valuta base dell'utente** (`users.currency`). Ogni importo è convertito col tasso vigente alla `occurred_at` della transazione ("tasso alla data"). I transfer tra conti con valute diverse sono ammessi e registrano l'importo accreditato sul conto destinazione.

### Modello dati & tassi
- Tabella **`exchange_rates`** (globale): `(date, currency, rate)` unique `(date, currency)`. `rate` = unità di `currency` per 1 unità **pivot** (config `finance.pivot_currency`, default `EUR`). Il pivot ha sempre `rate = 1`.
- Config [config/finance.php](backend/config/finance.php): `pivot_currency`, `rates.provider_url` (default `https://api.frankfurter.app`), `rates.history_start`, `currencies` (lista ISO supportata, allineata a [money.ts](frontend/src/lib/money.ts)).
- `transactions.transfer_amount` (`decimal(15,2)` nullable): importo accreditato sul conto destinazione, nella sua valuta.

### Servizi
- [ExchangeRateProvider](backend/app/Services/ExchangeRateProvider.php): scarica i tassi BCE via **Frankfurter** (no API key). `fetchLatest()`, `fetchForDate()`, `fetchRange()` (time-series per backfill). Upsert su `(date, currency)`; aggiunge sempre la riga pivot `rate=1`.
- [CurrencyConverter](backend/app/Services/CurrencyConverter.php): `convert(amount, from, to, date)` passa dal pivot (`amount / rate(from) * rate(to)`). `rateFor()` usa l'ultimo tasso `<= date` (fallback al più antico; **parità 1.0** se la valuta non ha tassi). Cache per-istanza (risolverlo dal container e riusarlo nell'arco di una richiesta).

### Comando & schedule
- `php artisan exchange-rates:fetch` (latest) · `--backfill`/`--from=`/`--to=` (storico). Schedulato giornalmente alle **06:00** in [routes/console.php](backend/routes/console.php).

### Endpoint `auth:sanctum`
| Metodo | Path | Risposta |
|--------|------|----------|
| GET | `/api/exchange-rates` | `{pivot, date, currencies: [...], rates: {CUR: rate}}` (tassi della data più recente) |
| GET | `/api/exchange-rates/convert?amount=&from=&to=&date=` | `{amount, from, to, date, converted, rate}` |

### Report (conversione in valuta base)
[ReportService](backend/app/Services/ReportService.php) inietta `CurrencyConverter` e risolve la base da `Auth::user()->currency`. **Tutte** le aggregazioni (summary, totalsFor/periodComparison, byCategory, byTag, timeline, categoryTrend, topTransactions, cashFlowForecast) convertono ogni riga col tasso alla `occurred_at`. `summary`/`periodComparison` espongono `base_currency`; `topTransactions` espone `amount_base` (e ordina per importo convertito).

**Net worth ricalcolato per-conto**: i transfer cross-valuta non si compensano più, quindi `cumulativeBalance`/`netWorth` partono dai saldi per conto (nella valuta del conto) e li convertono al tasso del periodo. I transfer in ingresso usano `SUM(COALESCE(transfer_amount, amount))`. `summary.accounts[]` espone `balance` (valuta conto) + `balance_base` (controvalore).

### Transfer cross-valuta
- [TransactionController](backend/app/Http/Controllers/TransactionController.php)`::resolveCurrency()`: forza `currency` = valuta del conto sorgente e calcola `transfer_amount` (conversione alla data, salvo override manuale nel body). Idem in update.
- [RecurringTransactionController](backend/app/Http/Controllers/RecurringTransactionController.php) allinea `currency` al conto; [RecurringTransactionRunner](backend/app/Services/RecurringTransactionRunner.php) calcola `transfer_amount` per ogni occorrenza materializzata.

### Frontend
- [money.ts](frontend/src/lib/money.ts): `formatCurrency(value, currency)` (Intl `it-IT`) + `CURRENCIES`. Usato da Dashboard, Transactions, Recurring, Stats, Accounts, SavingsGoals.
- Select valuta (non più input testo) in [AccountsView](frontend/src/views/AccountsView.vue) e [SavingsGoalsView](frontend/src/views/SavingsGoalsView.vue).
- [TransactionsView](frontend/src/views/TransactionsView.vue): per transfer cross-valuta mostra il campo "Importo ricevuto" (override opzionale) e in tabella l'importo accreditato.
- [DashboardView](frontend/src/views/DashboardView.vue)/[StatsView](frontend/src/views/StatsView.vue): KPI e saldi in valuta base, con controvalore per i conti in valuta estera.

> **Nota dati pregressi**: le transazioni create prima di questa estensione possono avere `currency` = `EUR` di default anche su conti non-EUR. Una conversione retroattiva (allineamento `currency` al conto) non è inclusa.

## 17. Gestione investimenti (estensione)

Tracking **per-asset** delle posizioni nei conti di tipo `investment`. Prezzo corrente da **auto-fetch** (quotazione automatica via `symbol`) con fallback su prezzo manuale o costo medio. Il **valore di mercato sostituisce il saldo** dei conti investment nel patrimonio netto.

### Modello dati
- **`investment_holdings`** ([model](backend/app/Models/InvestmentHolding.php), `BelongsToUser`): posizione su un asset (`name`, `symbol`, `isin`, `asset_type`, `currency`, `quantity`, `avg_cost`, `last_price`). `isin` è l'identificatore stabile (12 char, validato e normalizzato in maiuscolo nelle Form Request); il `symbol` Yahoo per il fetch ne deriva via lookup (un ISIN può avere più quotazioni). `effectivePrice()` segue la precedenza **auto → manuale → costo** (`resolvedPrice ?? last_price ?? avg_cost`); `priceSource()` la espone come `'auto'|'manual'|'cost'`. `marketValue()` = `quantity × effectivePrice()`, `costBasis()` = `quantity × avg_cost`, in valuta dell'holding.
- **`instrument_prices`** ([model](backend/app/Models/InstrumentPrice.php), globale, sul modello di `exchange_rates`): `(provider, symbol, currency, price, as_of)` unique `(provider, symbol, as_of)`. Una riga per `(provider, symbol, giorno)`, accumula storico. Il provider è nella chiave perché lo stesso simbolo con `asset_type` diversi (anche di utenti diversi) indica fonti diverse: i lettori cercano sempre con `InstrumentPrice::key()` / `InvestmentHolding::priceKey()`, mai per solo simbolo. `price` nella valuta nativa di quotazione (non necessariamente quella dell'holding).

### Endpoint `auth:sanctum`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/investment-holdings` | Lista paginata. Filtri `account_id`, `asset_type`. Ordine `name`. Solo qui ogni risorsa include `total_fees` (somma delle `fees` dei movimenti, `null` senza movimenti) |
| POST | `/api/investment-holdings` | `account_id` (deve essere un conto **investment** dell'utente), `name`, `asset_type`, `quantity`, `avg_cost`, `symbol?`, `isin?`, `currency?`, `last_price?`, `last_price_at?`, `notes?`. `quantity`/`avg_cost` diventano il **movimento di apertura** del registro |
| GET/PATCH/DELETE | `/api/investment-holdings/{investment_holding}` | CRUD standard. In PATCH `quantity` e `avg_cost` **non sono accettati**: sono derivati dal registro |
| GET | `/api/investments/history?holding=&from=&to=` | `{base_currency, points, xirr_pct, twr_pct}` (con `holding` opzionale serie e XIRR di quel solo holding; id altrui → serie vuota per il global scope; `from`/`to` opzionali (date, `to >= from`) restringono solo i punti restituiti, versato e XIRR/TWR restano calcolati dal primo movimento): serie mensile `{month, as_of, invested, market_value, unrealized_pl}` nella valuta base, vuota finché il registro è vuoto; l'ultimo punto è oggi, così combacia con `overview`. `xirr_pct` = rendimento annualizzato money-weighted (buy/fee flussi negativi, sell positivi, valore di mercato di oggi come flusso finale), `null` sotto 365 giorni dal primo movimento o se non risolvibile |
| GET | `/api/investment-holdings/{investment_holding}/transactions` | Registro movimenti, più recenti prima |
| POST | `/api/investment-holdings/{investment_holding}/transactions` | `side` (buy/sell), `occurred_at`, `quantity` (>0), `price`, `fees?`, `notes?` |
| PATCH/DELETE | `/api/investment-holdings/{investment_holding}/transactions/{transaction}` | Binding `scoped()`: un movimento non è raggiungibile da un altro holding |

Ogni scrittura sul registro ricalcola la posizione nella stessa transazione DB. Se il registro portasse la quantità sotto zero (vendita superiore alle quote possedute a quella data, anche retrodatata) il ricalcolo solleva `ValidationException` su `quantity` e la scrittura viene annullata. Metodo di costo: **media ponderata** — una vendita non muove `avg_cost`, scarica il costo delle quote vendute e realizza la differenza in `realized_pl`.
| GET | `/api/investments/overview` | Riepilogo portafoglio convertito in valuta base: `total_market_value`, `total_cost_basis`, `total_unrealized_pl(_pct)`, `total_fees` (commissioni + costi `fee` di tutto lo storico, una `withSum`), `by_asset_type[]` (allocation %), `accounts[]` |
| GET | `/api/investments/lookup?q=&currency=` | Risolve ISIN/ticker/nome nei symbol Yahoo quotabili: `[{symbol, name, exchange, type, currency, price}]`, con la `currency` preferita in cima ([YahooSymbolLookup](backend/app/Services/Prices/YahooSymbolLookup.php), via search + chart Yahoo). `throttle:10,1,prices-lookup` |
| POST | `/api/investments/refresh-prices` | Aggiorna subito le quotazioni dei soli simboli dell'utente (il refresh di tutti resta allo scheduler); `{updated}`. `throttle:2,1,prices-refresh` |

[InvestmentHoldingResource](backend/app/Http/Resources/InvestmentHoldingResource.php) espone i calcolati `cost_basis`, `market_value`, `unrealized_pl`, `unrealized_pl_pct` (nella valuta dell'holding) più `isin`, `effective_price`, `price_source` (`auto|manual|cost`) e `price_as_of` (data della quota auto, `null` altrimenti). La validazione del tipo conto (`investment`) è in [Store/UpdateInvestmentHoldingRequest](backend/app/Http/Requests/InvestmentHolding/StoreInvestmentHoldingRequest.php) via `Rule::exists` con `where('type','investment')`.

### Auto-fetch quotazioni
- [InvestmentPriceResolver](backend/app/Services/InvestmentPriceResolver.php)`::hydrate($holdings, $asOf)`: per ogni holding con `symbol` carica da `instrument_prices` la quota più recente con `as_of <= $asOf`, la **converte** nella valuta dell'holding (via `CurrencyConverter`) e la imposta come `resolvedPrice`. Tenant-agnostico (le quote sono un fatto globale per provider e symbol; un holding legge solo quelle del provider del suo `asset_type`). Iniettato in [InvestmentService](backend/app/Services/InvestmentService.php), [ReportService](backend/app/Services/ReportService.php) e [InvestmentHoldingController](backend/app/Http/Controllers/InvestmentHoldingController.php) (index/show).
- [InvestmentPriceFetcher](backend/app/Services/InvestmentPriceFetcher.php): raccoglie le coppie `(symbol, asset_type)` distinte di **tutti** gli holding (`withoutGlobalScopes`) → instrada ogni simbolo a ciascuno dei suoi provider (config `finance.prices.providers`) → upsert in `instrument_prices` con il provider. CoinGecko a blocchi di 50 id. Errore su un provider isolato (non blocca gli altri).
- Provider dietro l'interfaccia [PriceProvider](backend/app/Services/Prices/PriceProvider.php): [YahooFinanceProvider](backend/app/Services/Prices/YahooFinanceProvider.php) (stock/etf/fund, endpoint chart pubblico **senza API key**, copre le borse EU e restituisce la valuta nella risposta), [CoinGeckoProvider](backend/app/Services/Prices/CoinGeckoProvider.php) (crypto) [BorsaItalianaProvider](backend/app/Services/Prices/BorsaItalianaProvider.php) (bond, vedi sotto) e [TeleborsaProvider](backend/app/Services/Prices/TeleborsaProvider.php) (certificate, vedi sotto). **Convenzioni symbol**: per le azioni/ETF il symbol è quello **Yahoo** (es. `CSSPX.MI` per Borsa Italiana, `SXR8.DE` per XETRA, `AAPL` per US); per le crypto è l'**id CoinGecko** (es. `bitcoin`), non il ticker; per obbligazioni e certificati è l'**ISIN** (es. `IT0005534984`, `DE000VY746G1`).

#### Obbligazioni / BTP (BorsaItalianaProvider)
`asset_type = 'bond'` → scraping della scheda titolo del MOT (`{url}/{ISIN}.html?lang=it`, default `https://www.borsaitaliana.it/borsa/obbligazioni/mot/btp/scheda`). Nessuna API pubblica esiste per i BTP: Yahoo li ha solo su EuroTLX (`.TI`) con il feed **fermo al 2019**, Google Finance non li copre affatto, Twelve Data/EODHD li mettono nei piani a pagamento (analisi completa in [BTP-PRICES-ANALYSIS.md](docs/analysis/BTP-PRICES-ANALYSIS.md)).
- Il segmento `/btp/` dell'URL è **indifferente al tipo di titolo**: lo stesso template copre BTP, BOT, CCT, BTP Italia/Valore e i corporate sul MOT.
- Legge `Prezzo di riferimento` + `Data di riferimento` (chiusura del giorno precedente) e la valuta da `Valuta di Negoziazione` (default EUR). 301 verso `{ISIN}-MOTX.html`, seguito da Guzzle.
- **Il prezzo viene diviso per 100**: le obbligazioni si quotano in percentuale del nominale, quindi `quantity` dell'holding è il **valore nominale** (5000) e `quantity × price` dà il valore di mercato senza casi speciali in `marketValue()`. `avg_cost` segue la stessa scala (0,985 per un acquisto a 98,5).
- **Auto-copia ISIN → symbol**: un holding `bond` o `certificate` senza `symbol` ma con `isin` riceve l'ISIN come `symbol` in un hook `saving` su [InvestmentHolding](backend/app/Models/InvestmentHolding.php). Nel model e non nelle Form Request perché in update `asset_type` può non essere nel payload. Un `symbol` esplicito non viene toccato, e per gli altri asset type non scatta nulla (per gli ETF un ISIN ha più quotazioni, il ticker Yahoo si ricava dal lookup).
- Symbol non in forma ISIN → nessuna richiesta al sito. ISIN inesistente → il sito risponde **200 senza i campi prezzo**, il symbol viene omesso (resta l'ultimo prezzo noto o quello manuale).
- Nessun rate limit per IP rilevato (25 richieste sequenziali + 20 in parallelo, tutte 200) e la scheda titolo non è in `robots.txt` (lì c'è solo `/contratti.html*page=`). 1 richiesta per ISIN, ~60 KB di HTML.
- Prezzo **corso secco**, senza rateo di interesse (la scheda espone `Rateo Lordo` separatamente): è quello che mostrano i broker in portafoglio.
#### Certificati SeDeX/Cert-X (TeleborsaProvider)
`asset_type = 'certificate'` → scraping della scheda Teleborsa (`{url}/x-{isin minuscolo}-{base64(ISIN)}`, default `https://www.teleborsa.it/sedex-securitised-derivates`).
- **Perché non Borsa Italiana**: tutta la sezione `/borsa/cw-e-certificates/*` risponde **502** (verificato su 3 ISIN × 4 pattern di URL, mentre il MOT dei bond risponde 200). Yahoo non copre il SeDeX.
- **URL ricostruibile dal solo ISIN**: `x-{isin}-{base64(ISIN)}` risponde **301** verso la scheda con lo slug canonico (il client HTTP di Laravel segue il redirect), ISIN inesistente → 301 verso `/Search?q=…`, senza prezzo. Nessun lookup preliminare.
- Un timeout/errore di connessione su un ISIN (`ConnectionException`) salta solo quell'ISIN, non il resto del provider (stesso comportamento in BorsaItalianaProvider).
- Legge la riga `Prezzo di riferimento`, che contiene prezzo **e** data nella stessa cella (`0,465 - 18/09/2026`).
- **Nessuna divisione per 100**: i certificati si quotano in euro per certificato, quindi `quantity` è il numero di certificati e `quantity × price` è già il controvalore.
- La scheda non espone la valuta: il SeDeX/Cert-X negozia in **EUR**, hardcoded nel provider.
- Symbol non in forma ISIN → nessuna richiesta. Certificato scaduto/senza scambi → pagina senza `Prezzo di riferimento`, symbol omesso (resta l'ultimo prezzo noto o quello manuale). 1 richiesta per ISIN, ~130 KB di HTML.

### Immobili (indice ISTAT)
`asset_type = 'real_estate'` → [IstatHousePriceProvider](backend/app/Services/Prices/IstatHousePriceProvider.php): API SDMX pubblica di ISTAT (dataflow `143_497`, serie trimestrale abitazioni esistenti, `data_type` della base corrente in config). Il `symbol` è il **territorio** (`finance.prices.istat.areas`: IT, ripartizioni, Torino, Milano, Roma; vuoto = `IT` via hook `saving`, validato con `Rule::in` nelle Form Request). Ogni `prices:fetch` scarica la serie intera dal 2010 in una richiesta, datando ogni trimestre al suo **primo giorno**; in `instrument_prices` il `price` è il numero indice con valuta `XXX`. Prima del 2010 la serie di ogni territorio prosegue con l'indice nazionale **BIS** (`WS_SPP` `Q.IT.N.628`, dal 1927, `finance.prices.istat.bis_url`) riscalato sul primo trimestre ISTAT: così si indicizzano anche gli acquisti più vecchi, ma prima del 2010 anche le città seguono la media nazionale. Se la BIS non risponde si salva comunque la serie ISTAT.
- [InvestmentHolding::indexedPrice()](backend/app/Models/InvestmentHolding.php): `last_price` × indice(data) / indice(`last_price_at`) se c'è una valutazione manuale non successiva alla data, altrimenti il costo rivalutato acquisto per acquisto, ognuno dalla propria data (le vendite riducono in proporzione tutti gli acquisti, come nel costo medio). Usata da `InvestmentPriceResolver` (oggi e patrimonio passato dei Report) e da `InvestmentHistoryService`: qui, a differenza delle quote, `last_price` vale anche nel passato perché è una stima datata. Senza indice per una delle due date si ripiega su valutazione e poi costo.
- **Zona OMI** (facoltativa): le quotazioni OMI dell'Agenzia delle Entrate (€/m² semestrali per zona, tipologia e stato) si scaricano solo con SPID/Fisconline, quindi le carica l'utente: `POST /omi-quotations/import` (`throttle:60,1,omi-import`, max 10 MB, semestri dal 2002 a oggi; il picker accetta più file e li invia in fila) accetta lo zip delle «Forniture dati OMI» così com'è (`*_VALORI.csv` + `*_ZONE.csv` per la descrizione delle zone, tetto 40 MB per file estratto) o il solo CSV dei valori; [OmiImportService](backend/app/Services/OmiImportService.php) legge il semestre dalla didascalia, converte la codifica per campo (Windows-1252 misto a UTF-8) e fa upsert, quindi ricaricare un semestre lo sovrascrive. Il file nazionale (~160k righe) entra in ~7 s. `GET /omi-quotations` = semestri caricati, `DELETE /omi-quotations/{semestre}` ne elimina uno (es. `2025-07-01`; la zona già salvata sull'immobile resta valida), `GET /omi-quotations/zones?q=` (o `zone=`) = zone del comune con le combinazioni tipologia/stato e, per ognuna, i semestri caricati in cui compare (completi solo con `zone=`: con `q` c'è un tetto di 5000 righe). Il picker li usa per mostrare la serie della zona scelta («N semestri, da S1 2004 a S2 2025») e i semestri caricati non collegati (file di altri comuni o zone ridisegnate). Validazione `omi_zone` con `exists` sulle righe dell'utente, saltata se la zona non cambia.
- [RealEstateIndex](backend/app/Services/RealEstateIndex.php) costruisce la serie di ogni immobile per `indexedPrice()`: con la zona, il valore centrale OMI ((min+max)/2) a semestre (datato 1/1 o 1/7), prima del primo semestre e dopo l'ultimo l'indice ISTAT del territorio (già esteso con la BIS) riscalato sul semestre di raccordo; tra due semestri vale l'ultimo, senza interpolazione. Senza zona o senza righe resta ISTAT. Usato da `InvestmentPriceResolver` (che per questo carica anche le quote successive ad `asOf`, e riusa le serie tra chiamate con gli stessi holding: il patrimonio dei Report chiama `hydrate` una volta per mese) e da `InvestmentHistoryService`. La resource espone `price_index` (`omi`/`istat`, badge `OMI · S2 2025`) e `omi_zone_label` (comune, zona e descrizione, relazione `omiZone`). Con `surface_sqm` la resource espone anche `omi_comparison` (superficie × min/medio/max €/m² dell'ultimo semestre OMI di zona ≤ oggi, con `surface_basis` L/N; impostato dal resolver con `usingOmiReference`; assente se la valuta non è EUR): solo un confronto con la stima, mostrato come «media zona … · stima ±x%», il valore non dipende dalla superficie perché nel rapporto OMI i m² si annullano. Limite: se l'Agenzia ridisegna le zone il `LinkZona` cambia e la serie della zona vecchia si ferma (si prosegue con ISTAT finché non si sceglie la zona nuova).
- `opened_at` facoltativo su `POST /investment-holdings` data il movimento di apertura (prima era sempre oggi): per un immobile è la data d'acquisto da cui parte l'indicizzazione.
- Avviso quotazioni ferme: per gli indicizzati la soglia è `NotificationScanner::STALE_INDEX_DAYS` (300 giorni), perché l'IPAB esce con circa sei mesi di ritardo.
- Frontend: con tipo Immobile il form mostra la select del territorio al posto di ticker/ISIN, il blocco [OmiZonePicker](frontend/src/components/OmiZonePicker.vue) (upload del file OMI, ricerca comune, zona, tipologia e stato), «Costo d'acquisto», «Data d'acquisto», «Valutazione» con la sua data; il badge del prezzo è `ISTAT · T2 2026`. Il `last_price_at` degli altri tipi ora cambia solo quando cambia il prezzo (prima ogni salvataggio lo riportava a oggi).

- Config [config/finance.php](backend/config/finance.php) sezione `prices`: mappa `asset_type`→provider, URL/timeout per provider, `vs_currency` (CoinGecko). Nessuna API key necessaria (Yahoo è keyless, CoinGecko gira sulla free tier senza key, Borsa Italiana e Teleborsa sono scraping pubblico). Sono **API non ufficiali/free per uso personale/non commerciale** (cfr. [ADR 0001](docs/adr/0001-ordine-autofetch-vs-multitenant.md) per il conflitto licenza↔multi-tenant). Nota storica: EODHD era la scelta iniziale (D2) ma il suo free tier copre **solo i mercati USA** (EU → 404, verificato live), da cui lo switch a Yahoo.
- Comando `php artisan prices:fetch [--symbol=]`, schedulato giornalmente alle **06:30** in [routes/console.php](backend/routes/console.php).
- **Storico** ([analisi](docs/analysis/PRICE-HISTORY-BACKFILL-ANALYSIS.md), ADR 0002 U1): `php artisan prices:backfill [--symbol=] [--force]` (`make prices-backfill`), schedulato alle **06:40**. Per i provider che implementano [HistoricalPriceProvider](backend/app/Services/Prices/HistoricalPriceProvider.php) (oggi solo Yahoo) salva **un punto al mese** (ultima chiusura del mese) dal mese del primo movimento a oggi. Senza `--force` salta i simboli già coperti (prima quota `<=` fine del mese del primo movimento): di notte costa una query per simbolo e scarica solo per holding nuovi o PAC inseriti a posteriori. Borsa Italiana, Teleborsa e CoinGecko non hanno storico: lì i mesi senza quota ripiegano sul costo medio dell'epoca.

### Net worth & patrimonio
[ReportService::rawAccountBalances()](backend/app/Services/ReportService.php): per i conti `investment` il saldo (nella valuta del conto) è il **valore di mercato delle holding** (`investmentMarketValues()`, ogni holding convertita dalla sua valuta a quella del conto), **ignorando** il saldo transazionale. La conversione a valuta base segue il flusso esistente. Ricade quindi su `summary`, `cumulativeBalance`, `netWorth` e sul forecast.
> `investmentMarketValues($upTo)` idrata le holding con la quota `as_of <= $upTo`. Per un `$upTo` **passato** la posizione (quantità e costo) è ricostruita dal registro movimenti a quella data con `HoldingPositionRecalculator::positionAt()` (unica implementazione della regola del costo medio, usata anche da `recalculate()`), e senza quotazione vale il costo medio di allora: stessa regola del grafico versato/valore di `InvestmentHistoryService` (ADR 0002 D7), quindi Report e Investimenti danno lo stesso valore per lo stesso mese. I movimenti si caricano una volta per richiesta. Per oggi e il mese in corso resta `marketValue()` (quantità corrente, `last_price` come ripiego), come overview e Dashboard; le holding senza alcun movimento usano sempre la quantità corrente. Limitazione residua: eventuale cash non investito sul conto investment non concorre al patrimonio (il valore = solo holding). [InvestmentService::overview()](backend/app/Services/InvestmentService.php) calcola i totali al tasso/prezzo correnti.

### Frontend
[InvestmentsView.vue](frontend/src/views/InvestmentsView.vue) (`/investments` in sidebar, voce "Investimenti" tra Obiettivi e Ricorrenti): card riepilogo (valore di mercato, P/L latente con %, allocation per asset type), tabella holding con valore e P/L colorati, form inline CRUD (select conto investment + select valuta + select asset type, prezzo corrente opzionale). Campo **ISIN** con bottone "Cerca" → `/investments/lookup`: se unico candidato compila in automatico `symbol`/`currency`, altrimenti mostra la lista delle quotazioni da scegliere. La colonna "Prezzo" mostra `effective_price` con un badge **auto · {data}** quando `price_source === 'auto'`. Con `asset_type = 'bond'` compaiono due hint sotto Ticker e Quantità (il Ticker si può lasciare vuoto, ci finisce l'ISIN; quantità = nominale); con `certificate` l'hint sotto Ticker rimanda all'ISIN come chiave della quotazione SeDeX/Cert-X. Importi formattati con [money.ts](frontend/src/lib/money.ts). Tipi `InvestmentHolding`/`InvestmentOverview` in [types/api.ts](frontend/src/types/api.ts).

## 18. Notifiche (estensione)

Notifiche **in-app** (canale `database` di Laravel, sempre attivo) + **email** (canale `mail`, gate-ato da config). Generate da uno **scanner schedulato** per budget sforati/in allerta e obiettivi di risparmio a rischio, con **dedup** per chiave/periodo (niente spam giornaliero).

### Canali & config
- `database` sempre attivo (lista in-app). `mail` attivo se il kill-switch globale `finance.notifications.mail` (env `FINANCE_NOTIFY_MAIL`, default true) **e** la preferenza utente `email` sono entrambi on. In dev `MAIL_MAILER=log` → email nel log; in prod configurare SMTP.
- La selezione canali è centralizzata nel trait [ChannelsFromPreferences](backend/app/Notifications/Concerns/ChannelsFromPreferences.php) (`via()` condiviso dalle notification).
- **Web Push** ([analisi](docs/analysis/NOTIFICATIONS-ANALYSIS.md), passo 2): canale `WebPushChannel` aggiunto da `ChannelsFromPreferences` se ci sono le chiavi VAPID e l'utente ha almeno una sottoscrizione; il messaggio (`toWebPush`, nel trait) riusa titolo/testo/url di `toArray` e usa la chiave di dedup come `tag`. Sottoscrizioni nella tabella `push_subscriptions` della libreria (trait `HasPushSubscriptions` su `User`), una per browser; quelle scadute (404/410) le cancella la libreria. **SSRF**: l'endpoint arriva dal client e il server ci invia richieste, quindi `StorePushSubscriptionRequest` accetta solo `https` verso gli host in `finance.notifications.push_hosts` (FCM, Mozilla, Apple, `.notify.windows.com`). Frontend: [lib/push.ts](frontend/src/lib/push.ts) (stato, attiva/disattiva, prova; `syncPush()` all'avvio di AppLayout reinvia la sottoscrizione esistente, perché il browser può rinnovarla da solo e il server terrebbe quella scaduta) e card «Notifiche su questo dispositivo» in Impostazioni; su iOS serve la PWA installata (16.4+). **Deploy**: chiavi VAPID per ambiente con `php artisan webpush:vapid --show` → `VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/`VAPID_SUBJECT` (mailto) in `.env.production`, poi `migrate`; senza chiavi il canale resta spento. Cambiare le chiavi invalida tutte le sottoscrizioni.

### Notification classes
[BudgetThresholdNotification](backend/app/Notifications/BudgetThresholdNotification.php), [SavingsGoalRiskNotification](backend/app/Notifications/SavingsGoalRiskNotification.php) e, dal passo 3 dell'[analisi](docs/analysis/NOTIFICATIONS-ANALYSIS.md), [PacInstallmentNotification](backend/app/Notifications/PacInstallmentNotification.php) (dal runner delle ricorrenti, dopo il commit: una per esecuzione anche con più rate arretrate, `warning` se il prezzo è stimato o le quote mancano), [StalePriceNotification](backend/app/Notifications/StalePriceNotification.php) (strumento con quantità > 0 e provider automatico senza quote da `NotificationScanner::STALE_PRICE_DAYS` = 7 giorni, contati dalla creazione se mai quotato), [LargeExpenseNotification](backend/app/Notifications/LargeExpenseNotification.php) (uscite create negli ultimi 2 giorni e datate negli ultimi 7, oltre la soglia in valuta base) e [MonthlySummaryNotification](backend/app/Notifications/MonthlySummaryNotification.php) (primi 7 giorni del mese finanziario, da `ReportService::periodComparison`). Tutte implementano [Dedupable](backend/app/Notifications/Contracts/Dedupable.php) (`dedupKey()`) e si inviano con `User::notifyOnce()` (salta se la chiave esiste già). Il trait `ChannelsFromPreferences` dà `via()`, `toWebPush()` e un `toMail()` generico dai testi di `toArray` (sovrascrivibile); importi nei testi con `App\Support\Money` (formato italiano), date con il `date_format` dell'utente (`FormatsForUser`). `toArray` espone `{key, type (budget|savings_goal), level, title, message, url}`; `toMail` produce una MailMessage con action verso la SPA.

### Scanner & schedule
[NotificationScanner::scan(User)](backend/app/Services/NotificationScanner.php): usa [BudgetAlertService](backend/app/Services/BudgetAlertService.php) (mese corrente) e [SavingsGoalProgressService](backend/app/Services/SavingsGoalProgressService.php) (goal attivi con `target_date`, stato `behind`/`overdue`); invia una notifica solo se `data->key` non è già presente per l'utente. **In tempo reale**: il middleware terminabile [ScanNotificationsAfterWrite](backend/app/Http/Middleware/ScanNotificationsAfterWrite.php) esegue `scan()` dell'utente **dopo l'invio della risposta** a ogni scrittura riuscita (non GET, 2xx) su `transactions`, `budgets`, `savings-goals`, `transactions/import`, `categorization-rules/apply` e `notification-preferences`: una scansione per richiesta, anche per un import di centinaia di righe. Nuove rotte che cambiano spese, budget o obiettivi vanno agganciate allo stesso middleware in `routes/api.php`. La scansione schedulata resta per i cambi dovuti al tempo e alle ricorrenti notturne. Command `php artisan notifications:scan [--user=]` itera gli utenti (`Auth::loginUsingId`/`forgetUser` come `rules:apply`), schedulato alle **07:00** in [routes/console.php](backend/routes/console.php).

Chiavi di dedup: `budget:{status}:{budgetId}:{year}-{month}`, `goal:{status}:{goalId}:{yyyy-mm}` → una notifica per stato/periodo (warning→exceeded o behind→overdue generano una nuova notifica).

### Coda, notifiche nascoste, pulizia (passo 4)
- Le 6 notifiche di avviso sono `ShouldQueue`; `viaConnections()` nel trait tiene il canale `database` su `sync`, quindi la riga in-app esiste subito (dedup immediata) mentre email e push passano dal worker. Sul VPS c'è il servizio `queue`, in sviluppo il servizio `queue` del `docker-compose.yml`. Nei test `QUEUE_CONNECTION=sync`.
- «Elimina» non cancella: imposta `notifications.dismissed_at` (e `read_at`); lista, conteggio e «segna tutte come lette» ignorano le nascoste, `notifyOnce()` le vede ancora → una notifica eliminata non torna alla scansione successiva.
- `notifications:prune [--days=180]`, schedulato la domenica alle 03:30: cancella le notifiche più vecchie (le chiavi di dedup contengono il periodo, oltre 180 giorni non servono).
- Badge: AppLayout ricarica le notifiche ogni 5 minuti a pagina visibile, al ritorno in primo piano e all'arrivo di una push.
- **Email**: `POST /api/notification-preferences/test-email` (throttle 5/min) invia subito una prova con `notifyNow` all'indirizzo delle notifiche; con `MAIL_MAILER=log` risponde 422 spiegandolo; un errore SMTP va nel log e all'utente arriva un messaggio generico. Pulsante «Invia email di prova» in Impostazioni. SMTP OVH in `.env.production`: `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtps`, `MAIL_HOST=ssl0.ovh.net`, `MAIL_PORT=465`, `MAIL_USERNAME`/`MAIL_PASSWORD` della casella, `MAIL_FROM_ADDRESS` dello stesso dominio; poi ricreare `php`, `scheduler` e `queue` (l'`env_file` si legge all'avvio).

### Endpoint `auth:sanctum`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/push-subscriptions/key` | `{public_key}` VAPID (null = push non configurate) |
| POST | `/api/push-subscriptions` | `{endpoint, keys: {p256dh, auth}, content_encoding}` → 204; endpoint di un altro utente viene riassegnato (stesso browser, nuovo account) |
| DELETE | `/api/push-subscriptions` | `{endpoint}`, solo le proprie → 204 |
| POST | `/api/push-subscriptions/test` | Push di prova (`TestPushNotification`, non salvata in-app); 422 senza sottoscrizioni |
| GET | `/api/notifications` | Ultime 50 + `unread_count` |
| POST | `/api/notifications/read-all` | Segna tutte come lette, ritorna `unread_count: 0` |
| POST | `/api/notifications/{id}/read` | Segna come letta, ritorna `unread_count` aggiornato |
| DELETE | `/api/notifications/{id}` | Nasconde (`dismissed_at`), 204 |
| POST | `/api/notification-preferences/test-email` | Email di prova sincrona; 422 se `MAIL_MAILER=log` o se l'invio fallisce |

### Preferenze (per-utente)
Colonna JSON `users.notification_preferences` (cast `array`); default in `User::NOTIFICATION_DEFAULTS`, esposti via `User::notificationPreferences()` / `notificationPreference($key)`:

| Chiave | Default | Effetto |
|--------|---------|---------|
| `email` | `true` | Abilita il canale mail (oltre al kill-switch globale) |
| `email_address` | `null` | Destinazione email custom (`User::routeNotificationForMail`); null = email account |
| `budget` | `true` | Abilita gli avvisi budget nello scanner |
| `savings_goals` | `true` | Abilita gli avvisi obiettivi nello scanner |
| `budget_threshold` | `80` | Soglia % "warning" (passata a `BudgetAlertService::alerts()`, usata anche da `/budgets/alerts`); `100` = solo sforato |
| `pac` | `true` | Avviso dopo le rate PAC registrate dal runner |
| `stale_prices` | `true` | Avviso per quotazioni ferme |
| `monthly_summary` | `true` | Riepilogo del mese chiuso |
| `large_expense` | `false` | Avviso per uscite oltre `large_expense_threshold` (spento di default) |
| `large_expense_threshold` | `500` | Soglia della spesa importante, in valuta base |

API: `GET /api/notification-preferences`, `PUT /api/notification-preferences` ([NotificationPreferenceController](backend/app/Http/Controllers/NotificationPreferenceController.php), merge sui default). Cambiare `email_address` (confronto senza maiuscole e spazi) richiede `current_password`; se l'indirizzo effettivo cambia, al vecchio parte [NotificationAddressChangedNotification](backend/app/Notifications/NotificationAddressChangedNotification.php), anche con le email disattivate nelle preferenze. Le preferenze sono incluse anche in `/api/auth/me` (UserResource). Lo scanner rispetta i toggle e la soglia; `BudgetAlertService::alerts(int $year, int $month, ?float $threshold = null)` ha la soglia parametrica (default `WARNING_THRESHOLD = 80`).

### Frontend
Store Pinia [notifications.ts](frontend/src/stores/notifications.ts) (lista + `unreadCount` + fetch/markRead/markAllRead/remove). [NotificationsView.vue](frontend/src/views/NotificationsView.vue) (`/notifications`): lista con stato letto/non letto, badge `level` colorato, click → segna letta + naviga all'`url`, "segna tutte come lette", elimina. [AppLayout](frontend/src/components/AppLayout.vue) carica le notifiche al mount e mostra un **badge col conteggio non lette** sulla voce "Notifiche" in sidebar.
[SettingsView.vue](frontend/src/views/SettingsView.vue) (`/settings`, voce "Impostazioni" in sidebar) raccoglie quattro card:
1. **Notifiche** — toggle email + email destinazione (con campo «Password attuale» che compare solo se l'indirizzo cambia), toggle budget/obiettivi, soglia budget; salva via `PUT /notification-preferences` e ricarica `auth.fetchMe()`.
2. **Password** — cambio password (`PUT /auth/password`, richiede la password attuale).
3. **Periodo e data** — select `month_start_day` (1–28) e `date_format` con anteprima live; salva via `PUT /auth/preferences` + `auth.fetchMe()` (la preferenza si propaga reattivamente a tutte le view, vedi §6).
4. **Sezioni del menu** — visibilità delle voci di navigazione (solo client, `localStorage`, vedi §9).

## 19. Previsioni e simulazione (estensione)

Risponde alla domanda "**quanto mi resta a fine mese per vivere**" su un orizzonte di 3/6/12/24 mesi, in **baseline** e per ogni **scenario** salvato. Il dato di testa è il `net = entrate − uscite`, calcolato per ogni mese.

### Composizione del forecast
**Entrate previste** per mese = Σ delle `recurring_transactions` di tipo `income` attive che cadono nel mese (espanse via `advance()`), **più** gli `scenario_items` con `type = income` dello scenario selezionato. Le entrate ricorrenti sono l'unica fonte del baseline: un'entrata inserita solo come transazione singola non compare nel forecast.

**Uscite previste** per `(categoria, mese)`:
- se esiste un `budget` per quel mese → `forecast_base = budget.amount` (logica: il budget = quanto pensi di spendere);
- altrimenti → `forecast_base = Σ` ricorrenti `expense` con `category_id` valorizzato che cadono nel mese.
Lo scenario eventualmente selezionato aggiunge `scenario_extra`; il totale uscite di cella è `forecast_base + scenario_extra`. La cella è in **budget breach** quando `forecast_base + scenario_extra > budget`.

**Net residuo** del mese = `entrate − uscite_totali`. Summary aggrega su tutti i mesi: `total_income`, `total_expense`, `total_net`, `min_monthly_net` (+ `min_monthly_net_period`).

### Schema scenari
- **`scenarios`** ([model](backend/app/Models/Scenario.php), `BelongsToUser`): `name`, `description?`, `color?`, `is_active`.
- **`scenario_items`** ([model](backend/app/Models/ScenarioItem.php), `BelongsToUser`): `scenario_id` (cascade), `type` (`expense`/`income`, default `expense` sia in DB sia in `$attributes` del model — senza il default in memoria la risposta del POST avrebbe `type: null`), `account_id?` (`nullOnDelete`, owned-by-user), `category_id?` (`nullOnDelete`, owned-by-user), `description?`, `amount`, `currency` (default `EUR`, allineato automaticamente al conto in UI), `cadence` (`one_time`/`monthly`/`quarterly`/`yearly`), `interval` (default 1), `starts_on`, `ends_on?`.

Gli item `expense` con `category_id = null` confluiscono nella riga "Senza categoria" del breakdown. Gli item `income` **non** hanno riga per categoria (la categoria non li colloca da nessuna parte, e il form la nasconde): si sommano alle entrate del mese, dove alzano `income` e `net` lasciando intatti `expense_total` e la colonna `scenario`, che resta la quota di uscite.

### Endpoint `auth:sanctum`
| Metodo | Path | Note |
|--------|------|------|
| GET | `/api/scenarios` | Lista paginata. Filtro `is_active`. Include `items_count` |
| POST | `/api/scenarios` | `name`, `description?`, `color?`, `is_active?` |
| GET | `/api/scenarios/{scenario}` | Include `items` |
| PATCH/DELETE | `/api/scenarios/{scenario}` | CRUD standard (cascade su items) |
| GET | `/api/scenarios/{scenario}/items` | Nested + `scoped()` |
| POST | `/api/scenarios/{scenario}/items` | `amount`, `cadence`, `starts_on` obbligatori; `type?` (`expense` default/`income`), `account_id?`, `category_id?`, `description?`, `currency?`, `interval?`, `ends_on?` |
| PATCH/DELETE | `/api/scenarios/{scenario}/items/{item}` | CRUD standard, scoped |
| GET | `/api/reports/expense-forecast?months=&scenario_id=` | `months` 1–24 (default 6); con `scenario_id` la risposta include lo scenario meta + l'extra simulato per ogni cella |
| GET | `/api/reports/expense-forecast/compare?months=&scenario_ids[]=` | Restituisce `{baseline, scenarios: [...]}`; senza `scenario_ids` include automaticamente **tutti gli scenari attivi** |

### Logica
[ExpenseForecastService](backend/app/Services/ExpenseForecastService.php):
- `forecast(months, scenarioId?)` — un singolo forecast (baseline o con scenario applicato).
- `compare(months, scenarioIds?)` — un payload con il baseline e un forecast per ogni scenario richiesto.
- Calcola `incomePerMonth` dalle ricorrenti income, aggrega ricorrenti expense per (cat, mese), recupera budget con una sola query, espande gli item dello scenario via `scenarioOccurrences` (cap su `ends_on`).
- Conversione importi nella valuta base utente al tasso della data ([CurrencyConverter](backend/app/Services/CurrencyConverter.php)).

### Frontend
[ForecastView.vue](frontend/src/views/ForecastView.vue) (`/forecast`, voce **"Previsioni"** in sidebar tra Statistiche e Import/Export). La gerarchia visiva mette il **net residuo** in testa:
1. **KPI** scenario applicato: entrate totali, uscite totali, **resta totale** (somma N mesi), mese peggiore.
2. **Tabella mese per mese**: Entrate / Uscite / di cui scenario / **Resta a fine mese** (colorato verde-rosso) / Δ vs baseline.
3. **Confronto scenari**: tabella scenari × mesi con il `net` per ognuno + Totale + Δ baseline (richiama `/expense-forecast/compare`). La riga corrispondente allo scenario selezionato è evidenziata.
4. **Lista scenari** con CRUD inline (nome, colore, descrizione, attivo); bottone "Spese" apre la modale di gestione degli item (descrizione, conto, categoria, valuta, cadenza, date) — la valuta del form si auto-allinea al conto scelto. [LoanCalculator](frontend/src/components/LoanCalculator.vue) calcola la rata di un mutuo o prestito (`src/lib/loan.ts`, piano alla francese in centesimi, anche a +1 e +2 punti) e compila la voce mensile.
5. **Dettaglio uscite per categoria** (collassabile): la vecchia heatmap categoria×mese resta disponibile per chi vuole la composizione delle uscite.

## 9. Per gli agenti: regole operative

1. **Prima di modificare**: leggi sempre questo file e lo stato delle fasi.
2. **Dopo modifiche strutturali**: aggiorna sezioni 3, 4, 7 e la data in cima.
3. **Convenzioni di stack**: non introdurre librerie alternative senza una nota in sezione 6.
4. **Niente fuori scope**: lavora sulla fase corrente, non anticipare fasi successive senza richiesta esplicita.
5. **Comandi**: usa sempre il `Makefile` come riferimento per i comandi standard.
6. **Decisioni architetturali rilevanti**: crea un ADR in `docs/adr/NNNN-titolo.md`.
7. **Analisi di estensioni/task**: file in `docs/analysis/NOME-ANALYSIS.md` (flusso attuale → modifiche → dettaglio fix → impatti e regressioni). In questo progetto le analisi **vanno committate**, in deroga alla regola globale.
