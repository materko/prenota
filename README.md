# Prenota – rezervačný systém pre WordPress

Online rezervačný systém pre salón (náhrada za Bookio): služby, pracovníci, prenájmy, online formulár,
kalendár, e-maily, storno, čakacia listina, zľavové kódy, darčekové poukážky a permanentky,
QR platby (PAY by square), online platby kartou (Stripe), hodnotenia, vernostný program a štatistiky.

## Inštalácia

1. `dist/rezervacie-<verzia>.zip` → WordPress → Pluginy → Pridať nový → Nahrať plugin → Aktivovať.
2. Pri aktivácii vzniknú stránky **Rezervácia** (`[rezervacie]`) a **Darčekové poukážky** (`[rezervacie_poukazky]`).
3. Menu **Rezervácie** → Nastavenia: prevádzka, pracovný čas, e-maily, platby (IBAN / Stripe), poukážky, hodnotenia, vernostný program.
4. Pridať kategórie, služby, pracovníkov (prípadne miestnosti/predmety a prenájmy).

Požiadavky: WordPress 6.2+, PHP 8.0+, MySQL/MariaDB. Pre spoľahlivé pripomienky odporúčame skutočný cron
(`DISABLE_WP_CRON` + systémový cron volajúci `wp-cron.php` každých 5–15 minút).

## Shortcody

| Shortcode | Popis |
|---|---|
| `[rezervacie]` | Rezervačný formulár. Voliteľne `category="ID"`, `service="ID"`, `worker="ID"`. |
| `[rezervacie_poukazky]` | Predaj darčekových poukážok a permanentiek. |
| `[rezervacie_hodnotenia]` | Zverejnené hodnotenia s priemerom. Voliteľne `limit`, `min`, `worker`, `service`. |

## Synchronizácia kalendárov

Administrácia → Rezervácie → **Synchronizácia kalendárov**. Každé pripojenie patrí jednému pracovníkovi alebo celej prevádzke.

| Typ | Rezervácie → kalendár | Udalosti → blokovaný čas | Presun/zmazanie v kalendári → rezervácia |
|---|---|---|---|
| Kalendár Google (Gmail, Workspace) – OAuth | áno | áno | áno |
| CalDAV (Nextcloud, iCloud, Fastmail, SOGo/mailcow, Radicale…) | áno | áno | áno |
| Odber cudzej adresy `.ics` (Outlook, čokoľvek) | – | áno | – |
| Odber rezervácií `.ics` (tajná adresa pre každého pracovníka) | áno, len na čítanie | – | – |

- Zápis rezervácie beží na pozadí (spravidla do minúty), preberanie zmien každých 15 minút alebo tlačidlom „Synchronizovať teraz“.
- Cudzie udalosti (okrem označených ako „voľný čas“) sa ukladajú ako blokované časy; opakované udalosti sa rozvinú.
- Presun udalosti rezervácie v kalendári presunie rezerváciu, zmazanie ju zruší (zákazník dostane e-mail). Dá sa vypnúť – kalendár je potom len zrkadlo a zmenené udalosti sa vrátia späť.
- Poistky: chyba spojenia nikdy nič neruší, zmazanie udalosti sa overuje priamym dotazom a pri podozrivo veľkom počte zmazaní sa preberanie zastaví s chybou.
- Heslá a tokeny sú v databáze zašifrované kľúčom odvodeným zo solí vo `wp-config.php`.
- Google: v Google Cloud Console vytvorte OAuth klienta (webová aplikácia), zapnite Google Calendar API a pridajte presmerovaciu adresu zobrazenú na stránke synchronizácie.

## Vývoj a testy

Lokálne prostredie (Docker vo WSL): WordPress na http://localhost:8080 (admin/admin), e-maily v Mailpite na http://localhost:8025.

