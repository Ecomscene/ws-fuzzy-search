# WS Fuzzy Search

Typo-tolerante WooCommerce productzoek tegen het eigen catalogus-vocabulaire.
"Hary Poter" → "Harry Potter". Corrigeert nooit naar woorden buiten de eigen
catalogus en routeert herkende thema's en categorieen naar een exacte `tax_query`.

Instelbaar via **WooCommerce → Fuzzy Search**.

## Installatie

1. Download de laatste `ws-fuzzy-search.zip` van de [Releases](https://github.com/Ecomscene/ws-fuzzy-search/releases)-pagina.
2. WordPress admin → Plugins → Nieuwe plugin → Plugin uploaden.
3. Activeren. WooCommerce is vereist.

## Automatische updates

De plugin checkt zelf `releases/latest` van deze repo (12u cache). Nieuwe
versies verschijnen als normale plugin-update in WordPress — geen handmatige
upload nodig.

## Een nieuwe versie uitbrengen

Het versienummer staat op drie plekken en moet gelijk zijn aan de git-tag:

- `ws-fuzzy-search.php` → header `Version:`
- `ws-fuzzy-search.php` → constante `WS_FZ_VERSION`
- `readme.txt` → `Stable tag:`

Bump die drie, commit, en push een tag `vX.Y.Z`. De GitHub Action bouwt
automatisch de zip en publiceert de release.

```bash
git tag v1.0.1
git push origin v1.0.1
```
