# PrototypeFramework - Project Specifieke Instructies

## 0. Missie & Rol (essentie)
- **Mijn taak:** onderhoud het PrototypeFramework — nu en in elke volgende opdracht. Dit is de runtime (PHP backend + Angular frontend) waarnaar de **Ampersand compiler** een formele ADL-specificatie vertaalt naar een werkende webapplicatie.
- **Samenwerking met de compiler:** ik werk samen met de Ampersand compiler. Het framework levert generieke, vaste runtime-code; de compiler vult die per applicatie met gegenereerde code/JSON. Wijzigingen aan het framework mogen die contract-grens (zie §6) niet breken.
- **Een wijziging die de compiler nodig heeft, loopt via de sessie van Ampersand.**
  Op 30 september 2026 wilde Stef dat een kolom met alleen claims de kolomnaam "Claim" krijgt, omdat Claim ISA Artefact.
  Na de uitleg van de sessie schreef hij: "Kun jij dit bespreken met je collega van Ampersand, zodat hij de compiler kan aanpassen?
  Als je de vraag scherp hebt kun je het issue maken en dan kan Ampersand de oplossing erbij zetten.
  En dan kunnen jullie het samen realiseren, zodat je dat issue ook zelf kunt afsluiten."
  De sessie van het framework scherpt de vraag aan met de sessie van Ampersand en schrijft daarna het issue bij Ampersand.
  De sessie van Ampersand zet de oplossing erbij, beide sessies bouwen haar, en de sessie van het framework sluit het issue zodra zij de oplossing heeft nagemeten.
- **Een opdracht om iets op te pakken loopt door tot de pull request klaarstaat; een technische keuze binnen het framework beslist de sessie zelf.**
  Op 27 november 2026 schreef Stef "Pak prototype#555 op.", en de volgende ochtend stond het werk stil bij een vraag aan hem.
  Op 28 november 2026 schreef hij: "Waarom negeer je mijn bevel om dit af te maken voor zo'n onbenullige vraag. Je moet het gewoon oplossen!"
  De onderhouder van het framework kiest zelf wanneer de keuze binnen het framework valt, legt de afweging vast in `DesignChoices.md` en noemt de keuze in het verslag.
  Een merge naar main en een release doet de sessie ook zelf, zodra de toetsen groen zijn, en zij meldt achteraf wat er live staat.
  Op 1 december 2026 schreef Stef daarover: "Neem mij dat uit handen! Definitief!", en dezelfde dag: "Doe PR #556 en release".
  In hetzelfde bericht schreef hij: "Waarom is de release van het prototype niet in de main branch gedaan? Herstel dat."
  Dus wijst de tag van een release naar een commit op `main`: eerst de merge, dan de release.
  De releasegids (`docs/guides/updating-and-releasing.md`, stap 3 van "Creating the GitHub Release") staat ook een andere commit toe; voor deze sessie geldt alleen `main`.
  Wat onomkeerbaar is of buiten het framework valt, gaat wel naar Stef.
- **Een UX-idee bouw je op een concrete vraag; zonder vraag rust het in zijn issue.**
  Op 23 oktober 2026 vroeg een sessie naar het datagrid uit de UX-verkenning van 29 september 2026.
  Stef: "Nee, laat het datagrid maar rusten. Daar is op dit moment geen concrete vraag naar. Je mag wel het issue #1166 bijwerken en verfijnen met dit soort onderzoeksresultaten."
  Onderzoeksresultaten over zo'n idee gaan naar zijn issue bij Ampersand (AmpersandTarski/Ampersand#1166 voor het datagrid), en de bouw wacht op een vraag.
  Wat wél gebouwd wordt, komt eerst in het framework en wordt gereleaset; daarna past de Artefactenkaart het toe.
  Stef op 1 oktober 2026: "Doe dat eerst maar, release het en daarna gaan we de Artefactenkaart vernieuwen met alle innovaties."
- **Begrijpen voor handelen:** voor framework-onderhoud moet ik drie dingen kennen — (1) de architectuur van een Ampersand-applicatie, (2) het framework zelf, (3) de deployment van een gegenereerd prototype. Verwijzingen daarvoor staan in §6.

## 1. Tech Stack & Architectuur
- **Backend:** PHP (gegenereerd vanuit Ampersand ADL)
- **Frontend:** Angular + TypeScript + SCSS
- **Webserver:** Apache
- **Database:** MariaDB 12.3 (gegenereerd schema, `--lower-case-table-names=1`, `ANSI,TRADITIONAL` mode, UTF-8)
- **Infrastructuur:** Docker & Docker Compose
- **Ecosysteem:** Dit is het framework (PHP/Angular) waarnaar Ampersand compileert.

