# Project Intelligence

Samostatný přehled pro majitele více softwarových produktů. Spojí provozní a obchodní data, ukáže jejich stáří a každý den připraví podložený souhrn s několika konkrétními doporučeními.

**Stav:** Aplikace nabízí přihlášení správce, přepínání projektů, provozní přehled z Better Stack, srovnání organického vyhledávání ze Search Console, návštěvnost a klíčové události z GA4, příjem produktových metrik a denní přehled s volitelnou AI interpretací. Konektory ověřujeme na syntetických odpovědích.

## Co stavíme

- Jednu samostatně provozovanou aplikaci s přepínáním projektů; prvním zamýšleným produktem je ReviziOR.
- Přehled dostupnosti, návštěvnosti, organického vyhledávání a později vlastních obchodních metrik.
- Denní souhrn s odkazy na konkrétní data, jasným obdobím a informací o jejich úplnosti.
- Doporučení se stavem a historií, aby se stejné nevyřešené téma neopakovalo každý den jako nové.
- Použití s dalšími produkty bez závislosti na jejich frameworku nebo produkční databázi.

První použitelná část zobrazí data Better Stack a pravidlový denní přehled. Následuje Search Console a AI interpretace. Cloudflare, Keyword Planner a další zdroje mají samostatné navazující etapy.

## Dokumentace

| Soubor | K čemu slouží |
| --- | --- |
| [AGENTS.md](AGENTS.md) | Společná pravidla pro Codex, Claude Code a další vývojáře |
| [CLAUDE.md](CLAUDE.md) | Import společných pravidel pro Claude Code |
| [Produkt a architektura](docs/design.md) | Hranice produktu, data, integrace a rozhodnutí |
| [Backlog](docs/backlog.md) | Sedm navazujících úkolů s akceptačními kritérii |
| [Vývoj a předávání práce](docs/development.md) | Práce obou nástrojů, zadání a review |
| [Lokální pilot ReviziOR](docs/pilot.md) | Spuštění samostatné instalace, přístupy konektorů, restart a obnova |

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

