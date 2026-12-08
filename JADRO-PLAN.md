# Prenota – plán oddelenia jadra od WordPressu

- Stav: návrh z 5. 12. 2026. F0 hotová 5. 12. (verzia 0.6.0, `core/`, opravené testy). F1 hotová 5. 12. (PayBySquare, Ical, Secrets, podpis Stripe, pripomienky v jadre). F2 hotová 5. 12. (porty v `core/src/Port`, `Kernel`, vrstva `includes/bridge`, preklady jadra v POT). F3 hotová 5. 12. (Connection, dialekty, Lock, schéma v jadre, 22 repozitárov, testy nad SQLite aj MySQL). F4 hotová 7. 12. (doména v `core/src/Domain` a `core/src/Calendar/Sync`, `DomainError`, porty Formatter, Options, Scheduler, 638 testov jadra). F5 hotová 7. 12. (`core/src/Api`: Request, Response, Routes, Router, PublicApi, AdminApi, PaymentApi; vrstva `Bridge\Rest`; snímok odpovedí f10-rest pred a po zhodný). F6 hotová 7. 12. (`core/src/Page`: VoucherPage, RatingPage; QR stránka v `PaymentApi`, odber .ics v `Calendar\Sync\Manager::feedPage`; `Response::page`, `Bridge\Page`, `Html::url`; 17 stránok f11-pages pred a po zhodných, 808 testov jadra). F7 hotová 7. 12. (`Storage\Migrator` namiesto `dbDelta` a `migrate_v5`; aktualizácia z 0.3.0, 0.4.0, 0.5.11 a 0.6.0 aj čistá inštalácia dajú rovnaké tabuľky a dáta ako s dbDelta, f-test f12-migrate; 816 testov jadra). F8a (kalendár) hotová 7. 12. (`admin-ui/calendar.js` a `calendar.css` z `admin.js`, trasa `GET /admin/bootstrap`, vývojový hostiteľ `dev/standalone/` bez WordPressu; WordPress používa `admin-ui`). F8b (katalóg) hotová 8. 12. (`admin-ui/catalog.js` a `catalog.css` bez jQuery UI a `wp.apiFetch`, `Catalog\Tree`, `Catalog\CatalogExtras` a `Api\CatalogApi` v jadre, trasy `GET` a `POST /admin/tree` v jadre, `Kernel::bind`; 832 testov jadra). F8c (nastavenia) hotová 8. 12. (`admin-ui/settings.js` a `settings.css`, `Settings\Tabs`, `Saver`, `Sanitizer`, `Hours`, `SettingsExtras` a `Api\SettingsApi` v jadre, trasy `GET` a `POST /admin/settings`, `Config::save`, prístup `Route::SETTINGS`; 875 testov jadra). F8d (platby a poukážky) hotová 8. 12. (všeobecný CRUD `core/src/Admin/Crud` a `admin-ui/crud.js`, obrazovky zľavových kódov, ponuky poukážok a predaných poukážok v `core/src/Admin/Commerce`, stránka Platby `admin-ui/payments.js`, trasy `/admin/crud/{slug}` a `GET /admin/payments`; 910 testov jadra). F8e (štatistiky) hotová 8. 12. (`core/src/Admin/Stats/StatsPage.php`, trasa `GET /admin/stats`, stránka `admin-ui/stats.js`; 922 testov jadra). F8f (ostatné obrazovky CRUD) hotová 8. 12. (služby, prenájmy, kategórie, doplnkové služby, miestnosti, polia formulára, pracovníci, blokované časy, zákazníci a štítky v `core/src/Admin/Records`, obrazovky v `admin-ui/crud.js`; 945 testov jadra). F8g (zoznamy) hotová 8. 12. (zoznam rezervácií, čakacia listina, hodnotenia, kontrola a synchronizácia kalendárov v `core/src/Admin/{Lists,Health,Sync}`, obrazovky `admin-ui/lists.js` a `admin-ui/sync.js`; 983 testov jadra). F9a (Grav: jadro, REST, formulár, e-mail, Scheduler) hotová 8. 12. (plugin `grav/prenota`, f-test g1-grav; 1015 testov jadra). F9b (administrácia v Grave na `/prenota-admin`, účty a roly, token REST, preklady JS `admin-ui/i18n.js`) hotová 8. 12. (f-test g2; 1020 testov jadra). F9c (stránky jadra v Grave, triedenie SQLite `Storage\Collation`, zip `dev/build-grav-zip.py`) hotová 8. 12. (f-test g3 a test zipu; 1039 testov jadra). F9 je hotová. F10a (samostatná app `app/`: firmy podľa subdomény, úložisko SQLite alebo jedna MySQL s predponou, prihlásenie, SMTP, cron cez CLI) hotová 8. 12. (f-test a1; 1072 testov jadra). F10b (verejná registrácia s overením e-mailu, skúška 30 dní a platiace firmy, správa Prenota na `admin.<doména>`, používatelia firmy) hotová 8. 12. (f-test a2; 1077 testov jadra, 28 testov app). F10 je hotová; ďalej nasadenie (server, TLS, DNS `*.doména`) a platby predplatného, obe len so súhlasom.
- Cieľ: jedno jadro v PHP bez WordPressu a nad ním tenká vrstva pre WordPress, Grav a samostatné nasadenie.
- Postup: jadro rastie po častiach vnútri dnešného pluginu. Plugin po každej fáze funguje a prejde testami.
- Súvisí: `PRODUKT-REZERVACIE.md` kap. 6 (poradie platforiem), `EMBED.md` (vložený formulár).

## 1. Stav dnes

| Časť | Riadkov | Väzba na WordPress |
|---|---|---|
| `includes/` bez podpriečinkov | 8 776 | `$wpdb` vo väčšine tried, `WP_Error`, `Settings`, `wp_date`, `do_action` |
| `includes/admin/` | 5 400 | obrazovky administrácie v PHP, okrem kalendára a katalógu |
| `includes/sync/` | 2 297 | HTTP cez `wp_remote_*`, cron, transienty |
| `assets/*.js` | 1 919 | `widget.js` a `embed.js` bez WordPressu, `admin.js` a `catalog.js` s `wp.i18n`, `wp.apiFetch`, jQuery UI |