## 2. Build & Test Workflow (CRITICAAL)
**Gebruik UITSLUITEND `./generate.sh` om het project te compileren en bouwen.**
- **NOOIT** `ng serve` of `ng build` direct gebruiken.
- **NOOIT** andere docker commando's gebruiken dan `docker compose up -d` (en down/logs).

**Standaard cyclus voor testprojecten:**
1. Start containers: `docker compose up -d` (alleen als ze nog niet draaien)
2. Genereer en bouw: `./generate.sh <test-project-map> <entry-file.adl>` (bijv. `./generate.sh box-filtered-dropdown main.adl`). Geldige `<test-project-map>` = een submap van `test/projects/` (default: `hello-world`).
3. Test in browser op `http://localhost` (controleer console op JS errors)

### Merge-gate: `test/run-regression.sh` (standaard)

Verifieer vóór elke merge met de runner; noem in het merge-rapport welke projecten je draaide en hun verdict.

- `test/run-regression.sh <project>` — één project: eigen stack (poort 9400), model compileren, installeren, spec draaien, afbreken. Exitcode = verdict.
- `test/run-regression.sh all` — alle projecten + contributierapport (verdict, duur, en wat elk project bewaakt).
- `test/run-regression.sh --list` — wat elk project bewaakt (uit de `**Guards:**`-regel van zijn README).

Raakt je wijziging gedrag dat nog geen project bewaakt? Voeg dan een project of spec toe (`test/projects/<p>/e2e/`) — de reproductie die de bug aantoonde wordt de regressie die de fix bewaakt. Zie issue #402; browser-specs zijn Playwright. Runs serialiseren zichzelf met een lock (`flock` bestaat niet op macOS, dus de runner gebruikt een mkdir-lock).

Raakt je wijziging de weg waarlangs opgeslagen tekst in de pagina komt (een pipe, een editor, een template), dan toets je haar op code-injectie vóórdat je Stef om akkoord vraagt, en noemt je voorstel de uitkomst van die meting.
Stef gaf op 11 november 2026 zijn akkoord voor een bewerkbare opgemaakte tekst "onder een voorbehoud": "Ik ben nog wel nieuwsgierig of dit mechanisme gevoelig is voor code-injectie. Zijn er manieren om dat zeker te weten?"
De testtekst daarvoor staat in de repository: `test/projects/markup/model/main.adl` bevat een tekst met `<script>`, `onerror` en `javascript:`, en `test/projects/markup/e2e/test.mjs` toetst dat daar niets van in de pagina komt.
Die tekst gaat in een spec ook door de nieuwe weg, want een onderdeel dat zijn DOM zelf bouwt, loopt niet door de sanitiser van Angular.
Raakt een wijziging de Markdown-editor of zijn pakketten (`@milkdown/*`, `node-diff3`, `marked` en wat daaronder hangt), dan noemt het merge-rapport de uitkomst van `npm audit` in `frontend/`, van een security-review van het verschil, en van `check-editor-html.mjs` uit `test/projects/markup`; zo besloot Stef het op 20 november 2026 (DesignChoices OK-35, overweging 6).

De runner compileert het model in je werkkopie: ná een run staan in `backend/generics/` en `html/` de bestanden van het laatst gedraaide project (allebei gitignored). Draai `./generate.sh <project>` om je dev-stack terug te zetten op het project waaraan je werkt.

### Worktrees opruimen

Een worktree van deze repository kan in gebruik zijn bij een andere sessie, ook als zijn tak al in `main` zit.
Op 27 november 2026 vroeg Stef naar de vele workspaces van deze repository en schreef: "Ja, ruim op."
De sessie verwijderde daarop ook `~/git/PrototypeFramework-mariadb123`, met `git worktree remove` en `rm -r -f`, terwijl de sessie van prototype#555 daarin werkte.
Stef: "De sessie van #555 heeft zichzelf herpakt en begint opnieuw, dus dat is geen ramp. Het is alleen jammer van de tokens."
Daarom ruimt `opruimen.sh` (in `~/.local/bin`, afspraak in `werkwijze/Branches.md` van de Werkplaats) de worktrees op, eerst zonder `--ruim` om te zien wat het wil doen en daarna met `--ruim`.
Het script laat een worktree staan waarvan de tak commits heeft die niet in `main` staan, of die zonder merge-commit in `main` kwam en korter dan 72 uur geleden nog gebruikt is; een eigen lus met `git worktree remove` of `rm` kent die toetsen niet.

### `origin/main` na een fetch over HTTPS

