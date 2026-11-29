# Vývoj s Codexem a Claude Code

## Společný kontext

`AGENTS.md` je společný zdroj pravidel. `CLAUDE.md` obsahuje pouze import `@AGENTS.md`, aby se stejná pravidla načítala i ve variantách Claude Code, kde se `AGENTS.md` přímo nenačítá. Nezakládej druhou kopii architektury nebo backlogu pro každý nástroj.

Codex používá projektové `AGENTS.md`; oficiální dokumentace popisuje také nadřazené a konkrétnější instrukce. Claude Code podporuje importy v `CLAUDE.md` i přímé načítání `AGENTS.md` podle prostředí a nastavení. Při přidání instrukcí do podadresářů ověř chování obou nástrojů; kořenový import není automatický import všech vnořených souborů.

Zdroje ověřené 29. 11. 2026: [Codex AGENTS.md](https://learn.chatgpt.com/docs/agent-configuration/agents-md), [Claude Code: společný soubor instrukcí](https://code.claude.com/docs/en/memory#share-one-file-with-other-coding-tools).

## Jeden úkol od zadání k předání

1. Vyber konkrétní úkol z backlogu nebo issue a přečti jeho závislosti, `AGENTS.md` a potřebnou část návrhu. Ověř aktuální stav větve; nepředpokládej, že předchozí konverzace popisuje poslední commit.
2. Jeden nástroj implementuje v pracovní větvi. Na začátku vymezí pozorovatelný výsledek a způsob ověření.
3. Implementátor splní akceptaci, spustí relevantní kontroly a připraví PR s výsledkem a omezeními.
4. Druhý nástroj dostane zadání, přesný základ a finální commit/diff. Provede nezávislé review konkrétní změny.
5. Implementátor opraví potvrzené nálezy. Po opravách se kontroluje aktuální commit, nikoli starší verze změny.
6. Člověk posoudí PR a rozhodne o merge podle domluveného rozsahu. Automatické CI samo není povolení k produkčnímu nasazení.

Role lze střídat. Neexistuje pevné pravidlo, že jeden nástroj píše backend a druhý frontend. Nezávislé review je doporučený způsob práce, nikoli náhrada testů nebo pokyn dvakrát opisovat stejný posudek.

### Souběžná práce

Používej oddělené větve a pracovní kopie/worktrees. Dva implementátoři nemají současně měnit stejné soubory ve stejné pracovní kopii. Úkoly s měnícím se společným schématem jsou závislé; paralelizuj je až po dohodě a stabilizaci kontraktu.

## První implementační zadání

Následující text lze použít v obou nástrojích po sloučení přípravných dokumentů nebo nad větví, která je obsahuje:

```text
V repozitáři hrabosh/project-intelligence implementuj pouze PI-001
z docs/backlog.md. Nejdřív přečti AGENTS.md, docs/design.md
a aktuální zadání issue, pokud existuje.

Připrav spustitelný základ Symfony aplikace s PostgreSQL,
přihlášením jednoho správce a oddělením dvou demo projektů.
Dodrž akceptační kritéria PI-001. Ověř čistou instalaci,
doplň skutečně fungující příkazy do README a minimální CI.

Pracuj v samostatné větvi a připrav pull request.
Externí konektory a AI jsou součást dalších úkolů.
V předání uveď konkrétní ověření a případné blokery.
```

Přístupy k Better Stack, Googlu nebo modelu tento první úkol nepotřebuje. Konfiguraci autentizace vývojáře vůči GitHubu spravuje zvolený nástroj a prostředí; přidání repozitáře do jednoho konektoru se nepovažuje za nastavení všech ostatních prostředí.

## Zadání pro review

```text
Proveď review PR <URL> v hrabosh/project-intelligence.
Přečti AGENTS.md, související issue a změny vůči uvedené základní větvi.
Uveď kontrolovaný head commit.

Hledej konkrétní chyby proti akceptaci, regresi, chybějící
autorizaci/projektový kontext a nedostatečné ověření rizikové logiky.
Každý nález dolož scénářem, dopadem a místem v kódu.
Odděl chyby od návrhů mimo rozsah. Pokud závažný nález nemáš,
uveď to a popiš hranice provedeného ověření.
```

## Předání mezi nástroji

Předávací zpráva obsahuje větev a commit, cíl, splněnou akceptaci, změněné kontrakty/migrace, skutečně spuštěné příkazy a jejich výsledky, známé problémy a další nejmenší krok. Neobsahuje klíče, exporty účtů ani soukromé zákaznické údaje.

Issue je zdroj aktuálního stavu práce. Backlog popisuje plán a výchozí akceptaci; při změně rozsahu ji synchronizuj s issue. Historie chatu ani lokální paměť asistenta nenahrazují schválený kontrakt v repozitáři.

## Kontroly podle změny

| Změna | Užitečné ověření |
| --- | --- |
| Dokumentace | Odkazy, konzistence a skutečný stav implementace. |
| Přihlášení/projekty | Funkční test neautorizovaného přístupu a záměny projektu. |
| Konektor | Fixture úspěchu, stránkování, chyb oprávnění, 429, timeoutu a opakování. Live smoke až s nakonfigurovaným účtem. |
| Výpočty | Známé vstupy a výstupy; nula vs chybějící hodnota, hranice období, pásma, malé počty. |
| Denní běh | Opakování, souběh, částečné zdroje, výpadek workeru a změna času. |
| AI | Fake poskytovatel, schéma, cizí/neexistující reference, nepodložené číslo, limit a fallback. |

Skutečné příkazy budou uvedené v README po PI-001. Dnes neexistuje běžící aplikace ani CI, které by šlo těmito dokumenty prohlásit za ověřené.