```bash
docker compose up -d
docker compose run --rm cli sh /dev-scripts/setup.sh                       # inštalácia + demo dáta
docker compose run --rm cli wp eval-file /dev-scripts/tests/f2-vouchers.php
docker compose run --rm cli wp eval-file /dev-scripts/tests/f2-online.php
docker compose run --rm cli sh -c "wp db query < /dev-scripts/tests/f3-reset.sql && wp eval-file /dev-scripts/tests/f3.php"
docker compose run --rm cli wp eval-file /dev-scripts/tests/f4-sync.php     # kalendáre: CalDAV proti Radicale (:5232), Google simulovaný
docker compose run --rm cli wp eval-file /dev-scripts/tests/f4-admin.php
docker compose run --rm cli wp eval-file /dev-scripts/tests/f6-worker.php   # prístup pracovníka
docker compose run --rm cli wp eval-file /dev-scripts/tests/f7-i18n.php     # jazyky sk, cs, en
docker compose run --rm cli wp eval-file /dev-scripts/tests/f8-kernel.php   # jadro: porty pre WordPress (Bridge)
docker compose run --rm cli wp eval-file /dev-scripts/tests/f9-admin-pages.php   # obrazovky administrácie bez chyby DB
docker compose run --rm cli wp eval-file /dev-scripts/tests/f10-rest.php   # všetky trasy REST, snímok do dev/_rest-snapshot.json
sh dev/tests/f11-pages.sh   # samostatné stránky (poukážka, hodnotenie, QR, .ics) do dev/_pages/ na porovnanie pred a po
sh dev/tests/f12-migrate.sh new.zip after fresh old-<commit>.zip   # aktualizácia zo starej verzie; zipy v C:\tmp\f7, výpis tabuliek do C:\tmp\f7\after
docker compose run --rm cli wp eval-file /dev-scripts/tests/f13-admin-ui.php   # dáta RZV a skripty kalendára (JSON na porovnanie pred a po)
docker compose run --rm cli wp eval-file /dev-scripts/tests/f14-settings.php   # záložky nastavení a uloženie každej záložky (JSON na porovnanie pred a po)
docker compose run --rm cli wp eval-file /dev-scripts/tests/f15-commerce.php   # zľavové kódy, poukážky a platby (JSON na porovnanie pred a po)
docker compose run --rm cli wp eval-file /dev-scripts/tests/f16-stats.php      # HTML štatistík pre 9 období; s argumentom rest odpoveď GET /admin/stats
docker compose run --rm cli wp eval-file /dev-scripts/tests/f17-cruds.php      # ostatné obrazovky CRUD (JSON na porovnanie pred a po); f17-seed.php seed|render|unseed pre HTML
docker compose run --rm cli wp eval-file /dev-scripts/tests/f18-lists.php      # rezervácie, čakacia listina, hodnotenia, kontrola, synchronizácia (JSON na porovnanie pred a po); f18-seed.php seed|render|unseed pre HTML
sh dev/tests/g1-grav.sh   # plugin pre Grav v kontajneri prenota-grav (príprava: sh dev/grav/setup.sh): schéma, REST, e-maily, Scheduler, shortcode
sh dev/tests/g2-grav-admin.sh   # administrácia v Grave (/prenota-admin): účty a oprávnenia prenota.*, REST podľa roly, token relácie, obrazovky admin-ui, preklady, rezervácia správcu a pracovníka
sh dev/tests/g3-grav-pages.sh   # samostatné stránky v Grave (?rzv_voucher, ?rzv_rate, ?rzv_ical, /qr/{id}) s hlavičkami ako vo WordPresse a slovenské triedenie mien v SQLite
sh dev/tests/a1-app.sh   # samostatná app v režimoch sqlite a mysql (príprava: sh dev/app/setup.sh): setup, dve firmy, rezervácia s e-mailom, prihlásenie, roly, stránky jadra, cron
sh dev/tests/a2-app-signup.sh   # samostatná app v režimoch sqlite a mysql: registrácia, overenie e-mailom, skúšobná doba a stavy s posunom času, zmazanie, správa platformy, účty firmy
```

Kontrola kódu (PHP_CodeSniffer s WordPress Coding Standards + PHPCompatibilityWP, PHPStan úroveň 6, `php -l`) – musí prejsť bez chýb aj varovaní:

```bash
sh dev/php.sh composer install      # raz
sh dev/php.sh composer check        # lint + phpcs + phpstan
sh dev/php.sh vendor/bin/phpcbf     # automatická oprava formátovania
```

Jadro bez WordPressu (`core/`, plán v `JADRO-PLAN.md`) má vlastnú kontrolu: PSR-12, PHPStan úroveň 8 bez stubov WordPressu, PHPUnit:

```bash
sh dev/core.sh composer install     # raz
sh dev/core.sh composer check       # phpcs + phpstan + phpunit
```

Testy v `dev/tests/` si vytvoria vlastné dáta (termín o dva týždne, poukážky, kód LETO20) a po sebe upracú. E-maily zachytávajú filtrom `pre_wp_mail`, Mailpit netreba. f5-cennik a f5-skip bez pluginu Listino skončia hlásením „nie je aktívny“.

Pravidlá sú v `phpcs.xml.dist` a `phpstan.neon.dist`. Zámerné výnimky: priame dotazy na vlastné tabuľky (`WordPress.DB.DirectDatabaseQuery`) a skrátený ternárny operátor.

Preklady (slovenčina, čeština; angličtina je v kóde): `sh dev/i18n/build.sh` zostaví `rezervacie/languages/`. Postup a pravidlá sú v `dev/i18n/README.md`.