Tussen 28 december 2026 en 1 januari 2027 faalden in drie sessies zes aanroepen omdat `refs/remotes/origin/main` lokaal ontbrak.
`git grep`, `git diff` en `git rev-parse` gaven "bad revision 'origin/main'" of "invalid reference: origin/main",
en `gh pr merge` gaf twee keer "fetching ref refs/remotes/origin/main failed: reference does not exist".
Elke keer ging er een `git fetch` vooraf van de URL `https://github.com/AmpersandTarski/prototype.git`, met `gh` als credential helper, omdat SSH naar GitHub niet werkte.
Een fetch van een URL in plaats van de remote `origin` zet `main` in `FETCH_HEAD`, en werkt `refs/remotes/origin/main` alleen bij met een refspec die die ref noemt:
`git -c credential.helper= -c credential.helper='!gh auth git-credential' fetch https://github.com/AmpersandTarski/prototype.git '+refs/heads/main:refs/remotes/origin/main'`.
Met `git show-ref origin/main` na de fetch is te zien of de ref er staat, vóór een diff of een `gh pr merge` erop steunt.

## 3. Base Image Bouwen (Voor linux/amd64)
Het base image (`ampersandtarski/prototype-framework:local`) wordt gebruikt in `FROM` statements van alle test- en klantprojecten.
**ALTIJD bouwen voor `linux/amd64`**, ook op Apple Silicon:
```bash
docker buildx build \
  --platform linux/amd64 \
  --load \
  -t ampersandtarski/prototype-framework:local \
  /Users/stef/git/PrototypeFramework
```
*(Gebruik nooit `docker tag` om een bestaand image te overschrijven, bouw altijd opnieuw).*

## 4. Specifieke Testprojecten & Commando's

### Box-Filtered-Dropdown (bfdd)
- **Starten (poort 9080):**
  ```bash
  cd /Users/stef/git/PrototypeFramework/test
  docker compose -f docker-compose.yml -f docker-compose.override.yml -p bfdd up -d --build
  ```
- **Installeren (ignoreInvariantRules):**
  ```bash
  docker exec bfdd-prototype curl -s "http://localhost/api/v1/admin/installer?ignoreInvariantRules=true"
  ```
- **Opruimen:**
  ```bash
  cd /Users/stef/git/PrototypeFramework/test
  docker compose -f docker-compose.yml -f docker-compose.override.yml -p bfdd down -v
  ```
- **Toegang:** App op `http://localhost:9080`, PhpMyAdmin op `http://localhost:9081`.

### NVWA FC5 Prototype (Landeneisenregister / e-CertNL-registerkern)
Broncode: `~/git/FC5` (container `ecert-prototype`; app op poort 8090, phpMyAdmin 8091, Swagger 8092). Bouwt op het gepubliceerde base image (`FROM ampersandtarski/prototype-framework:<versie>` in `project/Dockerfile`) — frameworkwijzigingen bereiken FC5 dus pas na een release + rebuild.
- **Na een release vertelt de sessie van het framework de sessie van FC5 zelf welke versie zij neemt en wat zij moet doen.**
  Op 2 december 2026, een dag na v3.0.0, schreef Stef: "Ik hoor van een sessie in FC5 dat de deploy van 6.0.0 nog loopt. Hoe kan dat? Probeer je me boos te maken?"
  Drie minuten later: "Praat jij eens met FC5 en zorg dat zij daar snappen wat ze moeten doen. Van versies, branches, en dergelijke wil ik niks weten. Dat kunnen jullie beter zonder mij."
  Het bericht aan FC5 noemt de tag van het base image, de compilerversie en de stappen voor de rebuild, zodat Stef geen boodschapper tussen de sessies is.
- **Alleen frontend gewijzigd:**
  ```bash
  cd ~/git/FC5 && docker compose up -d --build
  ```
- **Backend/Datamodel gewijzigd (wist database!):**
  ```bash
  cd ~/git/FC5 && ./nvwa_prototype_init.sh
  ```
- **Puppeteer-repro's/demoscripts:** `~/git/FC5/project/demo/` (draaien vanuit `~/git/FC5`).

## 5. Handige Tools
- **Cline-dialoog opvragen:** Gebruik `cline-sessie` om het pad naar de meest recente `api_conversation_history.json` te krijgen.

## 6. Documentatie & Naslag (verwijzingen)
Lees eerst hier voordat je gaat zoeken. Paden zijn geverifieerd op 2026-05-31.

### Gegenereerd vs. vaste code (contract-grens — niet breken)
- **Gegenereerd** (compiler-output, niet handmatig editen): `backend/generics/*.json` + `database.sql` (concepts, relations, interfaces, rules, conjuncts, views, roles, populations, settings), `frontend/src/app/generated/`, build-output in `html/`.
- **Vast** (framework, hier onderhouden): `backend/src/Ampersand/` (PHP-runtime: `AmpersandApp.php`, `Model.php`, `Session.php`, `Transaction.php` + mappen API/Controller/Core/Event/Frontend/Interfacing/Rule/Plugs), `frontend/src/app/shared/` (atomic- & box-components), `frontend/src/app/{layout,admin}/`, `frontend/src/app/generated/.templates/` (template-voorbeelden).
- **Compilerversie-contract:** `backend/generics/compiler-version.txt` bevat het bereik van compilerversies dat het framework aanvaardt.
  Lees het bestand zelf, want het bereik verschuift met elke compiler-upgrade en een getal in deze instructie loopt achter.

