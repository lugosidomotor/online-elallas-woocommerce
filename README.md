> [!WARNING]
> **Saját webáruházra fejlesztve.** Ezt a bővítményt a saját WooCommerce webáruházam online elállási funkciójához fejlesztettem, és ott fut élesben. A szövegek, alapértékek és folyamatok ehhez igazodnak, ezért más boltban alapos tesztelés nélkül ne használd élesben.
> **Egyedi implementáció:** ha a saját webáruházadra szabott változatra (pl. egyedi rendelésszámok, más nyelv, ERP/CRM-integráció) van szükséged, keress bátran a [lugosidomotor.hu](https://lugosidomotor.hu) oldalon keresztül.
>
> **Built for my own store.** I developed this plugin for the online withdrawal function of my own WooCommerce store, where it runs in production. Texts, defaults and flows are tuned to that store — test thoroughly before using it elsewhere. **Custom implementation:** for a version tailored to your shop, feel free to get in touch via [lugosidomotor.hu](https://lugosidomotor.hu).

> [!IMPORTANT]
> **Nem jogi tanácsadás.** A szövegek a 2023/2673/EU irányelven és a 45/2014. (II. 26.) Korm. rendeleten alapulnak, de nem helyettesítik a jogi szakértőt. Élesítés előtt egyeztesd őket a saját ÁSZF-eddel és adatkezelési tájékoztatóddal.

<p align="center">
  <a href="https://github.com/lugosidomotor/online-elallas-woocommerce/releases/latest"><img src="https://img.shields.io/github/v/release/lugosidomotor/online-elallas-woocommerce?style=flat-square&color=1e6f3d" alt="Latest Release" /></a>
  <a href="https://github.com/lugosidomotor/online-elallas-woocommerce/actions/workflows/release.yml"><img src="https://img.shields.io/github/actions/workflow/status/lugosidomotor/online-elallas-woocommerce/release.yml?style=flat-square&label=CI" alt="CI Status" /></a>
  <img src="https://img.shields.io/badge/PHP-8.0%E2%80%938.4-777BB4?style=flat-square" alt="PHP 8.0-8.4" />
  <img src="https://img.shields.io/badge/WooCommerce-7.0%2B%20%7C%20HPOS-96588A?style=flat-square" alt="WooCommerce HPOS Ready" />
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-GPL--2.0--or--later-10B981?style=flat-square" alt="License GPL-2.0-or-later" /></a>
</p>

# Online elállás WooCommerce-hez

Kétlépcsős **online elállási funkció („elállási gomb”)** WooCommerce webáruházakhoz.

2026. június 19-től a webáruházaknak a **2023/2673/EU irányelv** (a 2011/83/EU irányelv új 11a. cikke) és a módosított **45/2014. (II. 26.) Korm. rendelet** szerint online, könnyen elérhető elállási funkciót kell biztosítaniuk. Ennek a lényege:

- a fogyasztó egy űrlapon megadja az adatait;
- egy külön **„Elállás megerősítése”** lépéssel véglegesíti a nyilatkozatot;
- a vállalkozás **tartós adathordozón**, indokolatlan késedelem nélkül visszaigazolja a beérkezést.

A bővítmény ezt egyetlen PHP-fájlban valósítja meg, külső szolgáltatás és függőség nélkül. Normál bővítményként és mu-pluginként is működik.

---

## Funkciók

- **Kétlépcsős folyamat, kikényszerítve a szerveren.** Adatok → összegző és ellenőrző képernyő → „Elállás megerősítése” → visszaigazolás. Minden lépés POST → 303 → GET mintát követ (PRG), így frissítéskor nem küldi újra az űrlapot.
- **Tartós, csak olvasható audit-napló.** Minden nyilatkozat egy privát bejegyzéstípusba kerül:
  - egyedi hivatkozási számot kap (`EL-ÉÉÉÉHHNN-<azonosító>`);
  - rögzül a pontos időpont és a nyilatkozat teljes szövege;
  - **még az e-mail-küldés előtt** mentődik;
  - csak `manage_woocommerce` jogosultsággal (rendszergazda, boltkezelő) látható, kézzel nem hozható létre.
- **WooCommerce-rendelés egyeztetése.** A rendelésszámot és a számlázási e-mail-címet pontosan veti össze a rendeléssel (`#TESZT-001`-ből nem csinál `#1`-et).
  - Egyezés esetén belső megjegyzést tesz a rendelésre.
  - Kifelé soha nem árulja el, hogy létezik-e a rendelés.
  - HPOS-kompatibilis.
- **Háromféle ügyfél-visszaigazolás:**

  | Mód | Mikor | Mit kap az ügyfél |
  | :--- | :--- | :--- |
  | `full` | A rendelés és az e-mail-cím egyezik (5 levél / óra / cím) | Teljes visszaigazolás a nyilatkozat szövegével és a visszaküldési tájékoztatóval |
  | `minimal` | Nincs egyezés (1 / 30 perc / cím, 3 / 30 perc / IP, 30 / óra összesen) | Rövid átvételi nyugta a beküldött szöveg nélkül, így visszaélésre (phishing) nem használható |
  | `manual_deferred` | Kvóta felett | Nem megy automatikus levél; a belső értesítő jelzi, hogy kézi visszaigazolás kell |

- **Belső értesítő** a boltnak, felhasználói `Reply-To` fejléc nélkül, admin linkkel. Ha a levél nem megy ki, egyszer újrapróbálja WP-Cronnal 5 perc múlva.
- **Spam- és visszaélés-védelem:**
  - honeypot mező és nonce;
  - HttpOnly munkamenet-süti: a piszkozat és a nyugta csak a beküldő böngészőjében látszik;
  - adatbázis-szintű atomi zár dupla kattintás ellen;
  - lépcsőzetes kvóták.
- **Cloudflare-tudatos IP.** A `CF-Connecting-IP` fejlécet csak akkor fogadja el, ha a kérés valóban Cloudflare-tartományból jön.
- **Cache-tiltás az elállási oldalon:** `DONOTCACHEPAGE`, `no-store` és LiteSpeed-fejléc (WP Rocket, LiteSpeed, Cloudflare).
- **Adatminimalizált napló.** A WooCommerce-naplóba csak technikai adat kerül (hivatkozási szám, státuszok), személyes adat nem.
- **Beállítási oldal** a cégadatoknak: márka, cégnév, székhely, visszaküldési cím, telefon, e-mail, ÁSZF, adatkezelés. Ellenőrzőlistával.

## Folyamat

```mermaid
sequenceDiagram
    participant F as Fogyasztó
    participant W as WordPress (template_redirect)
    participant DB as Adatbázis
    participant M as wp_mail
    F->>W: 1. Adatok (POST review + nonce + honeypot)
    W->>DB: piszkozat (transient, munkamenet-sütihez kötve)
    W-->>F: 303 → összegző képernyő
    F->>W: 2. „Elállás megerősítése” (POST confirm)
    W->>DB: atomi zár → WooCommerce-egyeztetés → audit-rekord (privát CPT)
    W->>M: belső értesítő + ügyfél-visszaigazolás (full / minimal / kézi)
    W-->>F: 303 → visszaigazolás hivatkozási számmal
    M--)W: hiba esetén egyszeri újrapróbálás 5 perc múlva (WP-Cron)
```

---

## Telepítés

### A) Normál bővítményként (ajánlott)

1. Töltsd le a **`online-elallas-woocommerce.zip`** fájlt a [legfrissebb kiadásból](https://github.com/lugosidomotor/online-elallas-woocommerce/releases/latest).
2. WP Admin → **Bővítmények → Új hozzáadása → Bővítmény feltöltése**, majd **Telepítés most** és **Bekapcsolás**.

### B) mu-pluginként (nem kapcsolható ki véletlenül)

Másold az `online-elallas-woocommerce.php` fájlt ide: `wp-content/mu-plugins/`. Más fájl nem kell.

### Beállítás (mindkét esetben)

1. Hozz létre egy közzétett oldalt **`elallas`** slug-gal (pl. „Elállás”), és tedd bele a shortcode-ot:
   ```text
   [elallas_urlap]
   ```
2. **WP Admin → Elállások → Beállítások:** add meg a cégadatokat. A fenti ellenőrzőlista mutatja, mi hiányzik még.
3. Helyezz el egy könnyen megtalálható linket az oldalra (pl. láblécben, fiókoldalon, rendelés-visszaigazoló e-mailben): **„Elállás a szerződéstől”**.
4. Küldj be egy tesztnyilatkozatot egy valós rendelésszámmal és a hozzá tartozó számlázási e-maillel. A bejegyzésnek meg kell jelennie az **Elállások** menüben, és mindkét e-mailnek meg kell érkeznie.

> **E-mail kézbesítés:** a bővítmény a `wp_mail()`-t használja. Éles boltban SMTP-bővítmény (pl. WP Mail SMTP) és hitelesített küldő domain (SPF/DKIM) erősen ajánlott, mert a visszaigazolás jogi kötelezettség.

## Beállítások

| Mező | Mire jó | Alapérték |
| :--- | :--- | :--- |
| Márka / webáruház neve | Megjelenik a nyilatkozatban, az e-mailek tárgyában és aláírásában | A webhely neve |
| Cégnév | A nyilatkozat címzettje és az adatkezelő (pl. „Minta Kft.”) | – |
| Székhely | A nyilatkozatban és a teljes visszaigazolásban | – |
| Visszaküldési cím | A visszaigazoló képernyőn és e-mailben | – |
| Telefonszám | Személyes átadás egyeztetése, e-mail aláírás | – |
| Értesítési és válaszcím | Ide megy a belső értesítő, az ügyfél ide válaszol | Admin e-mail |
| ÁSZF URL | A teljes visszaigazoló e-mailben | – |
| Adatkezelési tájékoztató URL | Az űrlap adatkezelési szövegében | WordPress adatvédelmi oldal |
| Elállási oldal slugja | Ezen az oldalon él a cache-tiltás és a feldolgozás | `elallas` |
| Visszaküldés költsége | A vállalkozás viseli, vagy a jogszabályi alapszöveg | Jogszabályi alapszöveg |

Kódból is felülírható, pl. több környezet esetén:

```php
add_filter( 'wcel_settings', function ( $s ) {
    $s['email'] = 'elallas@pelda.hu';
    return $s;
} );
```

## Adattárolás és GDPR

- **Mit tárol:** név, e-mail-cím, rendelésszám, opcionális dátum és termékek, a nyilatkozat szövege, időbélyeg, a WooCommerce-ellenőrzés eredménye és az e-mailek státusza. A rekord privát bejegyzés (`ap_elallas` típus), `post_author = 0`.
- **IP-cím:** nem kerül a rekordba. A kvótákhoz csak a hash-e kerül egy legfeljebb 30 perces transientbe.
- **Süti:** egy technikailag elengedhetetlen, HttpOnly munkamenet-süti (`ap_elallas_sid`, 2 óra).
- **Megőrzés:** a rekordok törlése a vállalkozás döntése a saját megőrzési szabályai szerint. **A bővítmény törlése szándékosan nem törli a nyilatkozatokat**, csak a beállításokat és az ütemezéseket.

## Átállás a korábbi `ap-elallas.php` mu-pluginról

Ez a bővítmény a korábbi, beégetett cégadatokkal futó `ap-elallas.php` mu-plugin általánosított utódja. A **tárolási kulcsok változatlanok**, így:

- a már rögzített nyilatkozatok ugyanúgy látszanak az **Elállások** menüben (`ap_elallas` bejegyzéstípus, `_ap_*` meták);
- a régi `[ap_elallas_urlap]` shortcode továbbra is működik;
- a folyamatban lévő munkamenetek és az ütemezett újrapróbálások sem vesznek el.

Lépések:

1. Töltsd fel és kapcsold be ezt a bővítményt. Amíg a régi fájl még megvan, ez a bővítmény nem indul el, csak figyelmeztet.
2. Töröld a `wp-content/mu-plugins/ap-elallas.php` fájlt.
3. Add meg a cégadatokat: **Elállások → Beállítások**.

## Fejlesztőknek

| Hook | Típus | Leírás |
| :--- | :--- | :--- |
| `wcel_settings` | filter | A teljes beállítástömb felülírása |
| `wcel_cloudflare_cidrs` | filter | Cloudflare IP-tartományok listája |
| `wcel_retry_mail` | action | Egyszeri e-mail-újrapróbálás (WP-Cron) |

```bash
php tests/plugin.test.php      # 40+ egységteszt WordPress nélkül (CIDR, IP, szövegek, beállítások)
bash scripts/build-zip.sh      # telepíthető ZIP a dist/ mappába
```

A CI minden pushnál PHP 8.0–8.4 alatt lefuttatja a teszteket. `v*` tagre GitHub Release készül a ZIP-pel.

### Ismert korlátok

- A felület és a szövegek magyar nyelvűek, a magyar jogszabályokra hivatkoznak.
- Az automatikus rendelés-egyeztetés a WooCommerce rendelésazonosítójára épül. Egyedi rendelésszámozó bővítménynél (ahol a rendelésszám eltér az azonosítótól) a nyilatkozat kézi ellenőrzésre kerül. Ehhez egyedi implementáció kérhető.

---

## English summary

**Online withdrawal function ("withdrawal button") for WooCommerce**, built for Hungarian law: EU Directive 2023/2673 (new Article 11a of Directive 2011/83/EU) and Government Decree 45/2014, applicable from 19 June 2026.

What it does:

- a server-enforced two-step flow with an explicit "Confirm withdrawal" step;
- immutable audit records stored before any e-mail is sent;
- exact WooCommerce order and billing e-mail matching that never reveals whether an order exists;
- durable-medium e-mail confirmations in three tiers (full, minimal, manual);
- honeypot, nonce, session cookie and atomic lock;
- Cloudflare-aware rate limits and cache bypass.

It is a single PHP file and works as a regular plugin or as a mu-plugin. The UI and texts are in Hungarian. Not legal advice.

## License

[GPL-2.0-or-later](LICENSE)
