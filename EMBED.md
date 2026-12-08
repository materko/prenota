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
| Grav | plugin `grav/prenota` (od F9a) potrebuje pluginy `shortcode-core` a `email`. Do `user/plugins/prenota` ho s jadrom, formulárom a prekladmi zatiaľ skopíruje `dev/grav/sync.sh` (zip príde v F9c). Režim `local` má rezervácie priamo v Grave (SQLite v `user/data/prenota/`). Režim `remote` s adresou webu v nastavení `site` vloží formulár z WordPressu spôsobom A alebo B. Na stránke napíš `[prenota]`, `[prenota service=3]`, `[prenota mode=vouchers]`, `[prenota site="https://VAS-WEB"]` alebo `[prenota frame=true]` (len remote). Pripomienky potrebujú v systémovom crone `bin/grav scheduler` každú minútu (riadok vypíše `bin/grav scheduler -i`). Starý plugin `integrations/grav/prenota` (len vloženie) nový plugin nahrádza. |
| Statický web (HTML) | vlož kód zo spôsobu A na miesto formulára |
| WordPress bez pluginu Prenota | blok „Vlastné HTML“ a kód zo spôsobu A |
| Webnode | blok „HTML kód“ a kód zo spôsobu A (vlastný kód vyžaduje platený balík) |
| Wix | „Pridať → Vložiť kód → Vložiť web“ a adresa `https://VAS-WEB/?prenota_frame=1`, výška 900 px (spôsob B) |
| Google Sites | „Vložiť → Podľa adresy URL“ a adresa zo spôsobu B |
| Iná stavebnica | ak dovolí HTML so skriptom, spôsob A; inak spôsob B |

## Technické poznámky

- `embed.js` stiahne konfiguráciu z `GET /wp-json/rzv/v1/embed/config` a potom načíta `widget.css`, `qrcode.js` a `widget.js` z webu s rezerváciami.
- WordPress bez pekných adries: skript sám skúsi `/?rest_route=/rzv/v1`. Inú adresu REST zadáš atribútom `data-api` na značke `<script>`.
- Formulár volá REST z cudzej domény. CORS hlavičky posiela jadro WordPressu. Server (nginx, CDN, bezpečnostný plugin) ich nesmie odstrániť.
- Stránka `?prenota_frame=1` posiela `Content-Security-Policy: frame-ancestors *`. Táto hlavička má prednosť pred `X-Frame-Options` zo servera.
- Odkazy v e-mailoch (správa a zrušenie rezervácie) vedú na stránku Rezervácia na webe s rezerváciami.