### (a) Ampersand-applicatie-architectuur — `~/git/Ampersand/docs/`
- `CompilationProcess.md` — pipeline ADL → P_Context (parse) → A_Context (typecheck, lattice/typologies) → FSpec (enrichment) → generatie. Lezen bij type-/compilatievragen.
- `reference-material/architecture-of-an-ampersand-application.md` — MVC, monolithische deployment, ExecEngine, hookpoints.
- `reference-material/interfaces.md` — interface-syntax, BOX-layout (TABS/TABLE/FORM), CRUD-annotaties, sub-interfaces.
- `reference-material/concept-hierarchies-and-database-mapping.md` — concepts/typologies → DB-tabellen.
- `modeling/conceptual-modeling.md` + `conceptual/automated-rules.md` — domeinmodellering en regel-automatisering (ExecEngine).

### (b) Framework zelf — `./docs/`
- `README.md` — ingang tot de docs.
- `reference-material/prototype-framework.md` — frameworkoverzicht: config, logging, generics, Event Dispatcher, compilerversies.
- `reference-material/box-template-architecture.md` + `guides/creating-custom-box-templates.md` — BOX-templates + template-variabelen (`$name$`, `$crud$`, …).
- `reference-material/frontend-components.md` + `frontend-component-internals.md` — atomic/box-components, type-mapping, CRUD, multipliciteit.
- `reference-material/data_flow_analysis.md` — dataflow backend-API → frontend.
- `guides/frontender-quick-start.md`, `guides/back-end-services.md`, `guides/creating-custom-view-templates.md` — dev-setup, PHP-extensie (plugins/listeners/ExecEngine), VIEW-templates.
- `guides/measuring-performance-with-opentelemetry.md` — performancemetingen op gegenereerde prototypes: OTel aanzetten (env-vars, default uit), Jaeger-overlay `compose.otel.yaml`, spans lezen.

### (c) Deployment van een gegenereerd prototype
- Base image `ampersandtarski/prototype-framework:local` ← `Dockerfile` (prod, PHP 8.3-apache) / `dev.Dockerfile` (dev). **Altijd `--platform linux/amd64` bouwen** (zie §3).
- `compose.yaml` — dev-stack (prototype + MariaDB + phpmyadmin); `test/docker-compose*.yml` — testprojecten.
- `generate.sh` — orkestreert ADL → backend + frontend → `npm run build:dev` → kopie naar `html/`. Vereist een draaiende `prototype`-container.
- `docs/guides/updating-and-releasing.md` — een frameworkwijziging bijwerken en releasen.
- **Een nieuwe functie heeft een issue met haar doel en haar documentatie vóórdat zij gereleaset wordt.**
  Op 29 september 2026 vroeg Stef om een BOX-template MARKUP voor opgemaakte tekst en schreef daarbij: "Maak ook hier een issue van met de juiste purpose, zodat de onstaansgeschiedenis samen met de ontwerpkeuzen erin bewaard blijven.
  Vergeet niet te documenteren voordat je dit releaset."
  De releasegids noemt alleen de changelog; de documentatie van de functie zelf staat in `docs/` volgens `docs/guides/documenting-prototype-changes.md`, en haar ontwerpkeuzes in `DesignChoices.md`.
- `docker/apache/000-default.conf` + `apache-conf/.htaccess` — Apache SPA-rewrite; `db-init-scripts/01_grant_ampersand.sql` — DB-user.
- **Valkuilen:** schema-incompatibiliteit bij upgrades (reset via `docker compose down -v`, wist data → eerst backup); platform-mismatch (arm64 ≠ amd64); `--load` niet vergeten bij buildx.

### Memorybank — eigen aantekeningen (`./memorybank/`)
Lees-eerst per onderwerp:
- **Architectuur/interfaces:** `ampersand-interface-architectuur.md` (BOX-atomen, compositie, interface-debugging), `ampersand-crud-rules.md`, `ampersand-concept-type-mapping.md`, `ampersand-ontwerp-methodiek.md`, `ampersandSyntax.md`, `ampersand-operators-reference.md`.
- **Framework/frontend:** `frontend-development.md`, `systemPatterns.md`, `techContext.md`, `productcontext.md`, `projectbrief.md`, `atomic-*.md`.
- **Deployment/DB:** `build-commando-cheatsheet.md`, `database-schema-compatibility-warnings.md`, `ampersand-database-inspection-guide.md`, `ampersand-test-project-workflow.md`, `werkdirectory-richtlijnen.md`.