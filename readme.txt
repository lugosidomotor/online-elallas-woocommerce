=== Online elállás WooCommerce-hez ===
Contributors: lugosidomotor
Tags: woocommerce, elállás, withdrawal, 45/2014, 2023/2673
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
WC requires at least: 7.0
WC tested up to: 11.3
Stable tag: 2.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Kétlépcsős online elállási funkció („elállási gomb”) WooCommerce webáruházakhoz a 2023/2673/EU irányelv és a 45/2014. (II. 26.) Korm. rendelet szerint.

== Description ==

**Megjegyzés:** a bővítmény a szerző saját WooCommerce webáruházához készült; a szövegek és alapértékek ehhez igazodnak, ezért más boltban alapos tesztelés nélkül ne használd élesben. Egyedi implementációhoz: https://lugosidomotor.hu. A szövegek nem minősülnek jogi tanácsadásnak.

* Szerveroldalon kikényszerített kétlépcsős folyamat külön „Elállás megerősítése” lépéssel (PRG / 303).
* Megváltoztathatatlan, csak olvasható audit-rekord hivatkozási számmal, még az e-mail-küldés előtt mentve.
* Pontos WooCommerce rendelés + számlázási e-mail egyeztetés (HPOS-kompatibilis), belső rendelés-megjegyzés.
* Tartós adathordozós e-mail visszaigazolás három fokozatban (teljes / minimális / kézi), belső értesítő, egyszeri újrapróbálás.
* Honeypot, nonce, munkamenet-süti, atomi zár, lépcsőzetes kvóták, Cloudflare-tudatos IP, cache-tiltás.
* Beállítási oldal a cégadatoknak; normál bővítményként és mu-pluginként is működik.

== Installation ==

1. Töltsd fel a ZIP-et (Bővítmények → Új hozzáadása → Bővítmény feltöltése) és kapcsold be – vagy másold az `online-elallas-woocommerce.php` fájlt a `wp-content/mu-plugins/` mappába.
2. Hozz létre egy `elallas` slugú oldalt a `[elallas_urlap]` shortcode-dal.
3. Add meg a cégadatokat: Elállások → Beállítások.

== Changelog ==

= 2.2.0 =
* Első nyilvános kiadás: konfigurálható cégadatok, beállítási oldal, `[elallas_urlap]` shortcode, mu-plugin és normál bővítmény mód, visszafelé kompatibilis tárolás az `ap-elallas.php` mu-pluginnal, uninstall (a nyilatkozatokat megtartja), egységtesztek és CI.
