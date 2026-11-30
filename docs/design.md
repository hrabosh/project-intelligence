# Produkt a architektura

Datum návrhu: 29. 11. 2026. Stav: výchozí návrh pro implementaci. Žádná popsaná integrace zatím není v tomto repozitáři ověřená proti živému účtu.

## 1. Cíl a první uživatel

Správce několika softwarových produktů potřebuje ráno vědět, co funguje, co se změnilo a čemu věnovat pozornost. Každý závěr má být dohledatelný k datům. Projekt nesmí být nutné přepisovat při připojení druhého produktu.

První instalace má jednoho správce a více projektů. Veřejná registrace, prodej přístupu a týmová oprávnění do ní nepatří. ReviziOR je první zamýšlená integrace; další produkt ověří přenositelnost stejného kontraktu.

### Hlavní obrazovka

- Přepínač projektu a přehled posledního dostupného období pro jednotlivé zdroje.
- Provozní stav a několik vysvětlitelných metrik. Vždy je vidět, zda jde o demo, čerstvá data, starší data nebo neúplný import.
- Denní souhrn: pozorování, případné hypotézy a nejvýše tři prioritní další kroky.
- Detail podkladů: metrika, období, srovnání, zdroj a konkrétní verze dat.
- Doporučení s historií a stavem: nové, přijaté, odložené, odmítnuté, dokončené.

„Živý“ znamená automatický sběr podle možností zdroje a zobrazení posledního známého stavu. Neznamená, že všechny zdroje mají data v reálném čase nebo že se model volá při otevření stránky. Dashboard může aktualizovat uložené údaje jednoduchým pollingem.

## 2. Výchozí rozhodnutí

| Oblast | Rozhodnutí a důvod |
| --- | --- |
| Nasazení | Samostatná aplikace s vlastní databází a přístupovými údaji; dostupnost produktů na ní nesmí záviset. |
| Backend | PHP 8.4 a Symfony 7.4 LTS. Přesné verze závislostí a image jsou v `composer.lock` a konfiguraci Dockeru. |
| Úložiště | PostgreSQL. Bez samostatného analytického skladu pro první objemy. |
| UI | Twig vykresluje projektové stránky, stav monitorů a přehledy. Filtrované grafy se sdíleným stavem mohou využít samostatnou komponentu React nebo Vue vloženou do stránky. O frameworku rozhodneme podle konkrétní obrazovky. |
| Úlohy | Symfony Messenger ukládá úlohy Better Stack do PostgreSQL. Lokální profil Compose spouští plánovač a worker. |
| Modulárnost | Oddělit správu projektů, konektory, data a přehledy uvnitř jednoho procesu. Nevytvářet předem prázdné balíky. |
| AI | Jedno aplikační rozhraní a zpočátku jeden skutečný poskytovatel plus testovací fake. Konkrétní model je konfigurace a volba pro PI-004. |
| Integrace produktů | Verzovaný HTTP kontrakt pro agregáty; SDK až po dvou skutečných integracích. |
| Ovládání externích služeb | V první verzi pouze čtení. Správce rozhoduje o doporučeních v této aplikaci. |