- Bez väzby na WordPress sú: `PayBySquare`, `Ical`, `Secrets` (okrem `wp_salt`), `Stripe::verify_signature`, `Mailer::reminder_due`.
- `Db` má len 10 pomocných metód. Ostatné SQL je priamo v triedach, s výrazmi len pre MySQL: `GET_LOCK`, `GREATEST()`, `INSERT IGNORE`, `%i`.
- Chyby vracia plugin ako `\WP_Error`. Používa ho 18 súborov.
- Časy sú v DB ako miestny čas webu bez posunu (`Db::now()` = `current_time('mysql')`).
- Triedy sa volajú v kruhu: `Booking`–`Pricing`, `Mailer`–`Payments`, `Payments`–`Vouchers`, `Payments`–`Stripe`, `Tree`–`Cennik`. `Mailer::cron()` spúšťa cron aj iných tried.
- REST obsahuje logiku, ktorá patrí do jadra: opakované blokovanie času v `admin_calendar`, hľadanie zákazníka podľa telefónu, `admin_quickfix`, `throttle`.
- Testy v `dev/tests/` bežia cez WP-CLI proti živému WordPressu. Jadro ich bez WordPressu nevyužije, ich scenáre áno.

## 2. Cieľová stavba

```
materko/prenota
├── core/                 jadro: composer balík parmigiana/prenota-core, PSR-4 Prenota\Core\
│   ├── src/Domain/       termíny, ceny, rezervácie, poukážky, platby, vernosť, hodnotenia
│   ├── src/Api/          REST bez frameworku: pole na vstupe, pole alebo DomainError na výstupe
│   ├── src/Pages/        HTML stránky: tlač poukážky, hodnotenie, QR platba, .ics odber
│   ├── src/Storage/      SQL repozitáre nad rozhraním Connection, dialekt MySQL a SQLite
│   ├── src/Port/         rozhrania, ktoré dodá vrstva (zoznam v kap. 3)
│   ├── schema/           tabuľky a migrácie pre MySQL a SQLite
│   └── tests/            PHPUnit, bez WordPressu, DB v SQLite v pamäti
├── rezervacie/           WordPress plugin = vrstva pre WordPress
├── grav/prenota/         Grav plugin = vrstva pre Grav (fáza F9)
├── app/                  samostatné nasadenie (fáza F10)
└── admin-ui/             administrácia v JS nad REST, spoločná pre Grav a app (fáza F8)
```

- Jadro je v tom istom repozitári. Zmena jadra a vrstvy ide v jednom commite.
- Plugin načíta jadro z `rezervacie/core/`. Pri vývoji sa tam pripojí `core/src` (docker-compose, podman), zip ho tam skopíruje.
- Očakávané hodnoty pre testy jadra vytvára pôvodný kód pluginu (`core/tests/fixtures/`). Výstup jadra sa s nimi zhoduje bajt po bajte.
- Zip pluginu pre WordPress obsahuje kópiu `core/src`. Inštalácia nepotrebuje Composer.
- Plugin zostaví jadro cez `Rezervacie\Bridge\Wp::kernel()` pri prvom použití. Triedy v `includes/bridge/` implementujú porty cez funkcie WordPressu.
- Súbor jadra s textami importuje funkcie: `use function Prenota\Core\__;`. `dev/i18n/build.sh` zlúči texty z `core/src` do `rezervacie.pot`.
- SQL pluginu je v `core/src/Storage/Repository/`. Plugin ho volá cez `Bridge\Wp::repo( X::class )`. `$wpdb` ostáva len v `bridge/`.
- Tabuľky sú v `Prenota\Core\Storage\Schema`. `Storage\Migrator` ich založí a aktualizuje v MySQL aj SQLite. WordPress volá `Migrator::schema()` a `migrateV5()`.
- Testy úložiska bežia nad SQLite v pamäti aj nad MySQL. MySQL potrebuje obraz `prenota-core-php` (`dev/core-php`) a premenné `PRENOTA_TEST_MYSQL_*` (pozri `dev/core.sh`).
- SQLite triedi text podľa bajtov (Č, Š za Z). MySQL triedi podľa jazyka. Jadro preto radí mená v SQLite vlastným triedením `PRENOTA` (F9c).
- Formulár `widget.js` a `embed.js` ostávajú bez zmeny. Cesty REST `rzv/v1/...` ostávajú rovnaké vo všetkých vrstvách.
- Integrácia s Listino (`class-cennik.php`) ostáva len vo vrstve WordPress.

## 3. Rozhrania jadra (porty)

| Port | Úloha | WordPress | Grav | app |
|---|---|---|---|---|
| `Connection` | SQL dotaz, vloženie, transakcia, predpona tabuliek | `$wpdb` | PDO SQLite | PDO SQLite alebo MySQL |
| `Lock` | zámok pri vytvorení rezervácie | `GET_LOCK` | transakcia `BEGIN IMMEDIATE` | podľa DB |
| `Config` | nastavenia (dnes voľba `rzv_settings`) | `get_option` | súbor YAML alebo tabuľka | tabuľka |
| `Translator` | `__`, `_x`, `_n` pre jadro | `\__()` s doménou `rezervacie` | súbory `.l10n.php` | súbory `.l10n.php` |
| `Clock` | teraz a časové pásmo webu | `current_time`, `wp_timezone` | nastavenie Grav | nastavenie |
| `MailTransport` | odoslanie e-mailu s prílohou | `wp_mail` | Grav Email | SMTP |
| `HttpClient` | Stripe, Google, CalDAV, .ics | `wp_remote_request` | cURL | cURL |
| `Events` | udalosti `rezervacie_booking_created` a ďalšie | `do_action` s rovnakým menom | Grav udalosti | jednoduchý zoznam poslucháčov |
| `Urls` | stránka rezervácie, správa rezervácie, základ REST | `get_permalink`, `rest_url` | trasy Grav | nastavenie |
| `Actor` | kto volá: správca, pracovník s ID, verejnosť | roly a `workers.user_id` | účty Grav | vlastné prihlásenie |
| `Secrets` | kľúč na podpisy a šifrovanie | `wp_salt('auth')` | kľúč v konfigurácii | kľúč v konfigurácii |
| `Cache` | throttle a krátke zámky | transienty | Grav cache | súbor alebo APCu |

- Preklady: jadro má vlastné funkcie `Prenota\Core\__()`, `_x()`, `_n()`. `wp i18n make-pot` ich nájde, lebo hľadá meno funkcie. Doména `rezervacie` a súbory v `languages/` ostávajú.
- Súbory `.l10n.php` sú obyčajné polia v PHP. Grav a app ich načítajú bez WordPressu.
- Chyby: jadro vracia `DomainError` (kód, správa, HTTP stav). Vrstva WordPress ho prevedie na `WP_Error`.
- Cron: jadro má `Cron::tick()`. Vrstva ho volá: WP-Cron, Grav Scheduler alebo systémový cron.
- Kruhové volania jadro nahradí udalosťami. Príklad: `Payments` vyšle „zaplatené“, poslucháč pošle e-mail a aktivuje poukážku.
- Časy ostávajú v miestnom čase webu. `Clock` dodá pásmo. Prechod na UTC nie je súčasťou plánu.

## 4. Fázy

