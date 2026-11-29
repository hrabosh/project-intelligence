# Project Intelligence

Samostatný přehled pro majitele více softwarových produktů. Spojí provozní a obchodní data, ukáže jejich stáří a každý den připraví podložený souhrn s několika konkrétními doporučeními.

**Stav:** Aplikace nabízí přihlášení správce a přepínání mezi projekty. Dva syntetické projekty slouží k ověření izolace dat. Konektory a denní souhrny jsou v backlogu.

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

Stačí Docker Engine s příkazem `docker compose` (Compose v2 nebo novější) a přístup k veřejným registrům balíků a image. Lokální prostředí používá PHP 8.4.28, Composer 2.11.3 a PostgreSQL 17.12. Dockerfile a Compose připínají image podle digestu. Composer instaluje Symfony 7.4 LTS a přesné verze PHP balíků ze souboru `composer.lock`.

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

`composer check` kontroluje PHP, konfiguraci Symfony, Twig a typy pomocí PHPStanu. PHPUnit ověřuje přihlášení, odhlášení, health endpoint, projektový kontext a validaci projektu. Testy používají syntetické údaje a vlastní testovací heslo. GitHub Actions spouští stejné kontroly při otevření a aktualizaci PR a po změně větve `main`.

## Rozsah první verze

Jedna instalace pro jednoho správce a více projektů. Veškeré konektory budou vůči externím službám pouze číst; aplikace může ukládat vlastní data, souhrny a rozhodnutí správce.

SDK pro integraci produktů vznikne teprve po ověření stejného kontraktu na dvou skutečných produktech. Licence pro další distribuci je zatím otevřené rozhodnutí; tento repozitář nyní neobsahuje licenční soubor.
