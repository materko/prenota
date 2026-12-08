# Preklady pluginu Prenota

- Texty v kóde sú po anglicky (americká angličtina). Text domain je `rezervacie`.
- Preklady sú v `rezervacie/languages/`: `rezervacie.pot` (šablóna), `rezervacie-<jazyk>.po`, `.mo`, `.l10n.php` a `.json` pre skripty administrácie.
- Preklad nainštalovaný do `wp-content/languages/plugins/` má prednosť pred súborom v plugine.
- Jazyky v plugine: slovenčina (`sk_SK`), čeština (`cs_CZ`) a angličtina (texty v kóde, `en_US`).
- Nový jazyk, spôsob 1: skopíruj `rezervacie.pot` na `rezervacie-<jazyk>.po`, prelož ho (napr. v Poedit) a spusti `sh dev/i18n/build.sh <jazyk>`.
- Nový jazyk, spôsob 2: `python -X utf8 dev/i18n/export_src.py <jazyk> 5` rozdelí slovenský preklad do `dev/i18n/_src/`. Preklad každej časti zapíš do `dev/i18n/<jazyk>/partN.json` (kľúč `t`), potom spusti `sh dev/i18n/build.sh sk_SK cs_CZ <jazyk>`.
- Zoznam jazykov plugin zistí sám zo súborov v `languages/`. Kód netreba meniť.
- Pre jazyk s inými tvarmi množného čísla doplň riadok do `PLURAL` v `build_po.py`.
- Právne texty (obchodné podmienky, ochrana údajov) prispôsob zákonom krajiny. Český preklad odkazuje na ČOI, ÚOOÚ a zákony ČR. Text má skontrolovať právnik.
- Formulár pre zákazníka posiela jazyk stránky. E-maily zákazníkovi idú v jazyku, v ktorom rezervoval (stĺpec `locale` pri zákazníkovi a poukážke).
- `dev/i18n/map/*.json` obsahuje pôvodné slovenské texty k anglickým. Z nich vzniká `rezervacie-sk_SK.po`.
- `dev/i18n/cs_CZ/*.json` obsahuje český preklad. Z neho vzniká `rezervacie-cs_CZ.po`.
- Úprava v `.po` súbore má prednosť pred slovníkom JSON a ostane aj po ďalšom `build.sh`.
- Test: `dev/tests/f7-i18n.php`.

## Pravidlá pre texty v PHP

- Text pre používateľa obaľ funkciou: `__( 'Text', 'rezervacie' )`, pri výpise `esc_html__()` alebo `esc_attr__()`.
- Text domain píš vždy ako reťazec `'rezervacie'`, nikdy premennou. Inak ho `wp i18n make-pot` nenájde.
- Text s premennou zapíš cez `sprintf()`. Pri dvoch a viac premenných použi číslované `%1$s`, `%2$s`.
- Na riadok pred volaním s premennou daj komentár `/* translators: %s: názov služby */` (po anglicky).
- Množné číslo: `_n( '%d service', '%d services', $n, 'rezervacie' )`. Slovenčina a čeština majú 3 tvary (1, 2–4, 5 a viac).
- Krátke slovo s viacerými významami (Cancelled pri rezervácii aj platbe) dostane kontext: `_x( 'Cancelled', 'booking status', 'rezervacie' )`.
- Formát dátumu: `_x( 'n/j/Y', 'date format', 'rezervacie' )` (slovensky `j. n. Y`). Formát času `H:i` sa neprekladá.
- HTML značky drž mimo prekladu. Odkaz v texte vlož cez `sprintf()` a `%s`.
- `__()` nesmie byť v konštante, v predvolenej hodnote vlastnosti ani parametra. Takú hodnotu vráť z metódy.
- `__()` sa smie volať až od akcie `init`. Texty sa načítajú na `init` s prioritou 0.
- Neprekladaj: kľúče, názvy nastavení, slugy, triedy CSS, cesty REST, hodnoty v databáze, názvy shortcodov, symboly šablón `{meno}`, `{sluzba}` a ďalšie.
- Komentáre v kóde ostávajú, ako sú.

## Pravidlá pre texty v JavaScripte

- `admin.js`, `admin-ui/calendar.js`, `admin-ui/catalog.js`, `admin-ui/settings.js`, `admin-ui/crud.js`, `admin-ui/payments.js`, `admin-ui/stats.js`, `admin-ui/lists.js` a `admin-ui/sync.js` (administrácia): `__( 'Text', 'rezervacie' )` cez `wp.i18n`. Skript má vo WordPresse závislosť `wp-i18n` a `wp_set_script_translations()`. Skripty `admin-ui` bez `wp.i18n` ukážu anglické texty.
- `widget.js` beží aj na cudzích weboch bez WordPressu. Texty berie len z `cfg.i18n`, ktoré pripraví `Frontend::i18n()` v PHP.
- `embed.js` beží na cudzom webe pred načítaním konfigurácie. Texty pred načítaním má v malom slovníku podľa jazyka stránky.

## Mapovanie na slovenčinu (`dev/i18n/map/<skupina>.json`)

```json
[
  { "msgid": "Booking confirmed", "sk": "Rezervácia potvrdená" },
  { "msgid": "Cancelled", "msgctxt": "booking status", "sk": "Zrušená" },
  { "msgid": "%d service", "msgid_plural": "%d services", "sk": ["%d služba", "%d služby", "%d služieb"] }
]
```

- `sk` je pôvodný slovenský text z kódu, s rovnakými zástupnými znakmi (`%s`, `%1$s`) ako anglický text.
- Pri množnom čísle je `sk` pole s 3 tvarmi: 1, 2–4, 5 a viac.