| Fáza | Obsah | Hotové, keď | Odhad |
|---|---|---|---|
| F0 | Príprava: vydať 0.6.0, opraviť testy s pevným dátumom, `core/` s PHPUnit, PSR-4 a phpstan, spúšťanie v Podmane | `composer test` v `core/` prejde, f-testy pluginu prejdú | 2 dni |
| F1 | Do jadra presunúť triedy bez WordPressu: `PayBySquare`, `Ical`, `Secrets`, podpis Stripe, `reminder_due`. Staré triedy volajú jadro | unit testy jadra, f-testy pluginu prejdú | 2 dni |
| F2 | Porty z kap. 3 a ich implementácia pre WordPress. Objekt `Kernel` zostaví jadro pri štarte pluginu | plugin beží cez `Kernel`, správanie bez zmeny | 3 dni |
| F3 | Úložisko: `Connection`, dialekty, repozitáre. SQL z tried prejde do repozitárov | repozitáre prejdú testami nad SQLite aj MySQL | 1–2 týždne |
| F4 | Doména: `Slots`, `Pricing`, `Coupons`, `Loyalty`, `Addons`, `Fields`, `Skills`, `Customers`, `Booking`, `Payments`, `Vouchers`, `Waitlist`, `Ratings`, správy e-mailov, synchronizácia kalendárov. Kruhy nahradiť udalosťami | jadro nevolá žiadnu funkciu WordPressu (kontrola phpstan bez stubov WP) | 2 týždne |
| F5 | API: verejné a admin trasy REST ako triedy jadra. Logiku z `class-rest.php` presunúť do jadra | `class-rest.php` je len zoznam trás | 1 týždeň |
| F6 | Stránky: tlač poukážky, hodnotenie, QR platba, odber .ics | vrstva len pošle hlavičky a HTML z jadra | 3 dni |
| F7 | Schéma a migrácie v jadre pre MySQL a SQLite. WordPress ich používa namiesto vlastného `create_tables` | čistá inštalácia aj aktualizácia z 0.6.0 prejdú | 3 dni |
| F8 | Administrácia v JS nad REST (`admin-ui/`): kalendár (z `admin.js`), katalóg, nastavenia, platby a poukážky, štatistiky. Chýbajúce trasy REST do jadra | administrácia beží v prehliadači proti REST bez WordPressu | 3–4 týždne |
| F9 | Grav plugin: jadro so SQLite v `user/data/prenota/`, trasy REST, Scheduler, účty Grav ako `Actor`, stránka s `admin-ui` | rezervácia, e-mail a administrácia fungujú v Grave bez WordPressu | 1–2 týždne |
| F10 | Samostatné nasadenie: `index.php` s trasami, prihlásenie, SMTP, cron cez CLI, inštancia pre každú firmu (`firma.prenota.sk`) | firma sa zaregistruje a rezervuje bez WordPressu | 2 týždne |

