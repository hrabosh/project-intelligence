# Lokální pilot ReviziOR

Pilot běží v samostatném projektu Docker Compose `project-intelligence-pilot`. Používá vlastní databázový svazek a na hostiteli poslouchá na `127.0.0.1:8081`. Symfony běží bez režimu ladění a pilot používá vlastní cookie pro přihlášení. Provoz denního přehledu vyžaduje spuštěný Docker, worker a plánovač.

## První spuštění

Použijte Docker Compose 2.24.4 nebo novější. Z kořene repozitáře sestavte image a jednou vytvořte soubor `.env.pilot`. Generátor vypíše heslo správce na terminál. Uložte ho do správce hesel. Soubor obsahuje hash hesla, klíč aplikace, šifrovací klíč konektorů, databázové heslo a místní port. Při dalším spuštění použijte stejný soubor.

```sh
docker compose -p project-intelligence-pilot build app
(umask 077 && set -C && docker compose -p project-intelligence-pilot run --rm --no-deps -T app php bin/generate-local-env --pilot > .env.pilot)

pilot() {
    docker compose --env-file .env.pilot -p project-intelligence-pilot -f compose.yaml -f compose.pilot.yaml "$@"
}

pilot up -d --wait db
pilot run --rm app php bin/console doctrine:migrations:migrate --no-interaction
pilot run --rm app php bin/console app:project:add revizior ReviziOR Europe/Prague
pilot --profile operations up -d --wait app worker scheduler
curl --fail --silent --show-error http://127.0.0.1:8081/health
```

