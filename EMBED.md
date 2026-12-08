# Vloženie formulára Prenota na iný web

- Rezervácie, kalendár, e-maily a platby bežia na WordPresse s pluginom (ďalej „web s rezerváciami“).
- Na inom webe je len formulár. Údaje zostávajú na webe s rezerváciami.
- V príkladoch nahraď `https://VAS-WEB` adresou webu s rezerváciami, napr. `https://salon.prenota.sk`.

## Dva spôsoby

| Spôsob | Kedy | Výhoda | Nevýhoda |
|---|---|---|---|
| A. Skript | web dovolí vlastný HTML a skript (Grav, statický web, WordPress, Webnode s HTML blokom) | formulár preberie písmo stránky, výška sa prispôsobí sama | treba vložiť `<script>` |
| B. Iframe | web dovolí len adresu alebo iframe (Wix „Vložiť web“, Google Sites, rôzne stavebnice) | funguje takmer všade | vlastné písmo, bez skriptu pevná výška |

## A. Skript

```html
<div data-prenota></div>
<script src="https://VAS-WEB/wp-content/plugins/rezervacie/assets/embed.js" async></script>
```

| Atribút | Význam |
|---|---|
| `data-service="3"` | formulár len pre službu s ID 3 |
| `data-category="2"` | len služby z kategórie 2 |
| `data-worker="1"` | len pracovník s ID 1 |
| `data-mode="vouchers"` | predaj darčekových poukážok |
| `data-color="#c2185b"` | iná farba ako v nastaveniach |
| `data-preset="light"` | štýl: `theme`, `light`, `dark` alebo `custom` |
| `data-radius="8"` | zaoblenie kariet v px |
| `data-buttons="square"` | tvar tlačidiel: `pill`, `round` alebo `square` |

- Na jednej stránke môže byť viac formulárov. Skript stačí vložiť raz.
- ID služby, kategórie a pracovníka nájdeš v administrácii pri úprave položky (číslo v adrese `edit=`).

## B. Iframe

```html
<iframe data-prenota-frame src="https://VAS-WEB/?prenota_frame=1" title="Rezervácia"
        style="width:100%;border:0;height:900px" loading="lazy"></iframe>
<script src="https://VAS-WEB/wp-content/plugins/rezervacie/assets/embed.js" async></script>
```

- Parametre v adrese: `&service=3`, `&category=2`, `&worker=1`, `&mode=vouchers`, `&accent=%231d4ed8` (farba), `&preset=light`, `&radius=8`, `&buttons=square`.
- Riadok so `<script>` je voliteľný. So skriptom sa iframe prispôsobí výške formulára. Bez skriptu ostane výška 900 px a formulár sa posúva vnútri.
- Ak stavebnica pýta len adresu, zadaj `https://VAS-WEB/?prenota_frame=1` a nastav výšku aspoň 900 px.
- Platba kartou sa otvorí v celom okne, lebo Stripe sa v iframe zobraziť nedá.

## Návody podľa platformy

| Platforma | Postup |
|---|---|
| Grav | plugin Prenota pre Grav, pozri kapitolu „Grav“ nižšie |
| Statický web (HTML) | vlož kód zo spôsobu A na miesto formulára |
| WordPress bez pluginu Prenota | blok „Vlastné HTML“ a kód zo spôsobu A |
| Webnode | blok „HTML kód“ a kód zo spôsobu A (vlastný kód vyžaduje platený balík) |
| Wix | „Pridať → Vložiť kód → Vložiť web“ a adresa `https://VAS-WEB/?prenota_frame=1`, výška 900 px (spôsob B) |
| Google Sites | „Vložiť → Podľa adresy URL“ a adresa zo spôsobu B |
| Iná stavebnica | ak dovolí HTML so skriptom, spôsob A; inak spôsob B |

## Grav