- Po F7 je WordPress plugin tenká vrstva. Vtedy vydať verziu 1.0.
- F8 je najväčšia časť. Administrácia WordPressu (5 400 riadkov v PHP) sa pre Grav a app píše nanovo ako JS.
- WordPress môže ostať pri obrazovkách v PHP. Prechod na `admin-ui` je voľba, nie podmienka.
- F4: triedy pluginu sú fasády s rovnakými metódami. Chyby jadra sú `DomainError`, fasáda ich vráti ako `WP_Error` (`Bridge\Errors::call`).
- F4: kruhy medzi triedami ostali ako priame volania. `Kernel::get()` vytvorí službu až pri prvom volaní, preto kruh nevadí. Udalosti sa nepridali.
- F4: `Tree`, `Cennik` (napojenie na plugin Listino) a `Health` (administrácia) ostali vo WordPresse. Stránky (tlač poukážky, hodnotenie, odber .ics) idú do jadra v F6.
- F4: návratová adresa OAuth Google je koncový bod WordPressu. Jadro ju dostane ako parameter.
- F5: `class-rest.php` je zoznam trás. Trasy `/admin/tree`, `/admin/quickfix` (Listino) a `/qr/{id}` (stránka, F6) obsluhuje `RestLocal` vo WordPresse.
- F5: jadro a plugin kontroluje phpstan s `phpVersion: 80000`. Kontrola našla typ `true` (PHP 8.2) v `Booking::canCustomerCancel`.
- F6: stránku zostaví jadro ako `Response::page`. Vrstva zostaví `Request` z `$_GET`, `$_POST` a metódy, `Bridge\Page::send` pošle stav, `nocache_headers`, hlavičky a telo.
- F6: pri neznámom tokene jadro vráti `null` a WordPress zobrazí bežnú stránku (ako predtým). Trasa `/qr/{id}` je v jadre, `RestLocal` obsluhuje len strom a rýchlu opravu.
- F7: `Migrator` opakuje pravidlá dbDelta pre MySQL: pridá tabuľku, stĺpec (na koniec) a index, zmení typ a predvolenú hodnotu v úvodzovkách. Nič nezmaže.
- F7: na MariaDB `Migrator` aj dbDelta pri každej aktualizácii prepíšu celočíselné stĺpce (`bigint(20)` proti `BIGINT`). Výsledok je rovnaký, správanie sa nemení.
- F7: SQLite dostane chýbajúcu tabuľku, stĺpec a index. Typ stĺpca SQLite nemení. `Migrator::run()` je vstup pre Grav a app (schéma, v5, verzia v `rzv_db_version`).
- F7: chyba príkazu nezastaví migráciu. WordPress chyby zapíše cez `error_log`, rovnako ako dbDelta. Oprávnenia, stránky, cron a predvolené nastavenia ostali v `Install`.
- F8: `admin-ui` je čistý JS bez kroku build (rozhodnuté 7. 12.). WordPress načíta kalendár z `admin-ui` (jeden kód pre všetky vrstvy).
- F8a: `admin-ui/calendar.js` je kalendár, editor a okno. Doplnky obrazoviek WordPressu (obrázok, hodiny, pracovník, kontrola) ostali v `assets/admin.js` a volajú `window.RzvAdmin`.
- F8a: hostiteľ odovzdá `window.RZV`: `api`, `headers` alebo `nonce` a dáta z `AdminApi::bootstrap`. WordPress ich odovzdá cez `wp_localize_script` v rovnakom tvare ako predtým.
- F8a: texty idú cez `wp.i18n`, ak ho hostiteľ načíta. Bez neho ostanú anglické; preklady pre Grav a app prídu s F9.
- F8a: pri vývoji sa `admin-ui` pripojí do `rezervacie/admin-ui` (docker-compose, podman), zip ho tam skopíruje. `dev/i18n/build.sh` ho pripojí tiež, aby JSON prekladov mal cestu `admin-ui/calendar.js`.
- F8a: overenie: dáta `RZV` pred a po zhodné (f13-admin-ui), HTML kalendára a editora v prehliadači pred a po zhodné, vo vývojovom hostiteľovi kalendár, úprava a nová rezervácia fungujú.
- F8b: strom služieb a kategórií (`Catalog\Tree`) je v jadre. Cenník, kontrola služieb a odkazy WordPressu dodá `Bridge\CatalogExtras` cez `Kernel::bind`; bez neho platia prázdne predvolené hodnoty.
- F8b: `admin-ui/catalog.js` má vlastný presun riadkov s pravidlami jQuery UI sortable 1.14 (tolerance pointer, connectWith, výška položiek v neaktuálnom zozname 0). Hostiteľ odovzdá `window.rzvCatalogHost`: `api`, `headers` alebo `nonce`, `query`, `links`.
- F8b: overenie: odpovede REST stromu pred a po zhodné, HTML katalógu pred a po zhodné, 7 presunov myšou dá rovnaké poradie ako jQuery UI, vo vývojovom hostiteľovi `/catalog` presun a uloženie fungujú.
- F8c: záložky a polia nastavení sú v jadre (`Settings\Tabs`). Filter `rezervacie_settings_tabs` a akcia `rezervacie_settings_saved` ostali cez port Events v rovnakom tvare.
- F8c: WordPress dodá cez `Kernel::bind` zoznam stránok a poznámku o vložení (`Bridge\SettingsExtras`) a funkcie WordPressu na čistenie vstupu (`Bridge\Sanitizer`). Jadro má vlastné funkcie pre Grav a app.
- F8c: prístup k nastaveniam vo WordPresse ostal `manage_options` (`Actor::settings()`, `Route::SETTINGS`).
- F8c: overenie: f-test f14-settings (záložky v en_US a sk_SK a 34 uložení) pred a po zhodný, HTML všetkých 11 záložiek v prehliadači zhodné so starou stránkou, vo vývojovom hostiteľovi `/settings` uloženie funguje.
- F8d: všeobecný CRUD je v jadre (`Admin\Crud\Engine`, `Fields`, `Screen`, `Registry`) a vie všetky typy polí z `class-crud.php`. Bunky zoznamu a polia typu html zostaví server ako HTML; akcie riadkov sú dáta (`op`, `href`).
- F8d: na jadro prešli len obrazovky `rzv-coupons`, `rzv-voucher-types`, `rzv-vouchers` a `rzv-payments`. Ostatné obrazovky CRUD ostali v PHP (`class-crud.php`) a filter `rezervacie_admin_cruds` platí len pre ne.
- F8d: akcie admin-post `rzv_voucher_action` a `rzv_payment_paid` nahradili trasy REST.
- F8d: overenie: f-test f15-commerce (uloženia, chyby, zoznamy, formuláre, zmazanie, akcie, platby) pred a po zhodný, HTML 22 stránok v prehliadači zhodné so starými stránkami (okrem odkazov akcií, ktoré obsluhuje JS), f15-seed pripraví a odstráni ukážkové dáta.
- F8d: stránkovanie v `crud.js` má texty „« Previous“ a „Next »“ bez prekladu (pôvodne preklad WordPressu); prejaví sa až pri viac ako 50 záznamoch.
- F8e: `StatsPage` vráti obdobie, ukazovatele, rezervácie po dňoch a tabuľky ako dáta; HTML zostaví `stats.js` rovnako ako stará stránka.
- F8e: texty z formátu (peniaze, čísla) dekóduje jadro z entít HTML, lebo WordPress vracia `&nbsp;` a admin-ui píše text cez textContent. Rovnaká oprava platí pre sumy na stránke Platby (F8d).
- F8e: overenie: f-test f16-stats (HTML starej stránky pre 9 období, režim rest pre odpoveď trasy), porovnanie v jsdom zhodné pre všetkých 9 období, kontrola v prehliadači.
- F8e: zvýraznenie predvoľby „Posledných 30 dní“ chýba ako v starej stránke; riadky so zhodnou hodnotou majú v tabuľkách náhodné poradie.
- F8f: filter `rezervacie_admin_cruds` ostal verejný. Dostane prázdne pole, lebo všetky vstavané obrazovky CRUD sú v jadre (`Admin\Crud\Registry`).
- F8f: obrazovky, ktoré filter pridá, vykreslí stará trieda `class-crud.php` v PHP. V menu sú za obrazovkami jadra, s nadpisom obrazovky ako textom položky.
- F8f: filter nevie zmeniť ani nahradiť obrazovku jadra. Definícia so slugom obrazovky jadra sa vynechá.
- F8f: definície obrazoviek sú v `CatalogScreens`, `StaffScreens` a `CustomerScreens`; časti z WordPressu (používatelia, odpojenie od cenníka, export zákazníkov) sú v `RecordExtras` s mostom `class-recordextras.php`.
- F8f: hodiny a strom zručností pracovníka obsluhuje `crud.js`; tlačidlo médií ostalo v `admin.js` cez delegovanie.
- F8f: overenie: f-test f17-cruds (zoznamy, 62 formulárov, 46 uložení, zmazania, stránkovanie) pred a po zhodný, f17-seed a porovnanie 47 stránok v jsdom zhodné (okrem odkazov Zmazať a skrytých polí nonce, ktoré obsluhuje JS), kontrola v prehliadači.
- F8f: staré správanie ostalo aj tam, kde je zvláštne (napr. chýbajúce pole sa uloží ako 0, zmazanie nechá odkazy v iných tabuľkách); zoznam je v správe f17 a opravy patria do samostatnej fázy.
- F8f: f9-admin-pages kontroluje len obrazovky z `Admin::cruds()`, preto má 15 kontrol namiesto 45.
- F8g: zoznam rezervácií, čakacia listina, hodnotenia, kontrola a synchronizácia kalendárov sú v jadre (`Admin\Lists`, `Admin\Health`, `Admin\Sync`). Obrazovky sú v `admin-ui/lists.js` a `admin-ui/sync.js`.
- F8g: vo WordPresse ostal návrat OAuth Google (admin-post `rezervacie_google_oauth`). Jeho hlášku v transiente zobrazí najbližšie načítanie `GET /admin/sync`.
- F8g: vo WordPresse ostala rýchla oprava kontroly (`POST /admin/quickfix` a `assets/admin.js`) a stiahnutie CSV cez admin-post `rzv_export`.
- F8g: odkaz exportu s nonce a texty stránkovania dodá `Bridge\ListsExtras`. Bez neho `lists.js` stiahne CSV cez `GET /admin/export`.
- F8g: cenník BS Cenník, odkaz na aktualizáciu pluginu a stav stránky rezervácie dodá `Bridge\HealthExtras`. `Rezervacie\Health` je fasáda pre bublinu v menu a pre katalóg.
- F8g: adresu návratu OAuth dodá `Bridge\SyncExtras`. Akcie synchronizácie vrátia hlášku a cieľ (zoznam alebo formulár) v odpovedi REST.
- F8g: REST nevráti heslo CalDAV ani Client Secret, len príznak uloženej hodnoty. Adresy odberov .ics s tokenom vráti rovnako ako stará stránka.
- F8g: trasy REST nahradili admin-post `rzv_status` a `rezervacie_sync_*`. Zlý nonce dá 403 a chýbajúce oprávnenie 401 (predtým `wp_die`).
- F8g: staré správanie ostalo aj tam, kde je zvláštne (napr. neznámy stav filtra hodnotení zobrazí všetko, uloženie neznámeho pripojenia hlási „Uložené.“).
- F8g: overenie: f18-lists pred a po zhodný okrem mapovaných rozdielov (nonce akcií, presmerovanie a `wp_die` proti odpovedi REST). Porovnanie 26 stránok z f18-seed v jsdom je zhodné.
- F8g: f9-admin-pages uzná aj prázdny kontajner obrazovky JS, lebo kontajner Kontroly má len 50 B.
- F8g: „Môj kalendár“ je kalendár z F8a (`calendar.js`) pre rolu pracovníka a nepotreboval zmenu.
- F8 ďalej: v PHP ostali len stránky pre WordPress: Prepojenie s cenníkom (plugin Listino), Import a export katalógu a obrazovky, ktoré pridá filter `rezervacie_admin_cruds`. Ďalej F9 (Grav).
- F9a: plugin `grav/prenota` zostaví `Kernel` v `Layer::kernel()`. Jadro, formulár a preklady do neho skopíruje `dev/grav/sync.sh` (`core/`, `assets/`, `languages/`).
- F9a: REST beží pod nastavením `rest_prefix` (predvolene `/api/rzv/v1`). Plugin api Gravu 2 smeruje len `/api/v1`, preto sa trasy nebijú. Prefix pod `/api/v1` plugin odmietne a použije predvolený.
- F9a: požiadavky REST spracuje `Api\Dispatcher` jadra (chyby v tvare REST WordPressu, 401 bez prihlásenia a 403 s prihlásením). Odpoveď ide cez `Grav::close()` hneď v `onPluginsInitialized`.
- F9a: udalosti jadra idú cez `ListenerEvents` a zároveň ako udalosť Gravu `onPrenota…` (napr. `rezervacie_booking_created` → `onPrenotaBookingCreated`). Filter vráti `$event['value']`.
- F9a: nastavenia sú v `user/data/prenota/settings.json` (`FileConfig`), voľby v `options.json` (`FileOptions`). Predvolené hodnoty sú z `Settings\Defaults`, ktoré používa aj WordPress.
- F9a: kľúč jadra je v `user/data/prenota/secret.key` (64 znakov hex, práva 600), vznikne pri prvom spustení. Nastavenie `secret` ho môže nahradiť.
- F9a: `FileLock` a SQLite s `busy_timeout` a WAL nahrádzajú zámky MySQL. Migrácia beží pod zámkom pri prvej požiadavke.
- F9a: Grav Scheduler má úlohy `prenota-cron` (`Cron::tick`, každých 15 minút) a `prenota-queue` (jednorazové udalosti `OptionsScheduler`, každú minútu). Jednorazové udalosti bežia aj po odpovedi REST v `onShutdown`.
- F9a: shortcode `[prenota]` zapíše do stránky zástupný prvok. `onOutputGenerated` ho pri každej požiadavke nahradí formulárom, preto token `rzv_manage` funguje aj s cache stránok.
- F9a: e-maily idú cez plugin Email (`$grav['Email']`) s prílohou .ics. Dátumy formátuje `TranslatedFormatter` s názvami dní a mesiacov z prekladov.
- F9a: `Settings\Defaults`, `Page\Widget` a `Cron` sú v jadre; WordPress ich volá z `class-settings.php` a `class-frontend.php`. `CurlHttpClient` je v jadre pre Grav a app.
- F9b: administrácia v Grave je stránka pluginu pod nastavením `admin_route` (predvolene `/prenota-admin/<slug>` so slugom stránky WordPressu, kalendár je `/prenota-admin`).
- F9b: admin2 (Grav 2) vie pridať stránku pluginu ako webový komponent (`admin-next/pages/<slug>.js`) a položku menu cez `onApiSidebarItems`.
- F9b: admin2 prihlasuje cez JWT pluginu API a pustí len účty s `api.access`. Skripty admin-ui sú IIFE nad prvkami dokumentu a cookie relácie.
- F9b: preto beží administrácia na vlastnej stránke s prihlásením pluginu Login. Neprihlásený návštevník ide na `/login` a po prihlásení sa vráti.
- F9b: oprávnenia `prenota.manage`, `prenota.settings` a `prenota.calendar` sú v `grav/prenota/permissions.yaml`. Plugin ich zaregistruje cez `PermissionsRegisterEvent`, editor účtov admin2 ich ponúkne.
- F9b: správca je účet s `admin.super`, `api.super` alebo `prenota.manage`. Nastavenia a synchronizáciu kalendárov smie `admin.super`, `api.super` alebo `prenota.settings`.
- F9b: `workers.user_id` je číslo, preto účet Grav dostane stále ID vo voľbe `prenota_accounts` (`GravAccounts`). Správca vyberie účet vo formulári pracovníka ako vo WordPresse.
- F9b: pracovník je účet s `prenota.calendar`, ktorý je vybraný pri aktívnom pracovníkovi. Bez prepojenia je účet hosť.
- F9b: token relácie je HMAC kľúča aplikácie z ID relácie Grav a mena účtu (`Security\SessionToken`). Stránka ho odovzdá v `nonce`, skripty ho pošlú v hlavičke `X-WP-Nonce`.
- F9b: `Dispatcher` dostane stav tokenu. Zlý token prihláseného účtu dá 403 `rest_cookie_invalid_nonce` pri každej trase, ako vo WordPresse.
- F9b: chýbajúci token prihláseného účtu dá 403 `rest_cookie_invalid_nonce` pri trase správy. WordPress bez nonce berie používateľa ako hosťa a vráti 401.
- F9b: bez platného tokenu je prihlásený účet pre jadro hosť. Formulár na stránke dostane token prihláseného účtu ako vo WordPresse.
- F9b: `admin-ui/i18n.js` nahradí `wp.i18n` mimo WordPressu (`__`, `_x`, `_n`, `_nx`, `sprintf`, `setLocaleData`). Výraz plural-forms vyhodnotí parser bez eval.
- F9b: Grav a vývojový hostiteľ (`?locale=sk_SK`) vložia pred skript súbor JED JSON `rezervacie-<jazyk>-<md5>.json`. md5 je z cesty `admin-ui/<súbor>.js` (overené pre všetkých 8 súborov).
- F9b: menu má poradie a texty WordPressu. Stránky Prepojenie s cenníkom a Import a export sú len vo WordPresse.
- F9b: tlačidlo knižnice médií a rýchla oprava v Kontrole sú v Grave skryté (`assets/admin-shell.css`). Ostane pole adresy obrázka a odkaz na úpravu záznamu.
- F9b: export zákazníkov je stránka `rzv-export` s tokenom v `_wpnonce`, návrat z Google je stránka `rzv-google-oauth`. Obe robia to isté ako admin-post vo WordPresse.
- F9b: export rezervácií ide cez `GET /admin/export`, lebo Grav nedodá `ListsExtras`.
- F9b: `host.css` je v `admin-ui/`, lebo ho používa Grav aj vývojový hostiteľ. `dev/grav/sync.sh` skopíruje do pluginu `admin-ui/`, `assets/admin.css` a JSON prekladov.
- F9b: overenie: f-test g2-grav-admin (účty a role, 36 volaní REST podľa roly, token, 23 obrazoviek, preklady, rezervácia správcu a pracovníka), test v jsdom (kalendár, CRUD s uložením, nastavenia, zoznam rezervácií, pracovník).
- F9b: pole „WordPress user“ vo formulári pracovníka má v Grave text WordPressu. Nový text by zmenil POT.
- F9c: Grav obsluhuje samostatné stránky jadra na adresách WordPressu: `?rzv_voucher`, `?rzv_rate` a `?rzv_ical` na ľubovoľnej ceste webu (`Pages`).
- F9c: QR platba `/qr/{id}` a návrat zo Stripe `/stripe/return` sú trasy REST jadra, obsluhuje ich `Rest` od F9a.
- F9c: poradie je ako vo WordPresse: najprv odber .ics (`init`), potom poukážka a hodnotenie (`template_redirect`).
- F9c: odber .ics odpovie vždy, pri zlom tvare alebo tokene prázdnou stránkou 404. Neznámy token poukážky alebo hodnotenia ukáže bežnú stránku Grav.
- F9c: hlavičky stránky sú hlavičky jadra a `nocache_headers()` WordPressu (`Expires` z roku 1984, `Cache-Control` s `no-store`).
- F9c: v režime remote plugin samostatné stránky neobsluhuje, lebo údaje sú vo WordPresse.
- F9c: `PdoConnection` zaregistruje pri každom spojení SQLite triedenie `PRENOTA` (`Storage\Collation`).
- F9c: `Dialect::orderBy()` pripíše `COLLATE PRENOTA` k stĺpcom `name`, `first_name`, `last_name`, `label` a `title`. MySQL vráti radenie bez zmeny.
- F9c: `orderBy()` volajú `Tables::all`, `AdminListRepository::rows` a `RestRepository::searchCustomers`. Tým idú cez neho všetky radenia podľa mena.
- F9c: triedenie nerozlišuje veľké a malé písmená ani diakritiku, ako collation `*_ci`. Pri zhode rozhodne ďalší stĺpec radenia (napr. `id`).
- F9c: slovenčina triedi samostatne ä, č, ch, ô, š a ž, čeština č, ch, ř, š a ž, ako `utf8mb4_slovak_ci` a `utf8mb4_czech_ci`.
- F9c: Grav odovzdá jazyk webu (`siteLocale`). Bez jazyka platia všeobecné pravidlá ako `utf8mb4_unicode_ci`, napr. v testoch jadra a vo vývojovom hostiteľovi.
- F9c: `Collator` z rozšírenia intl sa použije, ak pozná jazyk webu. Inak triedi vlastná tabuľka písmen s rovnakým výsledkom.
- F9c: intl v obraze Gravu (ICU 78) nemá dáta pre sk a vráti pravidlá root, preto slovenčinu v Grave triedi tabuľka písmen.
- F9c: schéma sa nemení. `COLLATE` je len v dotaze, preto súbor databázy otvorí aj nástroj bez triedenia `PRENOTA`.
- F9c: `dev/build-grav-zip.py` zostaví `dist/prenota-grav-<verzia>.zip` s obsahom ako `dev/grav/sync.sh`. Verzia je z `grav/prenota/blueprints.yaml`.
- F9c: `dev/test-grav-zip.sh` nainštaluje zip do dočasného kontajnera Gravu bez siete a kontajner potom zmaže.
- F9c: popis poľa používateľa vo formulári pracovníka dodá `RecordExtras::userLabel()`. WordPress má „WordPress user“, Grav text „User“ (Používateľ), zoznam msgid sa nemení.
- F9c: pomocný text toho poľa spomína rolu WordPressu aj v Grave, lebo nový text by zmenil POT.
- F9c: úvod obrazoviek CRUD má ďalej relatívne odkazy `admin.php?page=`. `urls()->admin` dá vo WordPresse úplnú adresu a HTML by sa zmenilo.
- F9c: skript stránky v Grave tieto odkazy prepíše ďalej, lebo rovnaké odkazy má aj `admin-ui/calendar.js`.
- F9c: overenie: g3-grav-pages (stránky, hlavičky, neznáme tokeny, slovenské triedenie zákazníkov a služieb), testy jadra pre triedenie nad SQLite a porovnanie s MySQL, čistá inštalácia zipu.
- F10a: samostatná app je v `app/` (menný priestor `Prenota\App`, PHP 8.0, bez Composera pri behu). Vstup je `app/public/index.php`, príkazy sú v `app/bin/prenota`.
- F10a: jedna inštalácia obsluhuje viac firiem. Firmu určí hlavička Host `<slug>.<base_domain>`; port sa ignoruje.
- F10a: iná doména, samotná základná doména, neplatný slug a neznáma firma dajú 404 bez prístupu k údajom firmy.
- F10a: slug má tvar `^[a-z0-9][a-z0-9-]{1,30}$` (s `D`, bez znaku nového riadku na konci). Rezervované mená (`www`, `api`, `admin` a ďalšie) nie sú slug.
- F10a: konfigurácia je súbor PHP mimo webového koreňa (predvolene `app/config/app.php`, premenná `PRENOTA_APP_CONFIG`). Príkaz setup ho zapíše s právami 600.
- F10a: kľúč inštalácie (64 znakov hex) vznikne v setup a nikde sa nevypíše. Kľúč firmy (port Secrets) je HMAC kľúča inštalácie a slugu.
- F10a: režim úložiska platí pre celú inštaláciu. Režim sqlite má súbor `data/tenants/<slug>/prenota.sqlite` s predponou `rzv_` a zámok `FileLock`.
- F10a: režim mysql má jednu databázu s predponou `t_<slug>_rzv_` (pomlčka → podčiarkovník) a zámok `GET_LOCK` s menom firmy (`MysqlLock` s menným priestorom).
- F10a: najdlhší názov tabuľky má pri slugu s 31 znakmi najviac 64 znakov. Dlhé meno zámku `MysqlLock` skráti s md5.
- F10a: register firiem je tabuľka `prenota_tenants` (`App\Registry`), v režime sqlite v `data/registry.sqlite`. Má stav, plán, `trial_ends_at`, `paid_until` a `created_at`.
- F10a: stavy sú `trial`, `active`, `past_due`, `expired` a `suspended`. Zmena stavu mení len riadok registra, údaje firmy ostanú na mieste.
- F10a: `tenant:create` má `--status` (predvolene `active`) a `--trial-days` (predvolene 30 pri stave trial). `tenant:list` ukáže stav a dátumy a má filter `--status`.
- F10a: app zatiaľ stav neuplatňuje; firma v každom stave funguje. Pravidlá skúšobnej doby patria do F10b.
- F10a: založenie firmy robí `App\Provisioner` (záznam v registri, schéma, účet vlastníka s rolou settings). Rovnakú triedu použije registrácia v F10b.
- F10a: nastavenia a voľby firmy sú v databáze firmy, tabuľka `app_options` (`Support\DbOptions`, `Support\OptionsConfig`, nastavenia v kľúči `rzv_settings`).
- F10a: dôvod: oba režimy majú jedno miesto údajov, záloha firmy je jedna databáza a viac serverov nepotrebuje zdieľaný disk pre nastavenia.
- F10a: účty firmy sú v tabuľke `app_users` (e-mail, meno, rola, `password_hash`, obnova hesla). Rola settings je správca s nastaveniami, manager správca bez nich, worker pracovník.
- F10a: pracovník je účet s rolou worker, ktorý je vybraný pri aktívnom pracovníkovi (`workers.user_id`). Bez prepojenia je účet hosť.
- F10a: tabuľky `app_users` a `app_options` sú v `Schema::app()`, mimo `Schema::mysql()` a `Schema::tables()`. Vytvorí ich len `Migrator::app()`.
- F10a: WordPress volá `Migrator::schema()` a `migrateV5()`, Grav `Migrator::run()`. Ani jeden nevolá `app()`, preto tabuľky app vo WordPresse ani v Grave nevzniknú.
- F10a: prihlásenie je na `/login`, `/logout` a `/password-reset` (stránky `Page\LoginPage` jadra). Heslá sú `password_hash`, najmenej 10 znakov.
- F10a: relácia je súbor PHP v `data/sessions` (cookie `prenota_sid`, HttpOnly, SameSite=Lax, Secure pri https, bez domény). Prihlásenie dá relácii nové ID, relácia patrí jednej firme a vyprší po 12 hodinách nečinnosti.
- F10a: po 10 neúspešných prihláseniach z jednej adresy za hodinu je prihlásenie zablokované (429, `Api\Throttle` nad cache firmy). Úspešné prihlásenie počítadlo vynuluje.
- F10a: formuláre prihlásenia majú token relácie v `_wpnonce`. Token REST je `Security\SessionToken` v `X-WP-Nonce` alebo `_wpnonce`, stavy 401 a 403 sú ako v Grave.
- F10a: obnova hesla odpovie vždy rovnako. Odkaz platí hodinu a jeden raz; v databáze je len sha256 tokenu.
- F10a: menu, obrazovky a skripty administrácie zostaví `Page\AdminShell` jadra pre Grav aj app. Štýl `assets/admin-shell.css` z F9b je teraz `admin-ui/shell.css`.
- F10a: samostatné stránky jadra (`?rzv_ical`, `?rzv_voucher`, `?rzv_rate`) obsluhuje `Page\StandalonePages` pre Grav aj app. Predvolené nastavenia s funkciami dodá `Defaults::callbacks()`.
- F10a: e-maily idú cez `Support\SmtpTransport` (STARTTLS, TLS, AUTH PLAIN a LOGIN, prílohy cez `Support\MimeMessage`). Odosielateľ je adresa platformy s menom firmy, Reply-To je `business_email`.
- F10a: cache firmy je `Support\FileCache` v `data/tenants/<slug>/cache`. Adresy dodá `App\TenantUrls` z hostiteľa firmy.
- F10a: `php app/bin/prenota cron` z cronu systému každú minútu spustí pre každú firmu jednorazové udalosti a raz za 15 minút `Cron::tick`. Jadro firmy sa po každej firme zruší (`Kernel::reset`).
- F10a: webová stránka nastavenia nie je; inštaláciu nastaví len príkaz `setup`.
- F10a: overenie: f-test a1-app v oboch režimoch (setup, register, oddelenie firiem, rezervácia s e-mailom a .ics v zachytávači SMTP, prihlásenie, token, roly, obnova hesla, stránky jadra, cron), unit testy app a jadra.
- F10b: hostitelia sú tri. Základná doména má registráciu (`App\SignupPages`), `admin.<base>` správu platformy (`App\PlatformPages`) a `<slug>.<base>` firmu. Cookie relácie nemá doménu, preto relácia platformy k firme neprejde.
- F10b: registrácia má polia názov firmy, adresa (slug), meno vlastníka, e-mail, heslo a súhlas s podmienkami (`signup.terms_url`).
- F10b: registrácia má token CSRF v relácii, skryté pole `website` a limit pokusov z jednej adresy za hodinu (`App\RateLimit` nad `data/platform/cache`).
- F10b: čakajúca registrácia je v tabuľke `prenota_signups` (`App\Signups`) s sha256 tokenu a `password_hash`. Odkaz platí 24 hodín (`signup.token_hours`).
- F10b: nový odkaz je najskôr po 60 sekundách a najviac 5-krát; starý odkaz potom neplatí. Odpoveď na žiadosť o nový odkaz je vždy rovnaká.
- F10b: odkaz z e-mailu (GET) ukáže tlačidlo na potvrdenie. Firmu založí až POST, preto ju nezaloží skener odkazov v pošte.
- F10b: POST rezervuje riadok podmieneným UPDATE, `Provisioner::createFromSignup` založí firmu v stave trial a `password_hash` sa z riadku zmaže.
- F10b: vlastníka prihlási jednorazový token `/welcome` (platí 120 sekúnd), potom ide presmerovanie na `/admin` firmy. Cieľ presmerovania vždy zostaví app z URL firmy.
- F10b: pravidlá stavu sú v jednej triede `App\TenantPolicy`. Používajú ju REST, administrácia, verejná stránka, e-maily (`App\MailGuard`) a cron (`App\Lifecycle`).
- F10b: platný stav vypočíta TenantPolicy z registra a času. Trial po `trial_ends_at` je expired, active po `paid_until` je past_due a past_due po lehote je expired.
- F10b: matica stavov (zápis / prihlásenie / noindex / e-maily): trial áno / áno / áno / denný limit, active a past_due áno / áno / nie / bez limitu.
- F10b: matica stavov: expired nie (REST 402 `rzv_tenant_expired`) / áno / áno / len e-maily účtov, suspended nie (REST 403 `rzv_tenant_suspended`) / nie / áno / len e-maily účtov.
- F10b: GET, HEAD a OPTIONS idú vo všetkých stavoch. Odkaz na správu rezervácie ukáže rezerváciu aj vo firme bez zápisu; verejný formulár je „dočasne nedostupný“.
- F10b: administrácia má pruh stavu (`rzv-tenant-banner`): „Skúška do <dátum>“, po splatnosti s dátumom konca lehoty, len na čítanie s odkazom na platbu (`platform.pay_url`).
- F10b: MailGuard počíta e-maily firmy za deň UTC vo voľbe `prenota_mail_day`. `system()` pustí e-maily účtov (obnova hesla, pozvánka) aj vo firme bez zápisu; limit skúšky platí aj tu.
- F10b: predvolené hodnoty sú v `Config::LIFECYCLE`, `SIGNUP` a `PLATFORM` a dajú sa zmeniť v konfigurácii: skúška 30 dní, limit 50 e-mailov, lehota past_due 14 dní, zmazanie 60 dní.
- F10b: cron (`App\Lifecycle`) zapíše zmeny stavu a pošle upozornenia 7, 1 a 0 dní pred koncom skúšky v kalendárnych dňoch pásma firmy. Každé upozornenie ide raz (stĺpec `notices`).
- F10b: pri prechode na expired cron nastaví `delete_at` na neskorší z dátumov „začiatok stavu + 60 dní“ a „teraz + 7 dní“ a pošle e-mail. Upozornenie pred zmazaním ide 7 dní vopred.
- F10b: zmazanie robí `Storage::deleteData`. V režime mysql zmaže len existujúce tabuľky s menom predpona firmy + meno zo `Schema::tables()` alebo `Schema::app()`.
- F10b: dôvod: firma `acme` a firma `acme-rzv` majú predpony `t_acme_rzv_` a `t_acme_rzv_rzv_`. Žiadne meno tabuľky schémy nezačína na `rzv_`, preto sa mená neprekryjú (test).
- F10b: v režime sqlite zmaže priečinok firmy len vtedy, keď leží priamo v `data/tenants`, má meno slugu a nie je symlink.
- F10b: `cron --dry-run` vypíše plánované zmeny a nič nezmení. Cron preskočí udalosti firmy bez zápisu a zmaže čakajúce registrácie po platnosti.
- F10b: aktiváciu robí správca ručne: `tenant:activate <slug> --until=YYYY-MM-DD [--plan=..]`, `tenant:extend-trial`, `tenant:suspend`, `tenant:resume` a `tenant:delete` (s potvrdením slugom).
- F10b: `tenant:delete` a akcia Zmazať v správe platformy len naplánujú zmazanie (stav suspended a `delete_at` o 24 hodín). Zmaže ho cron; obnovenie plán zruší.
- F10b: správa platformy má vlastné účty (`prenota_platform_users`, príkaz `platform:user-create`), prihlásenie s limitom a CSRF a zoznam firiem s filtrom stavu a hľadaním.
- F10b: každá akcia správcu a cronu so zmenou stavu alebo zmazaním je v `data/audit.log` (riadky JSON, bez hesiel a tokenov).
- F10b: rola settings spravuje účty firmy na `/admin/rzv-users`: zoznam, nový účet s pozvánkou (odkaz platí 3 dni), odkaz na heslo, vypnutie a zapnutie. Vlastný účet nevypne.
- F10b: register dostal stĺpce `status_since`, `delete_at` a `notices`. `Registry::install` ich doplní do tabuľky z F10a.
- F10b: PHP 8.4+ otvorí SQLite triedou `Pdo\Sqlite` (`createCollation`), preto PHP 8.5 nehlási zastarané `sqliteCreateCollation`. PHP 8.0 až 8.3 používa `PDO`.
- F10b: texty app (`Prenota\App\__`) zbiera `dev/i18n/build.sh` z `app/src` do jedného POT s textami pluginu a jadra.
- F10b: overenie: f-test a2-app-signup v oboch režimoch (registrácia, overenie, posun času, stavy, zmazanie, správa platformy, účty firmy), a1-app, unit testy app a jadra.