Administrácia v JS bez WordPressu (`admin-ui/`, F8): vývojový hostiteľ `dev/standalone/router.php` spustí jadro so SQLite a REST API.
Spustenie: `podman run --rm -p 127.0.0.1:8090:8090 -v <repozitár>:/app -w /app php:8.0-cli php -S 0.0.0.0:8090 dev/standalone/router.php`, potom `http://localhost:8090/` (kalendár) `http://localhost:8090/catalog` (služby a kategórie) `http://localhost:8090/settings` (nastavenia), `http://localhost:8090/crud/rzv-coupons` (aj ďalšie obrazovky CRUD, napr. `rzv-services`, `rzv-workers`, `rzv-customers`) `http://localhost:8090/payments` a `http://localhost:8090/stats`, `http://localhost:8090/bookings` (aj `/waitlist`, `/ratings`, `/health`, `/sync`).
Databáza vznikne s ukážkovými dátami v `dev/_standalone/` (zmazaním priečinka sa obnoví). `?worker=ID` ukáže pohľad pracovníka, `?locale=sk_SK` alebo `cs_CZ` jazyk.

Administrácia v Grave: stránky `/prenota-admin` (nastavenie `admin_route`) pre účty s oprávnením `prenota.manage`, `prenota.settings` alebo `prenota.calendar` (správca Gravu má všetky).

Samostatná app bez WordPressu (`app/`, F10): jedna inštalácia pre viac firiem na adresách `<slug>.<základná doména>`.
Kontrola kódu: `sh dev/app/check.sh` (php -l pod PHP 8.0, PSR-12, PHPStan úroveň 8, PHPUnit).
Lokálne prostredie: `sh dev/app/setup.sh` vytvorí pod `prenota-app` (web na `127.0.0.1:8095`, MariaDB na jedno použitie, zachytávač SMTP).
Test `sh dev/tests/a1-app.sh` založí firmy `acme` a `beta-studio` a nechá bežať server; administrácia je na `http://acme.prenota.localhost:8095/admin`.
Ručná inštalácia: `php app/bin/prenota setup`, potom `php app/bin/prenota tenant:create <slug> --name=.. --email=..` a cron `* * * * * php app/bin/prenota cron`.
Registrácia firiem je na základnej doméne (`http://prenota.localhost:8095/`), nová firma je v skúšobnej dobe (predvolene 30 dní).
Správa platformy je na `admin.<základná doména>`; účet: `PRENOTA_PLATFORM_PASSWORD=.. php app/bin/prenota platform:user-create --email=..`.
Stav firmy: `tenant:activate <slug> --until=YYYY-MM-DD [--plan=..]`, `tenant:extend-trial <slug> --days=N`, `tenant:suspend`, `tenant:resume` a `tenant:delete <slug> --confirm=<slug>`.
Náhľad zmien stavu a zmazaní bez zápisu: `php app/bin/prenota cron --dry-run`.
Webový koreň je `app/public`; konfigurácia (práva 600) a priečinok údajov sú mimo neho. Prehľad príkazov: `php app/bin/prenota help`.

Balík na inštaláciu: `python dev/build-zip.py` → `dist/rezervacie-<verzia>.zip`, overenie čistou inštaláciou: `sh dev/test-zip.sh <verzia>` (vo WSL).

Balík pre Grav: `python dev/build-grav-zip.py` → `dist/prenota-grav-<verzia>.zip`, overenie čistou inštaláciou: `sh dev/test-grav-zip.sh <verzia>` (dočasný kontajner z obrazu `prenota-grav`, bez siete). Inštalácia je v `EMBED.md` (Grav).

## Štruktúra

- `rezervacie/rezervacie.php` – hlavný súbor, verzie (`REZERVACIE_VERSION`, `REZERVACIE_DB_VERSION`)
- `rezervacie/includes/` – jadro: `Slots` (voľné termíny), `Booking`, `Pricing`, `Payments`, `Stripe`, `PayBySquare`, `Vouchers`, `Coupons`, `Loyalty`, `Ratings`, `Mailer`, `Rest` (REST `rzv/v1`)
- `rezervacie/includes/sync/` – kalendáre: `Manager` (fronta, preberanie zmien), `Google`, `Caldav`, `Icsurl`, `Ical` (parser/generátor), `Feed` (odber), `Secrets`
- `rezervacie/includes/admin/` – administrácia (kalendár, zoznamy, nastavenia, štatistiky)
- `rezervacie/assets/` – formulár na webe (`widget.js`), doplnky obrazoviek administrácie (`admin.js`), `vendor/qrcode.js` (MIT)
- `admin-ui/` – administrácia v JS nad REST, spoločná pre WordPress, Grav a app: kalendár a editor rezervácie (`calendar.js`, `calendar.css`), služby a kategórie (`catalog.js`, `catalog.css`), nastavenia (`settings.js`, `settings.css`), všeobecný CRUD (`crud.js`), platby (`payments.js`), štatistiky (`stats.js`), zoznamy a kontrola (`lists.js`), synchronizácia kalendárov (`sync.js`), náhrada `wp.i18n` mimo WordPressu (`i18n.js`) a základné štýly hostiteľa (`host.css`)
- `dev/` – Docker, inštalačný skript, testy