- Plugin Prenota pre Grav má dva režimy. Režim `local` má rezervácie priamo v Grave, s databázou SQLite v `user/data/prenota/`.
- Režim `remote` vloží formulár z WordPressu s pluginom (spôsob A alebo B). Adresu WordPressu zadaj v nastavení `site`.
- Plugin potrebuje Grav 1.7 alebo novší a pluginy `shortcode-core`, `email` a `login`. PHP potrebuje `pdo_sqlite`, intl je voliteľný.

| Krok | Postup |
|---|---|
| 1. Inštalácia | rozbaľ `prenota-grav-<verzia>.zip` do `user/plugins/`, vznikne `user/plugins/prenota`. |
| 2. Pluginy | nainštaluj a zapni `shortcode-core`, `email` a `login`, ak ich Grav ešte nemá. |
| 3. E-mail | nastav plugin Email (odosielateľ `from`, SMTP alebo sendmail). Bez neho e-maily rezervácií neodídu. |
| 4. Nastavenia | v nastaveniach pluginu Prenota (`user/config/plugins/prenota.yaml`) zadaj režim, stránku rezervácie (`booking_route`), jazyk (`locale`, napr. `sk_SK`) a adresu webu pre e-maily z plánovača (`base_url`). |
| 5. Stránka | na stránku z `booking_route` napíš `[prenota]`. Ďalšie tvary: `[prenota service=3]`, `[prenota mode=vouchers]`, `[prenota site="https://VAS-WEB"]` alebo `[prenota frame=true]` (len remote). |
| 6. Plánovač | pridaj do systémového cronu `bin/grav scheduler` každú minútu. Presný riadok vypíše `bin/grav scheduler -i`. Bez neho neodídu pripomienky a nezosynchronizujú sa kalendáre. |
| 7. Administrácia | otvor `/prenota-admin` (nastavenie `admin_route`) ako prihlásený účet. Neprihlásený návštevník ide na `/login`. |
| 8. Účty | správca Gravu má všetky práva. Ďalším účtom daj oprávnenie `prenota.manage` (správa), `prenota.settings` (nastavenia) alebo `prenota.calendar` (pracovník). |

- Prvá požiadavka založí databázu, nastavenia a kľúč `user/data/prenota/secret.key`. Priečinok `user/data/` nesmie byť verejný. Konfigurácia Gravu pre Apache a nginx ho blokuje.
- Pri aktualizácii nahraď priečinok `user/plugins/prenota`. Údaje v `user/data/prenota/` ostanú a schému aktualizuje plugin sám.
- REST je pod `/api/rzv/v1` (nastavenie `rest_prefix`). Odkazy v e-mailoch vedú na stránku rezervácie, poukážku `/?rzv_voucher=…`, hodnotenie `/?rzv_rate=…` a QR platbu `/api/rzv/v1/qr/…`.
- Odber rezervácií `.ics` je na adrese `/?rzv_ical=…`. Adresu ukáže stránka Synchronizácia kalendárov.
- Starý plugin `integrations/grav/prenota` (len vloženie) nový plugin nahrádza.

## Technické poznámky

- `embed.js` stiahne konfiguráciu z `GET /wp-json/rzv/v1/embed/config` a potom načíta `widget.css`, `qrcode.js` a `widget.js` z webu s rezerváciami.
- WordPress bez pekných adries: skript sám skúsi `/?rest_route=/rzv/v1`. Inú adresu REST zadáš atribútom `data-api` na značke `<script>`.
- Formulár volá REST z cudzej domény. CORS hlavičky posiela jadro WordPressu. Server (nginx, CDN, bezpečnostný plugin) ich nesmie odstrániť.
- Stránka `?prenota_frame=1` posiela `Content-Security-Policy: frame-ancestors *`. Táto hlavička má prednosť pred `X-Frame-Options` zo servera.
- Odkazy v e-mailoch (správa a zrušenie rezervácie) vedú na stránku Rezervácia na webe s rezerváciami.