## 5. Pravidlá počas prestavby

- Jedna fáza = jedna vetva a jeden alebo viac commitov. `main` vždy funguje.
- Pred každým commitom: unit testy jadra, f-testy pluginu v Podmane, `composer check` (phpcs a phpstan).
- Stará trieda ostáva ako fasáda, kým ju niečo volá. Mazať až keď `grep` nič nenájde.
- Mená udalostí (`rezervacie_*`) a cesty REST sa nemenia.
- Tabuľky a stĺpce sa nemenia. Aktualizácia na bs.japira.eu nepotrebuje migráciu dát.
- Na bs.japira.eu nasadiť až vydanie s prejdenými testami a len so súhlasom.

## 6. Riziká

| Riziko | Opatrenie |
|---|---|
| Dvojitá rezervácia v SQLite (bez `GET_LOCK`) | `Lock` cez `BEGIN IMMEDIATE`, test s dvoma súbežnými procesmi |
| Iné správanie SQL v SQLite (`GREATEST`, `IF`, dátumy) | metódy dialektu, každý repozitár testovaný na oboch DB |
| Prechod letného času (časy bez posunu v DB) | test `Slots` pre posledný víkend v marci a októbri |
| Regresia vo WordPresse počas F3–F5 | f-testy po každej triede, fasády |
| Preklady z jadra nenájde `make-pot` | overené v F2: `build.sh` zlúči POT z `core/src` (skúšobné texty `__`, `_x`, `_n` sa v POT objavili) |
| Rozsah F8 | začať kalendárom, ktorý už je JS aplikácia |

## 7. Rozhodnutia pred začiatkom

| Otázka | Možnosti | Najistejšia voľba |
|---|---|---|
| Kde je jadro | rovnaký repozitár `materko/prenota` / samostatný repozitár | rovnaký repozitár (jeden commit pre jadro aj vrstvu) |
| Minimálne PHP | 8.0 (dnes) / 8.1 (enum, readonly) | 8.1; testovací Grav beží na PHP 8.5, WordPress na bs.japira.eu overiť |
| Poradie po F7 | F8 → F9 Grav → F10 app / F8 → F10 app → F9 Grav | podľa kap. 6 produktu: Grav pred app |
| DB pre app | SQLite pre každú firmu / jedna MySQL s predponou | SQLite pre každú firmu (oddelené dáta, jednoduchá záloha) |