Otevřete [localhost:8081](http://127.0.0.1:8081), přihlaste se jako `admin` a otevřete ReviziOR. Funkci `pilot` načtěte v každém novém terminálu. Parametr `PILOT_PORT` v `.env.pilot` nastavuje místní port. Bez připojených zdrojů dashboard zobrazí chybějící konfiguraci.

## Přihlášení a přístupy ke zdrojům

| Služba | Jak získat a použít přístup |
| --- | --- |
| Dashboard | Účet `admin` má místní heslo z generátoru. Prohlížeč po přihlášení používá relaci aplikace. |
| Better Stack | V týmu ReviziOR vytvořte týmový token **Incidents**. Worker posílá token jako Bearer a používá pouze čtecí požadavky na přiřazené monitory a incidenty. Týmový token má oprávnění podle Better Stack. [Dokumentace tokenů](https://betterstack.com/docs/uptime/api/getting-started-with-uptime-api/) |
| Search Console | Jednorázově udělte souhlas účtem s přístupem k property `sc-domain:revizior.cz`, pouze se scope `https://www.googleapis.com/auth/webmasters.readonly`. Worker si z obnovovacího tokenu získává krátkodobé přístupové tokeny. [Oprávnění Search Console API](https://developers.google.com/webmaster-tools/v1/how-tos/authorizing) |
| GA4 | Stejný typ přístupu jako u Search Console, se samostatným souhlasem pouze pro `https://www.googleapis.com/auth/analytics.readonly` a účtem s čtecím přístupem k přiřazené GA4 property. [Google Analytics Data API](https://developers.google.com/analytics/devguides/reporting/data/v1/quickstart-client-libraries) |
| Odesílatel ReviziOR | Aplikace vydá samostatný klíč pro projekt a dataset. Odesílatel ho použije jako Bearer při volání verzovaného HTTP API. Ze stejného hostitele použije `http://127.0.0.1:8081/api/v1/product-metrics`. Vzdálený odesílatel potřebuje samostatně zpřístupněnou adresu přes HTTPS. [Agregáty vlastních produktů](../README.md#agregáty-vlastních-produktů) |
| OpenAI | Volitelný vyhrazený API klíč s nastaveným rozpočtem. Výchozí denní přehled funguje s vypnutou AI. [Konfigurace denního přehledu](../README.md#denní-přehled-s-volitelnou-ai) |

V projektu ReviziOR otevřete **Nastavit zdroje projektu**. Vložte týmový token Better Stack nebo údaje OAuth k danému konektoru. Po uložení zařadí běžící plánovač první import. Výsledek je u zdroje pod odkazem **Stav importu**. Aplikace uloží klíče šifrovaně a formuláře zobrazují pouze nastavení bez tajných hodnot.

Starší připojení mohou dál číst `.env.pilot.better-stack`, `.env.pilot.search-console` a `.env.pilot.ga4`. Údaje zadané v dashboardu přepnou daný zdroj na uložení v aplikaci. OpenAI má vlastní volitelné nastavení `.env.pilot.ai`.

### Jednorázový souhlas Googlu

1. V Google Cloud zapněte Search Console API a Google Analytics Data API. Pro každý konektor připravte OAuth klienta typu **Web application**, pokud použijete Google OAuth 2.0 Playground. Jako redirect URI nastavte `https://developers.google.com/oauthplayground`. Pokud má externí aplikace stav **Testing**, přidejte účet s přístupem k property mezi testovací uživatele v **Google Auth Platform → Audience**. [Nastavení obrazovky souhlasu](https://developers.google.com/workspace/guides/configure-oauth-consent)
2. V Playground zvolte **Use your own OAuth credentials** a režim **Offline**. Vložte údaje daného klienta, přihlaste se účtem s přístupem k property a potvrďte právě jeden scope z tabulky. Vyměňte autorizační kód za tokeny. Stejný postup proveďte samostatně pro druhý konektor. [Google OAuth 2.0 Playground](https://developers.google.com/oauthplayground/)
3. V dashboardu vložte `client_id`, `client_secret` a `refresh_token` do formuláře příslušného konektoru. Google u externí OAuth aplikace ve stavu **Testing** vydává pro tyto scopes obnovovací token na sedm dnů. Pro delší provoz zohledněte nastavení souhlasu dané aplikace. [Platnost obnovovacích tokenů Google](https://developers.google.com/identity/protocols/oauth2#expiration)

## Kontrola a restart

```sh
pilot --profile operations ps
pilot --profile operations logs --tail=40 worker scheduler
pilot --profile operations restart app worker scheduler
pilot --profile operations up -d --wait app worker scheduler
curl --fail --silent --show-error http://127.0.0.1:8081/health
```

Při výměně image zastavte aplikaci, worker a plánovač. Sestavte image, spusťte migrace a obnovte všechny tři služby.

```sh
pilot --profile operations stop app worker scheduler
pilot build app
pilot run --rm app php bin/console doctrine:migrations:migrate --no-interaction
pilot --profile operations up -d --wait app worker scheduler
```

## Aktualizace staršího pilotu

Pilot vytvořený před zavedením nastavení zdrojů má `.env.pilot` bez šifrovacího klíče. Při aktualizaci ho jednou doplňte z nově sestaveného image. Proveďte to po zastavení služeb a sestavení image, před migrací a spuštěním. Zachovejte stejný klíč po celou dobu používání uložených přístupů.

```sh
(umask 077 && { test -f .env.pilot && ! grep -q '^PILOT_INTEGRATION_KEY=' .env.pilot && pilot run --rm --no-deps -T app php bin/generate-local-env --pilot-integration-key >> .env.pilot; })
```

## Záloha a kontrola obnovy

Vytvořte databázový archiv v ignorované složce `secrets`. Uložte si také chráněnou kopii souborů s nastavením pilotu. Databázový archiv obsahuje projekty, podklady, frontu a zašifrované přístupy ke zdrojům. Pro jejich obnovu použijte původní šifrovací klíč z oddělené zálohy `.env.pilot`.

```sh
(umask 077 && mkdir -p secrets/pilot-backups)
archive="secrets/pilot-backups/project-$(date -u +%Y%m%dT%H%M%SZ).dump"
(
    umask 077
    pending=$(mktemp "$archive.partial.XXXXXX") || exit
    trap 'rm -f "$pending"' EXIT
    pilot exec -T db pg_dump -U project -Fc project > "$pending" && ln "$pending" "$archive"
)
```

V novém terminálu nastavte proměnnou `archive` na cestu k souboru `.dump`, který chcete obnovit. Při zkoušce obnovte archiv do samostatné prázdné databáze. Pro ověření zkontrolujte seznam projektů. Příkaz `dropdb` nakonec odstraní pouze databázi založenou k této zkoušce. Pokud už databáze se stejným názvem existuje, vyberte jiný název a použijte ho ve všech příkazech.

```sh
pilot exec -T db createdb -U project -T template0 project_restore_check &&
pilot exec -T db pg_restore -U project -d project_restore_check --single-transaction --no-owner --no-acl < "$archive" &&
pilot exec -T db psql -U project -d project_restore_check -v ON_ERROR_STOP=1 -c 'SELECT slug FROM project ORDER BY slug;' &&
pilot exec -T db dropdb -U project project_restore_check
```

Při plánovaném přepnutí nejdřív zastavte aplikaci, worker a plánovač staré instalace. Tím uvolníte port a zastavíte zápisy do databáze. Poté vytvořte čerstvý archiv uvedeným postupem. Po výpadku použijte poslední dostupný archiv.

```sh
pilot --profile operations stop app worker scheduler
```

Obnovu celé instalace proveďte v novém projektu Compose s prázdným svazkem. Použijte chráněnou kopii nastavení pilotu a soubory konektorů. Naplňte databázi z archivu před migrací. [Dokumentace obnovy PostgreSQL](https://www.postgresql.org/docs/17/app-pgrestore.html)

```sh
recovery() {
    docker compose --env-file .env.pilot -p project-intelligence-recovery -f compose.yaml -f compose.pilot.yaml "$@"
}

recovery build app &&
recovery up -d --wait db &&
recovery exec -T db pg_restore -U project -d project --single-transaction --no-owner --no-acl < "$archive" &&
recovery run --rm app php bin/console doctrine:migrations:migrate --no-interaction &&
recovery --profile operations up -d --wait app worker scheduler &&
curl --fail --silent --show-error http://127.0.0.1:8081/health
```

Po přepnutí používejte pro běžnou správu funkci `recovery`. Stejný název projektu Compose použijte i v dalších terminálech.