Otevřete [localhost:8080](http://127.0.0.1:8080). Aplikace vás přesměruje na přihlášení. Po přihlášení přepněte v navigaci mezi **Ukázkový Sever** a **Ukázkový Jih**. Každý přehled nese štítek **Demo** a zobrazuje identifikátor a časové pásmo vybraného projektu. Na přímých adresách [Sever](http://127.0.0.1:8080/projects/demo-sever) a [Jih](http://127.0.0.1:8080/projects/demo-jih) se zobrazí příslušný projekt. V anonymním okně obě adresy vyžádají přihlášení.

```sh
curl --fail --silent --show-error http://127.0.0.1:8080/health
```

Health endpoint vrací jen `{"status":"ok"}`. Ověřuje odpověď aplikace. Stav databáze kontroluje Docker Compose samostatně.

V přihlášené aplikaci zvolte **Přidat projekt**. Vyplňte název a časové pásmo. Část adresy můžete zadat nebo ji aplikace odvodí z názvu. Po vytvoření se otevřou **Zdroje** nového projektu.

Ke skriptovanému založení slouží stejný konzolový příkaz bez přepínače `--demo`. Část adresy musí být unikátní. Výchozí časové pásmo je `Europe/Prague`.

```sh
docker compose run --rm app php bin/console app:project:add novy-projekt "Nový projekt"
```

Po úpravě zdrojového kódu sestavte image znovu pomocí `docker compose up -d --build app`. Příkaz `docker compose down` zastaví služby a zachová databázi v Docker volume. Toto prostředí používá vývojový webový server na localhostu. Produkční nasazení vyžaduje vlastní konfiguraci.

## Nastavení zdrojů v dashboardu

Otevřete **Zdroje** vlastního projektu a vyberte Better Stack, Search Console nebo Google Analytics 4. Vyplňte přiřazení a přístup podle návodu k pilotu. Stav prvního i dalších importů najdete přímo u služby. Z uloženého výsledku vede odkaz na podklady. [Přístupy ke zdrojům](docs/pilot.md#přihlášení-a-přístupy-ke-zdrojům)

Pokud v lokální instalaci běží jen aplikace a databáze, zapněte také plánovač a worker.

```sh
docker compose --profile operations up -d worker scheduler
```

Aplikace ukládá přístupové údaje šifrovaně v databázi, odděleně podle projektu a zdroje. Klíč instalace `APP_INTEGRATION_KEY` sdílejí aplikace a worker. Nová instalace ho vytvoří při generování `.env`. Zálohujte ho odděleně od databázového archivu.

Při použití dříve vytvořeného `.env` doplňte jednou klíč uvedeným příkazem. Zachovejte jeho hodnotu při dalších aktualizacích. Pilot má obdobný postup v [návodu k pilotu](docs/pilot.md#aktualizace-staršího-pilotu).

```sh
docker compose build app
(umask 077 && { test -f .env && ! grep -q '^APP_INTEGRATION_KEY=' .env && docker compose run --rm --no-deps -T app php bin/generate-local-env --integration-key >> .env; })
```

Po doplnění klíče použijte běžný postup aktualizace s migrací a novým vytvořením kontejnerů aplikace a workeru. Stávající konfigurace z konzole dál fungují se svými proměnnými prostředí. Nové údaje uložené v dashboardu přepnou daný zdroj na šifrované uložení. Prázdná pole po této změně ponechají dříve uložený přístup. Po zadání náhradního přístupu k poskytovateli ověří novou konfiguraci další import. Historické podklady zůstanou dostupné. K obnově uložených přístupů použijte původní šifrovací klíč instalace. Při jeho ztrátě zadejte přístupy znovu.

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

## Google Analytics 4

V Google Cloud zapněte Google Analytics Data API. Použijte OAuth účet s čtecím přístupem k dané GA4 property a s oprávněním `https://www.googleapis.com/auth/analytics.readonly`. Worker čte obnovovací token z místního ignorovaného souboru `.env.ga4`. Soubor zpřístupněte pouze vlastníkovi. [Data API](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/properties/runReport) · [OAuth offline](https://developers.google.com/identity/protocols/oauth2/web-server#offline)

```dotenv
GA4_PROJEKT='{"client_id":"...","client_secret":"...","refresh_token":"..."}'
```

Zadejte slug existujícího projektu, číselné ID jeho GA4 property a časové pásmo z nastavení property. V GA4 ověřte, že události uvedené v `--event` jsou označené jako klíčové. Volbu lze použít nejvýše pro deset různých názvů. Bez volby se importují návštěvy.

```sh
docker compose run --rm app php bin/console app:ga4:configure novy-projekt 123456789 Europe/Prague GA4_PROJEKT --event=sign_up
docker compose --profile operations up -d worker scheduler
```

Po změně `.env.ga4` znovu vytvořte worker. Volba `--end` zařadí nový pokus o import dvou týdnů s daným koncem v pásmu property. Shodná odpověď použije původní verzi podkladů. Opravené údaje dostanou vlastní verzi. Historický denní přehled dál odkazuje na původní podklady.

```sh
docker compose --profile operations up -d --force-recreate worker
docker compose run --rm app php bin/console app:ga4:tick novy-projekt --end=2026-11-21
```

Plánovač zařadí jeden automatický import za kalendářní den property. Porovnává dvě sousední sedmidenní období. Po koncovém dni nechává aplikace sedm celých dnů na doplnění opožděných dat. Pásmo ověřuje proti metadatům GA4. GA4 může hodnoty později opravit. Chybějící dny a omezení odpovědi zůstávají v podkladech. Dashboard ukáže kladný agregát vrácený GA4 i při chybějících denních řádcích a označí ho jako hodnotu s omezením. Denní přehled použije ke srovnání návštěv jen období s doloženými dny, celkovou hodnotou a bez zjištěného omezení. Starší podklady s chybějícím agregátem lze znovu načíst volbou `--end`. Chybějící řádek události a nulu bez ověřeného pokrytí zobrazí jako nedostupnou hodnotu. [Dostupnost dat](https://support.google.com/analytics/answer/11198161) · [Metadata odpovědi](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/ResponseMetaData)

| Metrika | Význam a agregace |
| --- | --- |
| Návštěvy (`sessions`) | Počet relací podle GA4. Aplikace zobrazuje přímo hodnotu agregovanou Data API za sedm dní. Denní řádky slouží k ověření pokrytí. Jedna osoba může zahájit více relací. |
| Klíčové události (`keyEvents`) | Počet výskytů podle definice a způsobu počítání dané události v GA4. Aplikace čte agregát za sedm dní pro každý vybraný název. Běžná událost se do klíčových započítává až od označení v GA4. |

Výsledek ovlivňuje souhlas s analytikou a nastavení filtru interního provozu v property. Před vyhodnocením změny ověřte, že nastavení souhlasu, filtr a způsob počítání události platily stejně v obou obdobích. Přehled uvádí agregáty klíčových událostí za každé období samostatně. Objednávky, platby a výnosy ověřujte v obchodním systému. Aplikace do GA4 neposílá události. [Definice metrik GA4](https://developers.google.com/analytics/devguides/reporting/data/v1/api-schema)

Pro ověření proti živému účtu načtěte jedno dokončené období přiřazené property. V rozhraní GA4 zvolte stejnou property, časové období a metriky a zkontrolujte i omezení zobrazená ve zdroji. Výsledek porovnání zaznamenejte bez přístupových údajů a soukromých metrik.

## Agregáty vlastních produktů

`POST /api/v1/product-metrics` přijímá denní agregáty přes JSON. Přístupový klíč v hlavičce `Authorization: Bearer …` určuje projekt i dataset. JSON obsahuje identifikátor datasetu. Server ho porovná s klíčem. Přístupový klíč vydává konzole. V databázi zůstává jeho hash a při rotaci předchozí klíč ihned přestane platit. Mimo localhost použijte HTTPS a klíč uložte do správce tajných údajů odesílatele. [JSON Schema v1](docs/product-metrics.v1.schema.json)

Každý dataset má časové pásmo a 1 až 10 povolených metrik. Použijte kanonický název pásma IANA nebo platný název začínající `Etc/`. Definice metriky obsahuje jednotku a způsob výpočtu. `sum` znamená součet za den a `end_of_day` stav na konci dne. Produkt vypočte agregát před odesláním. Jednotka `count` přijímá nezáporná celá čísla. Jednotka `minor_EUR` označuje eurocenty a může obsahovat zápornou hodnotu. Další měnu deklarujte ve tvaru `minor_XXX`. Čísla posílejte jako celá čísla JSON bez desetinné části, exponentu a uvozovek. Volitelný rozměr `platform` povoluje hodnoty `web`, `ios` a `android` pro metriku s touto volbou. Řádek bez rozměru je hodnota za celý dataset. Aplikace nesčítá jednotlivé platformy do celku.

Příklad se dvěma syntetickými produkty vyžaduje spuštěnou aplikaci a provedené migrace. První produkt počítá registrace a stav aktivních účtů. Druhý posílá čisté inkaso a stav zveřejněných položek katalogu. Zadejte vlastní datum pro ukončený den, pokud datum ve vzorovém souboru ještě neuplynulo v pásmu zdroje. [Produkt SaaS](tests/Fixtures/ProductMetrics/saas.json) · [Produkt Katalog](tests/Fixtures/ProductMetrics/catalog.json)

```sh
docker compose run --rm app php bin/console app:project:add vzor-saas "Syntetický SaaS"
docker compose run --rm app php bin/console app:project:add vzor-katalog "Syntetický katalog" UTC
docker compose run --rm app php bin/console app:product-metrics:configure vzor-saas saas Europe/Prague 1 --metric=registrations:count:sum:platform --metric=active_accounts:count:end_of_day
docker compose run --rm app php bin/console app:product-metrics:configure vzor-katalog catalog Etc/UTC 1 --metric=net_collections:minor_EUR:sum --metric=published_listings:count:end_of_day
saas_token=$(docker compose run --rm -T app php bin/console app:product-metrics:rotate-token vzor-saas saas)
catalog_token=$(docker compose run --rm -T app php bin/console app:product-metrics:rotate-token vzor-katalog catalog)

printf 'header = "Authorization: Bearer %s"\n' "$saas_token" | curl --config - --fail-with-body --silent --show-error \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: 8f2663e416dde5e6652fde6e9c15993c4de63db73ba3a8a682c48cd0075942e5' \
  --data-binary @tests/Fixtures/ProductMetrics/saas.json http://127.0.0.1:8080/api/v1/product-metrics
printf 'header = "Authorization: Bearer %s"\n' "$catalog_token" | curl --config - --fail-with-body --silent --show-error \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: ce165ab4c5f63ca7340cea5ddd46e13ebdd9094ba35fdf2ff811a6b4604ca788' \
  --data-binary @tests/Fixtures/ProductMetrics/catalog.json http://127.0.0.1:8080/api/v1/product-metrics

unset saas_token catalog_token
```

- `period.start` je první den v pásmu datasetu. `period.end` je následující den a do intervalu nepatří. První revize datasetu za každý den má číslo 1. Oprava používá následující celé číslo a vlastní `Idempotency-Key`. Při změně významu, jednotky, rozměrů nebo pásma zvyšte také `definition_version` v konfiguraci.
- `complete` znamená, že zdroj považuje dodané hodnoty za úplné. `partial` umožňuje použít `null` pro neznámou hodnotu. Chybějící kombinace metriky a rozměru zůstává neznámá. Dashboard nulu z částečných podkladů zobrazí jako nedostupnou. Denní přehled uchová revizi a definice platné v okamžiku uzávěrky. Částečné nebo starší podklady označí a nevyvodí z nich změnu.
- `Idempotency-Key` obsahuje 64 malých hexadecimálních znaků. Vygenerujte 32 náhodných bajtů a zapište je hexadecimálně. Server z klíče ukládá pouze hash. Opakujte stejný klíč při pokusu o doručení stejné revize. Nový záznam vrací HTTP `201`. Opakování vrací `200` a stejné `snapshot_id` a `revision`. Jiný obsah pod stejným klíčem, přepsání existující revize nebo přeskočená revize vrátí `409`. Starší revize zůstávají dostupné přes původní odkazy.
- Požadavek má nejvýše 32 KiB a 40 unikátních kombinací metriky a rozměru. Server odmítá neznámá pole a nepovolené kombinace. Pole s identifikátory zákazníků, osobními údaji, IP adresami, dokumenty a volnými texty do kontraktu nepatří. Chybný klíč vrací `401`, jiný dataset `403`, neplatný JSON `400`, příliš velký požadavek `413`, jiný formát `415` a neplatné hodnoty `422`.

Oba vzory ověřují serverový kontrakt se syntetickými daty. Přenositelnost proti skutečným produktům se ověří po připojení dvou samostatných odesílatelů ve vlastních repozitářích.

## Denní přehled s volitelnou AI

Profil `operations` zařazuje nejnovější denní přehled připojených projektů od 08:10 v jejich místním pásmu. Pravidlový přehled vzniká i při vypnuté AI. Každá položka odkazuje na uložené podklady a ukazuje jejich vlastní období. Jeden místní den projektu má jeden běh. Opakovaný příkaz nebo obnovení stránky nový požadavek na model nevytvoří.

```sh
docker compose run --rm app php bin/console app:brief:tick novy-projekt
docker compose --profile operations up -d worker scheduler
```

Model dostává vybrané číselné metriky, období, reference a stav podkladů. Vybere pozorování, hypotézy a nejvýše tři návrhy z povolených formulací. Aplikace ověří reference a doplní skutečné hodnoty. Vstupní texty monitorů, názvy projektů, hledané dotazy, názvy klíčových událostí GA4 a přístupové údaje se do zadání modelu nepřenášejí. Hodnoty klíčových událostí a produktové metriky vykresluje aplikace přímo z podkladů.

AI je výchozí vypnutá. Pro zapnutí vložte vyhrazený klíč OpenAI API a kladný rozpočet do místního ignorovaného souboru `.env.ai`. Soubor zpřístupněte jen vlastníkovi. Následující rozpočet odpovídá 0,05 USD za kalendářní den v UTC pro všechny projekty aplikace dohromady.

```dotenv
DAILY_AI_ENABLED=1
OPENAI_API_KEY=<klíč projektu OpenAI API>
DAILY_AI_BUDGET_MICROS=50000
DAILY_AI_CONCURRENCY=1
```

Po změně nastavení znovu vytvořte worker.

```sh
docker compose --profile operations up -d --force-recreate worker
```

Aplikace pro každý požadavek předem rezervuje odhad 14 592 miliontin USD. Používá model `gpt-5.4-mini-2026-03-17` a standardní sazbu bez slev. Pokud API vrátí spotřebu, aplikace uloží odhad z těchto hodnot. Nejasný výsledek zachová celou rezervu pro daný den. Jde o aplikační odhad podle verze ceníku, nezávislý na fakturaci poskytovatele. Současně běží nejvýše `DAILY_AI_CONCURRENCY` požadavků. Limit podporuje hodnoty 1 až 32. Timeout, neplatný výstup nebo vyčerpaný limit zanechá uložený pravidlový přehled. [Model a sazby](https://developers.openai.com/api/docs/models/gpt-5.4-mini)

## Sledování doporučení

Sekce **Doporučení** spojuje opakovaný problém do jednoho záznamu s historií. Záznam rozlišuje typ problému a měřený rozsah v daném projektu. Formulace z denního přehledu jeho identitu nemění. První záznam vznikne z ověřeného AI návrhu. Další podklady aktualizují už sledovaný stav i při vypnuté AI.

V detailu správce může doporučení přijmout, odmítnout nebo odložit na budoucí datum v pásmu projektu. Přijaté doporučení lze označit za dokončené. U rozhodnutí lze uvést důvod. Historie uchovává rozhodnutí, změny měřeného stavu a odkazy na konkrétní podklady. Dokončení potvrzuje rozhodnutí správce. Změnu sledované metriky ukazují podklady samostatně.

- Odložení trvá do zvoleného data. Doporučení se znovu otevře až po novějším doložení trvajícího problému v přehledu k tomuto datu nebo později.
- Odmítnuté nebo dokončené doporučení zůstává uzavřené během stejného výskytu. Nový výskyt vyžaduje doložené odeznění a další novější podklady o návratu problému. Jeho historie zůstává u stejného záznamu.
- U dostupnosti se sleduje konkrétní monitor. Odeznění potvrzuje jeho čerstvá úspěšná kontrola. Nový návrh z denního přehledu lze převzít pro první nedostupný monitor podle stabilního ID. U opakovaných incidentů jde o pokles pod práh v novějším úplném období. U SEO jde o změnu směru nebo návrat na stejnou hodnotu v novějším úplném srovnání. Chybějící údaje, pozastavené kontroly a opravy stejného měřeného období samy odeznění nepotvrzují. Oprava aktualizuje odkaz a zůstává v historii.

Plánovač v profilu `operations` průběžně zpracuje dokončené přehledy v pořadí jejich místních dat. Pokud se ještě dokončuje starší běh projektu, novější přehled na něj počká. Příkaz lze spustit i ručně.

```sh
docker compose run --rm app php bin/console app:recommendations:sync
```

Historie doporučení začíná přehledy dokončenými po zavedení této funkce. Starší denní přehledy zůstávají uložené.

## Projektové rozhraní

- **Přehled** zobrazuje stav monitorů, součty Search Console za dvě úplná období, uložený denní přehled, GA4, produktové metriky a doporučení.
- **Investigace** vede ke stavu monitorů, potvrzeným incidentům a neměnným podkladům Better Stack. Souvislou dostupnost API, latenci, chybovost 5xx, trace ani aplikační logy tento konektor nesbírá.
- **Zdroje** uvádějí poslední pokus, poslední uložený import a období podkladů. U běžných projektů se ve stejné stránce nastavují přístupové údaje. Demo projekty mají pohled pro čtení.
- **Historie** zobrazuje poslední pokusy o import, podklady Search Console, provozní revize, dokončené denní přehledy a rozhodnutí o doporučeních.

Přepínač zachová zvolenou sekci. Z detailu podkladů Better Stack vede na investigaci vybraného projektu. Otevření stránky čte uložená data. Čas importu se zobrazuje v pásmu projektu, období Search Console v pásmu zdroje.

Manrope a IBM Plex Mono se načítají lokálně. Oba fonty jsou pod licencí SIL Open Font License v [public/fonts](public/fonts).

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

`composer check` kontroluje PHP, konfiguraci Symfony, Twig a typy pomocí PHPStanu. PHPUnit ověřuje přihlášení, izolaci projektů, částečný import včetně GA4, příjem produktových metrik, frontu, denní přehled, verzování podkladů a sledování doporučení. Testy používají syntetické údaje a vlastní testovací heslo. GitHub Actions spouští stejné kontroly při otevření a aktualizaci PR a po změně větve `main`.

## Rozsah první verze

Jedna instalace pro jednoho správce a více projektů. Veškeré konektory budou vůči externím službám pouze číst; aplikace může ukládat vlastní data, souhrny a rozhodnutí správce.

SDK pro integraci produktů vznikne teprve po ověření stejného kontraktu na dvou skutečných produktech. Licence pro další distribuci je zatím otevřené rozhodnutí; tento repozitář nyní neobsahuje licenční soubor.
