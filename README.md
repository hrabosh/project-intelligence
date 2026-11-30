# Project Intelligence

Samostatný přehled pro majitele více softwarových produktů. Spojí provozní a obchodní data, ukáže jejich stáří a každý den připraví podložený souhrn s několika konkrétními doporučeními.

**Stav:** Aplikace nabízí přihlášení správce, přepínání projektů, provozní přehled z Better Stack a srovnání organického vyhledávání ze Search Console. Konektory ověřujeme na syntetických odpovědích.

## Co stavíme

- Jednu samostatně provozovanou aplikaci s přepínáním projektů; prvním zamýšleným produktem je ReviziOR.
- Přehled dostupnosti, návštěvnosti, organického vyhledávání a později vlastních obchodních metrik.
- Denní souhrn s odkazy na konkrétní data, jasným obdobím a informací o jejich úplnosti.
- Doporučení se stavem a historií, aby se stejné nevyřešené téma neopakovalo každý den jako nové.
- Použití s dalšími produkty bez závislosti na jejich frameworku nebo produkční databázi.

První použitelná část zobrazí data Better Stack a pravidlový denní přehled. Následuje Search Console a AI interpretace. GA4 a vlastní metriky přidáme po této funkční cestě. Cloudflare, Keyword Planner a další zdroje mají samostatné navazující etapy.

## Dokumentace

| Soubor | K čemu slouží |
| --- | --- |
| [AGENTS.md](AGENTS.md) | Společná pravidla pro Codex, Claude Code a další vývojáře |
| [CLAUDE.md](CLAUDE.md) | Import společných pravidel pro Claude Code |
| [Produkt a architektura](docs/design.md) | Hranice produktu, data, integrace a rozhodnutí |
| [Backlog](docs/backlog.md) | Sedm navazujících úkolů s akceptačními kritérii |
| [Vývoj a předávání práce](docs/development.md) | Práce obou nástrojů, zadání a review |

## Lokální instalace

Stačí Docker Engine s příkazem `docker compose` (Compose 2.24 nebo novější) a přístup k veřejným registrům balíků a image. Lokální prostředí používá PHP 8.4.28, Composer 2.11.3 a PostgreSQL 17.12. Dockerfile a Compose připínají image podle digestu. Composer instaluje Symfony 7.4 LTS a přesné verze PHP balíků ze souboru `composer.lock`.

Z kořene čistého checkoutu spusťte:

```sh
docker compose build
(umask 077 && set -C && docker compose run --rm --no-deps -T app php bin/generate-local-env > .env)
docker compose up -d --wait db
docker compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction
docker compose run --rm app php bin/console app:project:add demo-sever "Ukázkový Sever" Europe/Prague --demo
docker compose run --rm app php bin/console app:project:add demo-jih "Ukázkový Jih" Pacific/Auckland --demo
docker compose up -d app
```

Generátor vypíše náhodné heslo uživatele `admin` do terminálu. Uložte si ho. Do ignorovaného souboru `.env` zapíše hash hesla a náhodný klíč aplikace. Příkaz existující `.env` nepřepíše. Při běžném spuštění použijte `docker compose up -d`.

