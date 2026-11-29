# Výchozí backlog

Stav: žádný z níže uvedených implementačních úkolů zatím není v tomto repozitáři hotový. ID `PI-001` až `PI-007` jsou plánovací identifikátory, nikoli čísla GitHub issues. Pokud je založené odpovídající issue, jeho stav určuje aktuální průběh práce.

## GitHub issues

| Plánovací ID | Issue |
| --- | --- |
| PI-001 | [#2 — Spustit aplikaci a oddělit projekty](https://github.com/hrabosh/project-intelligence/issues/2) |
| PI-002 | [#3 — Better Stack a pravidlový provozní přehled](https://github.com/hrabosh/project-intelligence/issues/3) |
| PI-003 | [#4 — Search Console a podložené SEO změny](https://github.com/hrabosh/project-intelligence/issues/4) |
| PI-004 | [#5 — AI vysvětlení denního přehledu](https://github.com/hrabosh/project-intelligence/issues/5) |
| PI-005 | [#6 — Návaznost doporučení a rozhodnutí správce](https://github.com/hrabosh/project-intelligence/issues/6) |
| PI-006 | [#7 — GA4 a kvalita měření návštěvnosti](https://github.com/hrabosh/project-intelligence/issues/7) |
| PI-007 | [#8 — Kontrakt vlastních agregovaných metrik](https://github.com/hrabosh/project-intelligence/issues/8) |

## Pořadí vývoje

První užitečný výsledek končí PI-002. PI-003 a PI-004 přidají SEO a AI přehled; PI-005 návaznost doporučení. GA4 a produktové metriky rozšíří ověřenou cestu o růst a obchod. Nemusí být dokončený celý seznam, aby aplikace začala sloužit správci.

## PI-001 — Spustit aplikaci a oddělit projekty

**Cíl:** Správce spustí aplikaci z čistého checkoutu, přihlásí se a přepne mezi dvěma syntetickými projekty.

**Závislosti:** žádné implementační; vychází z přípravné dokumentace.

**Rozsah:** PHP/Symfony základ, PostgreSQL, reprodukovatelné lokální prostředí, jednoduché přihlášení jednoho správce, Project a minimální serverové UI. Založení správce a projektu může být CLI příkaz; není potřeba plný konfigurační formulář.

**Akceptace:**

- [ ] Dokumentovaný postup z čistého checkoutu nainstaluje zamčené závislosti, spustí služby, provede migrace a otevře aplikaci.
- [ ] Přístup k projektovým stránkám vyžaduje přihlášení. Instalace neobsahuje sdílené výchozí produkční heslo.
- [ ] Projekt má stabilní ID, unikátní slug, název a platné IANA časové pásmo.
- [ ] Dva syntetické projekty prokazují správné směrování a oddělení dat; demo je zřetelně označené.
- [ ] Funkční test ověřuje nepřihlášený přístup a správný projektový kontext. Health endpoint neprozrazuje konfiguraci.
- [ ] Existuje základní CI s instalací, statickou kontrolou a relevantními testy, bez produkčních secrets.
- [ ] README uvádí pouze skutečně ověřené příkazy pro instalaci, spuštění a kontroly. Údaje o stavu v README, AGENTS a navazující dokumentaci odpovídají implementaci.

**Mimo rozsah:** konektory, AI, fronta bez reálného jobu, fakturace, veřejná registrace a obecný systém týmových rolí.

## PI-002 — Better Stack a pravidlový provozní přehled

**Cíl:** Připojený projekt vidí poslední známý stav vybraných monitorů, incidenty a uložený denní provozní přehled.

**Závislosti:** PI-001. Live ověření navíc vyžaduje konfiguraci skutečného účtu; fixture testy ji nepotřebují.

**Rozsah:** první zdrojová konfigurace, normalizované verzované podklady, background import, denní pravidlový přehled a informace o kvalitě dat. Na tomto konkrétním konektoru vznikne nejmenší potřebný společný kontrakt pro další zdroje.

**Akceptace:**

- [ ] Projekt má explicitně přiřazené monitory. Sběr provádí pouze čtecí operace; incidenty ani monitoring neupravuje.
- [ ] UI ukazuje aktuální známý stav, měřené období, poslední úspěšný import a případnou chybu posledního pokusu.
- [ ] Neúspěch nebo částečná odpověď nezmění stav na „vše v pořádku“ a nevymaže úplná historická data.
- [ ] Sběr respektuje stránkování, timeouty, limity a omezené opakování. Starší duplicitní import nepřepíše novější stav.
- [ ] Opakovaný či souběžný běh neduplikuje incidenty ani snapshoty; oprava dat má dohledatelnou revizi.
- [ ] Denní přehled se uloží jednou pro místní den projektu. Opakování, restart a přechod času nemají za následek duplicitní přehled. Oprava vytváří označenou revizi.
- [ ] Každé tvrzení přehledu má podklady. Procentní dostupnost se uvádí jen z odpovídajícího pokrytí/metriky, nikoli odhadem z počtu incidentů.
- [ ] Testy pokrývají úspěch, neplatný přístup, 429, timeout, selhání další stránky, opakování, souběh a rozdílné projekty.
- [ ] Před označením konektoru za live-ověřený proběhne bezpečný smoke proti skutečnému účtu; bez přístupu zůstane tento stav výslovně neověřený.

**Mimo rozsah:** náhrada alertingu Better Stack, obecný monitoring serverů, AI a automatické řešení incidentů.

## PI-003 — Search Console a podložené SEO změny

**Cíl:** Správce uvidí organické vyhledávání a konkrétní stránky nebo dotazy, které stojí za kontrolu.

**Závislosti:** PI-002 a jeho stabilní datový kontrakt. Přístup k přesně přiřazené property pro live ověření.

**Akceptace:**

- [ ] Čtecí autorizace a property jsou přiřazené projektu. Data a cache respektují také dimenze, filtry a typ vyhledávání.
- [ ] Import uloží kliknutí, imprese, CTR a pozici v jejich významu daném zdrojem, s obdobím a metadaty úplnosti.
- [ ] Souhrnné hodnoty se získají odpovídajícím agregovaným dotazem; nevznikají prostým součtem top dotazů ani průměrem jejich CTR/pozic.
- [ ] Výběr dokončených období je explicitní. Předběžná data, vynechaný den nebo zkrácený výběr nejsou bez dalšího nula ani úplný dataset.
- [ ] Zpětný import bezpečně zachytí opravená data; starší souhrn stále odkazuje na původní podklady.
- [ ] Aplikace počítá srovnání deterministicky, u malého objemu ukazuje i absolutní hodnoty a nevymýšlí procento při nulovém základu.
- [ ] Testy ověřují období a pásmo zdroje, neúplná data, opravu, stránkování/limity a izolaci dvou properties.
- [ ] Live výstup lze dohledat ke stejné property, období a filtrům. Případné rozdíly od rozhraní poskytovatele jsou popsané.

**Mimo rozsah:** univerzální měřič pozic, automatické publikování SEO obsahu a Keyword Planner.

## PI-004 — AI vysvětlení denního přehledu

**Cíl:** Uložená provozní a SEO zjištění dostanou srozumitelné vysvětlení a nejvýše tři podložené návrhy dalšího kroku.

**Závislosti:** PI-002 a PI-003. Runtime poskytovatel a budget se zvolí v rámci úkolu; testy používají fake.

**Akceptace:**

- [ ] Jedno aplikační rozhraní má skutečný serverový adapter a fake pro automatizované testy.
- [ ] Model dostává omezené podklady stejného projektu; žádné přístupové údaje ani libovolné nástroje/síťový přístup.
- [ ] Výstup rozlišuje pozorování, hypotézu a doporučení. Schéma i reference na podklady se validují. Číselná fakta a kontrolované reference v textu vykresluje kód z uložených zjištění; model nesmí přepsat hodnotu. Volný komentář je označený jako AI interpretace, jejíž pravdivost samotná reference nezaručuje.
- [ ] Chybějící zdroj nebo neúplné období zůstane přiznané. Nulový počet podložených návrhů je platný výsledek.
- [ ] Výsledek se uloží s verzí promptu, vstupů, modelem, dostupnou spotřebou a označeným odhadem ceny.
- [ ] Před voláním se uplatní konfigurovaný rozpočet a limit souběhu. AI lze vypnout; timeout, neplatný výstup a vyčerpaný rozpočet vedou k pravidlovému přehledu.
- [ ] Opakované doručení stejného jobu ani obnovení stránky nezpůsobí další placené generování téhož hotového běhu.
- [ ] Testy pokrývají cizí/neexistující referenci, nepodloženou hodnotu, instrukci podstrčenou ve zdrojovém textu, timeout a souběžné čerpání limitu.

**Mimo rozsah:** automatické externí akce, obecný chat, více orchestrace agentů a veřejná integrace vývojových asistentů do runtime.

## PI-005 — Návaznost doporučení a rozhodnutí správce

**Cíl:** Stejný problém nevytváří každý den nový úkol a správce může sledovat jeho vyřízení.

**Závislosti:** PI-004.

**Akceptace:**

- [ ] Doporučení má projekt, téma a předmět odvozený z povolených zjištění, podklady, prioritu a historii.
- [ ] Stabilní identita a deduplikace vznikají deterministicky; změna formulace modelu nevytváří nové téma.
- [ ] Správce může přijmout, odložit, odmítnout a dokončit doporučení; mutace vyžadují přihlášení a správný projektový kontext.
- [ ] Odložení má datum; odmítnutí a návrat problému mají popsané podmínky znovuotevření. Model je nemůže svévolně obejít.
- [ ] Nový výskyt po skutečném odeznění lze odlišit od trvajícího problému.
- [ ] Stav dokončeno neznamená automaticky prokázaný přínos. Případná změna metrik se vyhodnotí samostatně.
- [ ] Testy ověří opakovaný souhrn, souběh, odložení, odmítnutí, návrat problému a oddělení projektů.

## PI-006 — GA4 a kvalita měření návštěvnosti

**Cíl:** Přidat návštěvnost a definované klíčové události ke stávajícímu přehledu.

**Závislosti:** stabilní konektorový kontrakt PI-003; pro AI interpretaci PI-004.

**Akceptace:**

- [ ] Čtecí Data API konektor používá explicitní property a neplete se s odesíláním analytických událostí.
- [ ] Pro zvolené metriky je zdokumentovaný význam, jednotka, pásmo a agregace. Seznam klíčových událostí vychází z konfigurace projektu.
- [ ] Dostupná metadata o kvalitě, omezeních či prahování se zachovají a promítnou do souhrnu. Nepřítomnost metadata se nevydává za důkaz úplnosti.
- [ ] Interní provoz, souhlas s analytikou a rozdíl mezi uživatelem, návštěvou, událostí a obchodní konverzí jsou zohledněné v definicích a omezeních.
- [ ] Neúplná období se nepoužijí jako důkaz poklesu; hodnoty se neztotožňují s firemním účetnictvím.
- [ ] Fixture testy pokrývají chyby, opakování, omezená data a projektovou izolaci. Live smoke je samostatně doložený.

## PI-007 — Kontrakt vlastních agregovaných metrik

**Cíl:** Přijmout obchodní nebo produktové agregáty z libovolného produktu bez závislosti na jeho frameworku.

**Závislosti:** PI-002; souhrn využije PI-004. Změna odesílajícího produktu je samostatný úkol v jeho repozitáři.

**Akceptace:**

- [ ] Existuje verzovaný kontrakt a syntetický příklad s definicí metrik, jednotkou, obdobím, pásmem a úplností.
- [ ] Identita projektu pochází z autentizovaného integračního přístupu. Payload nemůže vybrat cizí projekt.
- [ ] Validace povoluje jen definovaná pole, rozměry, datové typy a rozumnou velikost požadavku.
- [ ] Opakovaný payload nevytváří další hodnoty; oprava období má novou verzi a zachovává starší podklady.
- [ ] Osobní údaje, IP adresy, dokumenty a texty podpory nejsou součástí kontraktu ani fixture.
- [ ] Dva rozdílné syntetické produkty projdou stejným kontraktem bez podmínek v jádře podle názvu produktu.
- [ ] Serverová část má testy autentizace, záměny projektu, opakování, opravy a neplatného vstupu.
- [ ] Před označením přenositelnosti za živě ověřenou projdou kontraktem dva skutečné produkty. Samotné fixture nejsou důvod vyčlenit SDK.

## Navazující integrační etapy

Tyto položky ještě nejsou kompletní implementační zadání. Před rozdělením na issues se ověří konkrétní účet a přínos.

| Etapa | První konkrétní výsledek | Co ověřit před implementací |
| --- | --- | --- |
| Cloudflare | Stav připojení a dostupné HTTP/cache metriky dané zóny s uvedením kvality a stáří | Zóna, token, dataset, plán, retence, sampling a kvóty. Žádné změny DNS/WAF. |
| Keyword Planner | Doložené odhady poptávky pro několik témat s lokalitou, jazykem a obdobím | Aktuální Google Ads API přístup, oprávnění a význam/rozlišení vrácených odhadů. CSV import může být první alternativou. |
| GitHub | Nasazení/commity jako časový kontext zjištění | Repozitáře, oprávnění a skutečný význam deploy událostí. |
| Sentry | Přehled nových či zhoršujících se chyb | Organizace, projekty a bezpečný rozsah exportovaných polí. |
| Druhý skutečný produkt | Ověření konfigurace a metrik bez úpravy jádra | Konkrétní produkt, význam jeho metrik a samostatná autorizace jeho změn. |
| SDK | Menší opakovaný kód dvou fungujících integrací | Doložená duplicita a stabilní kontrakt; není podmínkou připojení produktu. |

Nový konektor nemá přebírat vlastní scheduler, datový model ani LLM prompt, pokud je umí vyjádřit již ověřený kontrakt. Pokud potřebuje jinou časovou zrnitost nebo kvalitu dat, musí to být přiznané v kontraktu, nikoli skryté převodem na zdánlivě stejné číslo.