Symfony 7.4 má podle oficiálního přehledu bezpečnostní podporu do listopadu 2029; PHP 8.4 do konce roku 2028. Jde o výchozí volbu pro tento projekt, ne omezení technologií připojených produktů. Zdroje: [Symfony 7.4](https://symfony.com/releases/7.4), [podporované verze PHP](https://www.php.net/supported-versions.php).

## 3. Tok dat

```mermaid
flowchart TD
    A["Konektory externích služeb"] --> C["Verzované podklady projektu"]
    B["Agregáty vlastních produktů"] --> C
    C --> D["Výpočty a kontrola úplnosti"]
    D --> E["Pravidlový denní přehled"]
    D --> F["Omezená AI interpretace"]
    E --> G["Dashboard a historie"]
    F --> G
    G --> H["Rozhodnutí správce"]
    H --> I["Stav doporučení"]
    I --> F
```

Sběr ukládá normalizované podklady. Běžný kód stanoví porovnávaná období, výpočty a zjištění. Model dostane jen omezený balík těchto podkladů a relevantní stav dřívějších doporučení. Při chybě modelu se zobrazí pravidlový přehled.

## 4. Minimální pojmy a odpovědnosti

Jde o návrh odpovědností, nikoli o pokyn vytvořit všechny entity už v bootstrapu.

| Pojem | Obsah a pravidla |
| --- | --- |
| Project | Stabilní ID, slug, název, časové pásmo pro zobrazení a denní souhrn. |
| SourceConnection | Projekt, druh zdroje, explicitní mapování property/monitorů/účtu, reference na secret a možnosti daného účtu. |
| CollectionRun | Projekt, zdroj, požadované období, začátek a konec pokusu, výsledek, úplnost, bezpečný popis chyby. |
| EvidenceSnapshot | Normalizované podklady, měřené období, pásmo zdroje, čas importu, verze schématu a identita obsahu. Po zveřejnění neměnný. |
| Finding | Deterministicky určené pozorování se zdrojem, rozměry, srovnáním, významností a odkazy na podklady. |
| DailyBrief | Projekt, místní datum reportu, verze vstupů a pravidel, stav běhu, text, skutečně použitá období a případná AI metadata. |
| Recommendation | Projekt, stabilní téma a předmět, podklady, stav, historie, odložení a důvod rozhodnutí správce. |

Každý dotaz a cache klíč se vztahuje ke konkrétnímu projektu. Stejné externí ID ve dvou projektech nesmí způsobit kolizi. Fronta nenahrazuje projektovou autorizaci. Vlastní intake API odvodí projekt z ověřeného integračního přístupu, ne z libovolného `project_id` v těle.

### Úplnost a změny dat

Úspěšný HTTP požadavek sám nedokládá úplný dataset. Import musí rozlišit stránkování, zkrácení odpovědi, nedostupné dimenze a předběžná data. Chyba další stránky nesmí nahradit celý úspěšný dataset částečnou hodnotou bez označení.

Aktuální pohled může po opakovaném importu ukazovat novější revizi. Podklady staršího souhrnu zůstávají neměnné. Logický importní job identifikuje projekt, zdroj, dotaz/období a plánovaný běh; jeho jednotlivé pokusy se evidují samostatně. Snapshot se v rámci stejného projektu, zdroje a dotazu/období deduplikuje podle verze schématu a normalizovaného obsahu, bez času importu a dalších proměnlivých metadat. Nový úspěšný pokus se zaznamená i tehdy, když použije existující snapshot. Přesné databázové klíče se navrhnou v PI-002.

Při chybě se uloží výsledek pokusu a zachová poslední úspěšný stav. `last_attempt_at`, `last_success_at` a konec měřeného období jsou různé údaje.

### Období a význam metrik

Čas reportu používá pásmo projektu, výchozí `Europe/Prague`; časové značky událostí se ukládají v UTC. Denní intervaly dodané zdrojem si zachovávají jeho původní pásmo. Denní data Search Console nelze pouhým přejmenováním překlopit na pražský kalendářní den.

Při porovnávání se použijí stejně dlouhá dokončená období a vhodná srovnávací základna, typicky posledních sedm dostupných dokončených dnů proti předchozím sedmi. Společné tvrzení nad dvěma zdroji vyžaduje ověřený časový překryv; jinak se jejich období výslovně uvedou odděleně. Malé počty se popisují i absolutně. Pokud je výchozí hodnota nula, procentní změna je nedefinovaná.

Každá metrika má definici, jednotku, zrnitost a pravidla agregace. MRR, obrat, inkaso a počet platících organizací nejsou zaměnitelné. GA4 návštěvnost nemusí pokrývat uživatele bez souhlasu a sama nenahrazuje obchodní účetnictví produktu. Význam konverzních událostí se ověří při připojení účtu.

## 5. Zdroje a pořadí integrací

Frekvence níže je pracovní návrh; živý účet, dostupná oprávnění a limity se ověřují v konkrétním konektoru.

| Zdroj | První použití | Návrh sběru a hranice |
| --- | --- | --- |
| Better Stack | Stav explicitně přiřazených monitorů a incidentů | Např. po pěti minutách podle limitu účtu. Vlastní alerty Better Stack zůstávají nezávislé na dashboardu. |
| Search Console | Kliknutí, imprese, CTR, pozice, stránky a dotazy | Denně, se zpětným dočtením konfigurovaného období. Rozlišit dokončená a předběžná data i limity řádků. |
| GA4 | Návštěvy, zdroje, klíčové události a definované segmenty | Denně; zobrazit metadata o kvalitě dostupná z API. Producent událostí není čtecí Data API konektor. |
| Vlastní metriky | Např. registrace, aktivace a agregované obchodní ukazatele | Denní verzovaný snapshot přes integrační API, bez osobních údajů. |
| Cloudflare | HTTP chyby, provoz a cache podle dostupných datasetů | Přesnost, časové rozlišení, retence a přístup závisejí na datasetu a plánu. Chybějící funkce je „nedostupná“, nikoli nula. |
| Keyword Planner | Odhad poptávky a příležitostí pro témata | Samostatné ověření Google Ads API přístupu; aktualizace spíše týdně nebo měsíčně podle dat. Nejde o měření aktuální pozice webu. |
| GitHub, Sentry | Nasazení a chyby jako kontext změn | Navazující konektory podle přínosu a přístupů. Časová souvislost s nasazením sama nedokládá příčinu. |

Oficiální výchozí dokumentace: [Better Stack API](https://betterstack.com/docs/uptime/api/getting-started-with-uptime-api/), [Search Analytics query](https://developers.google.com/webmaster-tools/v1/searchanalytics/query), [Cloudflare dataset limits](https://developers.cloudflare.com/analytics/graphql-api/limits/). Aktuální autorizaci, kvóty a schéma je nutné ověřit při implementaci; tento dokument neslibuje konkrétní tarifní funkce.

## 6. Sběr, opakování a denní souhrn

- Poskytovatelská API se volají na pozadí s timeoutem, omezeným počtem pokusů a respektováním `Retry-After`. Chybný přístup či konfigurace vyžadují jiný stav než dočasný výpadek.
- Zámek zabrání souběhu stejného importu; databázová jedinečnost zajistí idempotenci i při selhání zámku nebo opakovaném doručení.
- Denní souhrn je navržený na 08:00 v pásmu projektu. Jeden místní den má jeden výchozí běh; změna letního času nebo restart workeru nesmí vytvořit duplicitní souhrn. Po výpadku se zpracuje nejnovější chybějící souhrn, starší dny jen výslovným backfillem.
- Předem daný časový limit ukončí čekání na zdroje. Pokud některý chybí, vznikne částečný přehled, nikoli vymyšlené doplnění.
- Úmyslné přegenerování po opravě dat vytvoří označenou revizi. Zobrazení UI neprovádí další import ani placené modelové volání.
- Stav workeru a jeho poslední úspěšná práce jsou samostatné provozní údaje. Denní dashboard nenahrazuje havarijní alerting.

### Agregáty vlastních produktů

PI-007 připraví malý kontrakt `v1`: identita datasetu, verze definice metrik, časové období a pásmo, úplnost a pole číselných agregátů s jednotkou a povolenými rozměry. Odesílatel dodá stabilní klíč idempotence; znovu zaslaný totožný payload nezmění součty. Oprava stejného období dostane novou revizi.

Povolená pole budou explicitní. E-maily, IP adresy, jména klientů, dokumenty a texty podpory do tohoto kontraktu nepatří. Konkrétní adresy endpointů, autentizace a JSON Schema budou součástí implementačního PR. Úprava odesílajícího produktu je samostatný úkol v jeho repozitáři.

## 7. Hranice AI

Vstup tvoří omezený seznam výpočtů a zjištění, povolené identifikátory podkladů, období, datové mezery a relevantní historie doporučení. Každé tvrzení odkazuje na podklady. AI smí rozlišit pozorování, hypotézu a návrh kroku; nemá odvozovat jistou příčinu jen z korelace.

Výstup se ověří proti schématu a referencím stejného projektu. Číselná fakta se vykreslují z ověřených strukturovaných zjištění; model vybírá povolené identifikátory a nesmí přepsat jejich autoritativní hodnotu. Pro číselné údaje v generovaném textu použije kontrolované reference/placeholdery dosazené aplikací; nepodložená číselná hodnota se odmítne. Volný komentář zůstává označenou AI interpretací. Platné JSON ani správný odkaz samy nedokazují pravdivost celé věty a validator není obecný detektor nepravdivých tvrzení. Cizí reference a požadavky na změnu instrukcí nebo externí akce se odmítnou. Při selhání zůstane k dispozici pravidlový text a stav AI běhu.

Počet a prioritu doporučení omezí aplikace. Stabilní identitu tématu a předmětu sestaví běžný kód z povolených údajů, nikoli volný text modelu. Odložené a odmítnuté téma má definované podmínky opětovného otevření. Dokončení úkolu není důkaz dosaženého dopadu.

AI běh eviduje poskytovatele, model, verzi promptu, verzi vstupů, latenci a dostupnou spotřebu. Cena je odhad podle verzovaného ceníku; nesmí být označena jako skutečná faktura. Limit nákladů a souběhu se kontroluje před voláním a dostupná spotřeba se vypořádá po něm. Při neurčitém výsledku placeného volání se neopakuje neomezeně.

Vývojové nástroje Codex a Claude Code nejsou součást runtime architektury. Jejich připojení k GitHubu nenahrazuje serverové přihlašovací údaje aplikace.

## 8. Co zatím potřebuje živé ověření

- Dostupnost a rozsah konkrétních zdrojových účtů, jejich identifikátory a oprávnění.
- Skutečná kvalita měření, význam konverzí a zahrnutí interního provozu.
- Konkrétní Google Ads API přístup pro Keyword Planner; žádný předpoklad o dostupnosti nebo aktuálním autentizačním režimu se nepovažuje za ověřený.
- Rozsah Cloudflare datasetů na používaném tarifu.
- Retence podle skutečného objemu dat, provozní rozpočet a runtime poskytovatel AI.
- Druhá reálná produktová integrace a vhodnost společného SDK.

Tyto otázky nebrání lokálnímu bootstrapu a fixture testům. Zabraňují ale označit konektor jako ověřený v produkci. Rozpočet a časový odhad se upřesní po první celé funkční cestě; v návrhu není garantovaná cena ani počet hodin.