Otevřete [localhost:8080](http://127.0.0.1:8080). Aplikace vás přesměruje na přihlášení. Po přihlášení přepněte v navigaci mezi **Ukázkový Sever** a **Ukázkový Jih**. Každý detail nese štítek **Demo** a zobrazuje vlastní identifikátor a časové pásmo. Na přímých adresách [Sever](http://127.0.0.1:8080/projects/demo-sever) a [Jih](http://127.0.0.1:8080/projects/demo-jih) se zobrazí příslušný projekt. V anonymním okně obě adresy vyžádají přihlášení.

```sh
curl --fail --silent --show-error http://127.0.0.1:8080/health
```

Health endpoint vrací jen `{"status":"ok"}`. Ověřuje odpověď aplikace. Stav databáze kontroluje Docker Compose samostatně.

Vlastní projekt založíte stejným příkazem bez přepínače `--demo`. Slug musí být unikátní. Výchozí časové pásmo je `Europe/Prague`.

```sh
docker compose run --rm app php bin/console app:project:add novy-projekt "Nový projekt"
```

Po úpravě zdrojového kódu sestavte image znovu pomocí `docker compose up -d --build app`. Příkaz `docker compose down` zastaví služby a zachová databázi v Docker volume. Toto prostředí používá vývojový webový server na localhostu. Produkční nasazení vyžaduje vlastní konfiguraci.

## Provozní přehled z Better Stack

Každému projektu přiřaďte ID monitorů z jednoho týmu Better Stack. Příkaz uloží ID a název proměnné pro token. Po změně přiřazení se nová konfigurace projeví samostatným importem.

```sh
docker compose run --rm app php bin/console app:operations:configure novy-projekt BETTER_STACK_SEVER 12345
```

Použijte slug vlastního projektu bez označení Demo a jeho ID monitorů. Vytvořte ignorovaný soubor `.env.better-stack` s oprávněním čtení pro vlastníka a nastavte v něm `BETTER_STACK_SEVER` na týmový token Incidents. Soubor čte služba `worker`. Obnovu kontejneru po změně tokenu popisuje příkaz níže. [Autorizace Better Stack](https://betterstack.com/docs/uptime/api/getting-started-with-uptime-api/)

```sh
docker compose --profile operations up -d worker scheduler
```

Plánovač běží každou minutu a za každý projekt zařadí nejvýše jeden import do pětiminutového intervalu. Worker čte stav přiřazených monitorů a potvrzené incidenty zahájené od začátku šestého předchozího dne UTC do plánovaného času importu. Čas poslední kontroly monitoru a čas stažení se zobrazují samostatně. Selhání importu zachová poslední úplné podklady a zobrazí chybu. Po odpovědi `429` respektuje worker čas z hlavičky `Retry-After`. Při chybějící hlavičce odloží další pokus o pět minut.

Po změně tokenu obnovte worker. Příkaz `app:operations:tick` spustí plánovač pro uvedený projekt.

```sh
docker compose --profile operations up -d --force-recreate worker
docker compose run --rm app php bin/console app:operations:tick novy-projekt
```

Od 08:00 v pásmu projektu vzniká jeden denní přehled. Plánovač čeká na čerstvý úplný import nejdéle do 08:05. Pak uloží částečný přehled s dostupnými podklady. Odkaz z každého přehledu míří na uloženou verzi dat.

Po opravě podkladů vytvořte označenou revizi. Příkaz bez data vybere poslední den, pro který už nastal čas denního přehledu.

```sh
docker compose run --rm app php bin/console app:operations:brief novy-projekt --revise
```

`--date=RRRR-MM-DD` vybere konkrétní místní den. Příkaz bez `--revise` doplní chybějící přehled z podkladů dostupných do 08:05. Revize používá úplné podklady stažené do konce vybraného dne. Oba příkazy čtou uložené podklady. Před aktualizací aplikace zastavte worker a plánovač. Po sestavení image a migraci obě služby znovu spusťte.

## Search Console

Přiřaďte projektu přesný identifikátor property. Příklad používá doménovou property. Pro property s předponou URL použijte přesnou adresu ze Search Console včetně protokolu a případného závěrečného lomítka.

```sh
docker compose run --rm app php bin/console app:search-console:configure novy-projekt sc-domain:example.org SEARCH_CONSOLE_PROJEKT --search-type=web --country=CZE --device=MOBILE
```

Filtry `--country` a `--device` jsou volitelné. Konektor podporuje typy `web`, `image`, `video` a `news`. Změna property, typu nebo filtrů otevře novou konfiguraci. Starší odkazy na podklady zůstávají dostupné v rámci stejného projektu.

Zapněte Search Console API v projektu Google Cloud a získejte OAuth obnovovací token účtu s přístupem k přiřazené property a se scope `https://www.googleapis.com/auth/webmasters.readonly`. Worker obnovuje přístup k API ze tří hodnot v místním ignorovaném souboru `.env.search-console`. Soubor zpřístupněte pouze vlastníkovi. [Oprávnění API](https://developers.google.com/webmaster-tools/v1/how-tos/authorizing) · [OAuth offline](https://developers.google.com/identity/protocols/oauth2/web-server#offline)

```dotenv
SEARCH_CONSOLE_PROJEKT='{"client_id":"...","client_secret":"...","refresh_token":"..."}'
```

Spusťte profil importů. Po změně přístupových údajů znovu vytvořte worker.

```sh
docker compose --profile operations up -d worker scheduler
docker compose --profile operations up -d --force-recreate worker
```

Plánovač zařadí jeden automatický pokus za pacifický den. Import hledá poslední dokončený den pro property a typ vyhledávání nejvýše 35 dnů zpět. Pokrytí obou období pak ověří se zvolenými filtry. Porovná sedm dnů do tohoto data s předchozími sedmi dny v pásmu `America/Los_Angeles`. Chybějící den v dané property, typu a filtrech zůstane nedoložený. Po pěti dnech dashboard označí aktuální období jako starší.

Zpětný import znovu načte dvě období se zadaným koncem. Shodné podklady použijí původní verzi. Opravené údaje získají vlastní odkaz.

```sh
docker compose run --rm app php bin/console app:search-console:queue novy-projekt 2026-11-26
```

V detailu podkladů jsou property, typ, filtry, obě období a doložené dny. Při porovnání s rozhraním Search Console zvolte stejné filtry a dokončená období. Souhrn používá dotaz agregovaný podle property. Stránky používají agregaci podle URL a dotazy jsou výběr podle kliknutí. API může kvůli interním limitům nebo anonymizaci vrátit méně detailů. Aplikace omezuje každý detail na 200 řádků, označí případný překryv stránek a chybějící řádek nepoužije jako nulu. [Search Analytics API](https://developers.google.com/webmaster-tools/v1/searchanalytics/query)

## Kontroly a CI

Z kořene repozitáře sestavte image, spusťte databázi a připravte samostatnou databázi `project_test`.

```sh
docker compose build
docker compose up -d --wait db
docker compose run --rm app php bin/console --env=test doctrine:database:create --if-not-exists
docker compose run --rm app php bin/console --env=test doctrine:migrations:migrate --no-interaction
docker compose run --rm --no-deps app composer check
docker compose run --rm app composer test
```

`composer check` kontroluje PHP, konfiguraci Symfony, Twig a typy pomocí PHPStanu. PHPUnit ověřuje přihlášení, izolaci projektů, částečný import, frontu, denní přehled a verzování podkladů. Testy používají syntetické údaje a vlastní testovací heslo. GitHub Actions spouští stejné kontroly při otevření a aktualizaci PR a po změně větve `main`.

## Rozsah první verze

Jedna instalace pro jednoho správce a více projektů. Veškeré konektory budou vůči externím službám pouze číst; aplikace může ukládat vlastní data, souhrny a rozhodnutí správce.

SDK pro integraci produktů vznikne teprve po ověření stejného kontraktu na dvou skutečných produktech. Licence pro další distribuci je zatím otevřené rozhodnutí; tento repozitář nyní neobsahuje licenční soubor.
