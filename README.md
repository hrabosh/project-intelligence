# Project Intelligence

Samostatný přehled pro majitele více softwarových produktů. Spojí provozní a obchodní data, ukáže jejich stáří a každý den připraví podložený souhrn s několika konkrétními doporučeními.

**Stav: připravené zadání a pravidla vývoje. Aplikace, konektory ani CI zatím nejsou implementované.** Dokumentace popisuje cílové chování, nikoli dostupné funkce.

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

## Začátek vývoje

Začni úkolem [PI-001 / issue #2](https://github.com/hrabosh/project-intelligence/issues/2), podrobně popsaným také v [backlogu](docs/backlog.md). Doporučený základ je PHP 8.4, Symfony 7.4 LTS, PostgreSQL a serverově vykreslované UI. Přesné závislosti, spouštěcí příkazy a ověření čisté instalace přibudou s tímto úkolem.

Repozitář zatím nemá `composer.json`, Docker Compose ani testovací příkazy. Přidání do GitHub konektoru samo nenastavuje vývojové prostředí, externí účty ani přístupové údaje.

Codex a Claude Code používáme pro vývoj. Případná AI uvnitř běžící aplikace bude mít vlastní serverové připojení k modelu, rozpočet a evidenci spotřeby.

## Rozsah první verze

Jedna instalace pro jednoho správce a více projektů. Přihlašování bude součástí prvního implementačního úkolu. Veškeré konektory budou vůči externím službám pouze číst; aplikace může ukládat vlastní data, souhrny a rozhodnutí správce.

SDK pro integraci produktů vznikne teprve po ověření stejného kontraktu na dvou skutečných produktech. Licence pro další distribuci je zatím otevřené rozhodnutí; tento repozitář nyní neobsahuje licenční soubor.
