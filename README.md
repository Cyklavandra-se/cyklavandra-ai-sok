# Cykla & Vandra – AI-sök

WordPress-plugin för cyklavandra.se. Kunden beskriver sin drömresa med egna ord
("Vi är 6 personer som vill vandra i Italien i oktober …") och får 2–4 matchande
resor ur vårt utbud, med en kort motivering till varför varje resa passar.

## Funktioner

- **Fritextsökning med Claude:** frågan och resekatalogen skickas till Anthropic API.
  AI:n tolkar land, månad, aktivitet, nivå och gruppstorlek och väljer resor.
- **Katalogen byggs automatiskt** av alla publicerade sidor med taggen `guidad` eller
  `självguidad`, inklusive svårighetstaggarna `hike1–4` och `bike1–4`. Kommande
  guidade avgångar hämtas från The Events Calendar.
- **WPML:** en katalog per språk, och gränssnitt och svar på sidans språk.
  Inbyggda texter finns för sv, nb, da, en, de, fi, nl och fr.
- **Inställningar:** färger, hörnradie, bilder, antal träffar och alternativ,
  exempelfrågor och extra regler till AI:n.
- **Sökhistorik** utan IP-adress, så att man ser vad kunderna efterfrågar och inte hittar.
- **Skydd:** max antal sökningar per besökare och timme, ett tak per dygn och en kontroll
  av att anropet kommer från den egna sajten.

## Installation

1. Ladda ner senaste `cyklavandra-ai-sok.zip` under **Releases** – *inte* "Source code (zip)".
2. WordPress → Tillägg → Lägg till nytt → Ladda upp tillägg → Aktivera.
   Därefter kommer nya versioner automatiskt (se *Uppdateringar*).
3. Lägg API-nyckeln i `wp-config.php`:
   ```php
   define( 'CVAI_API_KEY', 'sk-ant-...' );
   ```
4. Lägg shortcoden `[cv_ai_sok]` på startsidan i varje språk.

Shortcode-attribut: `platshallare`, `knapp`, `exempel="nej"`,
`exempelfragor="Fråga 1|Fråga 2"`, `dolj="#karta"` (CSS-väljare för det som ska döljas vid sökning;
klassen `cvai-dolj` döljs alltid).

## Uppdateringar

Från 1.4.0 hämtar WordPress nya versioner direkt från GitHub-releaserna. De syns som
vanliga uppdateringar under **Tillägg** och **Kontrollpanel → Uppdateringar**.

- Klicka på **Aktivera automatiska uppdateringar** på raden för AI-sök i tilläggslistan
  om WordPress ska installera dem själv (annars klickar du *Uppdatera nu*).
- WordPress kollar två gånger per dygn. Länken **Sök efter uppdatering** på pluginens rad
  kollar direkt.
- Bara releaser med en färdigbyggd `cyklavandra-ai-sok.zip` räknas.

## Filer

| Fil | Innehåll |
|---|---|
| `cyklavandra-ai-sok.php` | Katalog, prompt, REST-endpoint (`/wp-json/cvai/v1/search`), shortcode, admin |
| `includes/i18n.php` | Texter per språk |
| `cyklavandra-meny.php` | Gemensam meny Cykla&Vandra – kopieras oförändrad från `bokningsformular` |
| `includes/updater.php` | Uppdateringar från GitHub-releaser |
| `assets/cvai.js` / `cvai.css` | Sökrutan och resultatkorten |
| `wpml-config.xml` | Gör exempelfrågor och shortcode-attribut översättningsbara |

## Ny version

1. Höj `Version:` och `CVAI_VERSION` i `cyklavandra-ai-sok.php` och lägg en rad under
   *Versioner* nedan (den blir releasetexten).
2. Committa och pusha till `main`.
3. På GitHub: **Actions → Bygg release → Run workflow** (gren `main`). Den skapar taggen
   `vX.Y.Z` från `Version:`, releasen och zip-filen. Det går också att pusha taggen
   (`git push origin vX.Y.Z`) eller skapa releasen för hand som förut.
4. Bygget stoppas om taggen inte stämmer med `Version:`.
5. Sajten hittar uppdateringen inom 12 timmar, eller direkt via *Sök efter uppdatering*.

**Lägg aldrig API-nycklar eller lösenord i repot.**

## Versioner

- **1.23.0** – Spanska och katalanska: inbyggda texter, exempelfrågor och bevakningsmejl. Förfiltret, platsfiltret och bevakningarna förstår spanska och katalanska ord för vandring, cykel, guidad/autoguiad, länder och världsdelar. (Tyska fanns redan.)
- **1.22.1** – Sparade exempelsvar görs bara om när katalogens innehåll ändras, inte när vilken sida eller vilket inlägg som helst sparas. Språkväljaren i sökhistoriken visar "Alla" i stället för ett tomt val (gamla sökningar utan språk).
- **1.22.0** – Google Analytics 4: händelserna `ai_search` (search_language, result_count, search_status = ok/no_results/error) och `ai_search_click` (search_language, tour_slug, result_position i hela svarslistan). Skickas med `gtag` eller `dataLayer` om de finns, annars inget. Söktexten skickas aldrig. Språket fanns redan i pluginens logg (kolumnen lang, fältet sprak i exporten).
- **1.21.0** – Bevakningar: hittar sökningen ingen resa kan kunden lämna sin e-post (med samtycke) för att få besked när en passande resa finns. Ny flik Bevakningar med bevakningar per språk, område och aktivitet, resor som nu matchar och utskick från sajten (ett mejl per person med kundens fråga och avregistreringslänk). Bevakningar raderas efter två år. Exporten får fältet `bevakning` (aldrig e-post). DB-version 5.
- **1.20.0** – Sökhistoriken: sökningar på andra språk än svenska, norska och engelska får en svensk översättning under frågan (AI:n översätter i samma anrop; fältet `fraga_sv` i exporten). Äldre sökningar får länken "Översätt" (Google Översätt). Resorna under Träffar och Klick är länkar med resans svenska namn. Ny språkväljare ovanför listan.
- **1.19.0** – Platsfilter: anger kunden ett land, en region, en ö eller en världsdel visas bara resor och destinationssidor där, både under "Bäst för er" och "Kan också passa". Finns inget där blir det inga träffar och texten "Vi hittade ingen resa…" med uppmaning att kontakta oss (no_hits i loggen) i stället för en resa i fel land. Servern kontrollerar mot AI:ns tolkning av land, så regeln gäller även när AI:n missar den. Världsdelar (Asien, Afrika, Syd-/Nordamerika, Oceanien) känns igen på alla språk; Europa och okända platser (t.ex. Alperna) ger inget filter. Borttagna resor syns som "fel land" under rättade id:n och som "platsfilter" i sökhistoriken. Fler länder känns igen på andra språk (Grekland, Kroatien, Schweiz, Kap Verde m.fl.).
- **1.18.0** – Svaren på exempelfrågorna sparas: första klicket på en exempelknapp frågar AI:n, därefter visas det sparade svaret direkt och utan kostnad. Svaret görs om när katalogen eller inställningarna ändras och minst en gång per dygn. Sökhistoriken visar sådana sökningar med kostnad 0 och "sparat" i tolkningen.
- **1.17.0** – Vinresor läggs inte först när kunden inte nämner vin eller mat (ny regel i instruktionerna). Förfiltret känner igen fler öar och regioner (Menorca, Mallorca, Ibiza, Kanarieöarna, Korfu, Dalmatien, Wachau, Mosel m.fl., även på andra språk) och kopplar dem till rätt land. Samma klick loggas bara en gång per sökning, och en exempelfråga som körs om utan ändring räknas fortfarande som exempelknapp.
- **1.16.0** – Inbyggda texter och exempelfrågor på isländska. Tidigare visades engelska på isländska sidor.
- **1.15.0** – Fliken Inställningar har underflikar: **Allmänt** och en flik per språk. Där ändras exempelfrågorna och alla texter i sökrutan och resultaten (knapp, platshållare, rubriker, fel m.m.); tomt fält = inbyggd text. På engelska heter resorna nu "tours" i stället för "trips" (knapp, sökrutans text, laddning och inga träffar).
- **1.14.0** – Flikarna på adminsidan AI-sök är nu **Sökningar** (först), **Inställningar** och **Jämför upplägg**. Jämförelsen har flyttat från en egen menyrad till fliken; den gamla adressen skickas vidare. Jämförelsens kostnad använder växelkursen från inställningarna.
- **1.13.0** – Adminsidan AI-sök har två flikar: **Inställningar** (status, inställningar och Spara) och **Sökningar** (export, senaste sökningarna med kostnad och förhandsgranskning av katalogen). Innehåller också 1.12.0: sökhistoriken visar vad varje sökning kostade (kolumnen Kostnad) och summan, med växelkursen som inställning.
- **1.12.0** – Sökhistoriken visar vad varje sökning kostade (kolumnen **Kostnad**) och summan för de visade sökningarna. Kostnaden räknas ut vid sökningen från Anthropics svar, med modellens listpris och cachade tokens, och sparas med sökningen. Äldre sökningar uppskattas ("ca"). Växelkursen ställs in under Sökhistorik (standard 10 kr per dollar). Exporten har fältet `kostnad_usd`.
- **1.11.0** – Ny adminsida **Cykla&Vandra → AI-sök: jämför**: kör frågor med olika upplägg (hela/bantad katalog, förfilter, Sonnet/Haiku) med sajtens nyckel och extraregler, och visar förslag, tokens, svarstid och kostnad sida vid sida. Påverkar inte kunderna; anropen loggas som interna jämförelser.
- **1.10.0** – Lägre kostnad per sökning (av som standard, slås på i inställningarna): bantad katalog (faktarad + kort beskrivning, ca hälften så många tokens), förfiltrering på aktivitet, land/region och gravel, och val av prompt-cachning (av / 5 min / 1 timme). Loggen visar katalogens storlek och cachade tokens. Testverktyg i `tools/`.
- **1.9.0** – Taggar på översatta språk matchas nu via WPML-kopplingen till den svenska originaltaggen: nivå (`hike1–4`/`bike1–4`), land, aktivitet och guidad/självguidad känns igen även när taggen fått ett annat namn på språket (t.ex. `lett`, `syklus`, `veiledet`, finska landsnamn). Nya språk kräver därmed inga tillägg i ordlistan.
- **1.8.1** – Sökningar från inloggad personal (redaktörer och admin) markeras som interna: "(intern)" i admin och `intern` i exporten, så att analysen kan hoppa över egna tester.
- **1.8.0** – Sökresultatet sparas i fliken i 30 minuter, så att det finns kvar (med samma plats på sidan) när kunden går tillbaka från en resa. Klick på resor och destinationer registreras (vilken länk, del och plats i listan) och syns i admin och i exporten (`klick`).
- **1.7.2** – Uppdateringskollen frågar github.com först och GitHubs API bara som reserv och för releasetexten, så att gränsen på 60 API-anrop/timme på delade webbhotell inte stoppar uppdateringar. Fel visas bara när ingen version hittades. Rättat: när ingen version hittades frågades GitHub vid varje sidvisning i admin i stället för en gång i timmen.
- **1.7.1** – Sökningar som startas med en exempelknapp markeras i sökhistoriken (`exempelknapp` i exporten, "(exempelknapp)" i admin), så att analysen kan skilja dem från kundernas egna frågor.
- **1.7.0** – Export av sökhistoriken för analys: `GET /wp-json/cvai/v1/historik?fran=&till=&format=json|csv` med hemlig nyckel (visas och kan bytas i admin). E-post och telefonnummer maskeras, resornas namn följer med. Sökhistoriken rensas automatiskt efter 12 månader (inställbart). Varje sökning får ett anonymt besökar-id (kod av IP-adressen, byts varje månad; IP-adressen sparas inte), så att upprepade sökningar från samma besökare syns.
- **1.6.2** – Kartan (`[resekarta]`) döljs automatiskt när kunden söker och visas igen om sökningen misslyckas. Annat kan döljas med CSS-klassen `cvai-dolj` i Avada eller shortcode-attributet `dolj`.
- **1.6.1** – Destinationskortet har samma storlek och layout som resekorten, med en kort text från sidan. Rubrikerna "Bäst för er", "Kan också passa" och "Läs mer om destinationen" är H2 med temats rubrikstil.
- **1.6.0** – Destinationssidor i sökningen: undersidorna till Destinationer läses in, och när kunden nämner ett land eller en region visas den mest specifika destinationssidan längst ner ("Läs mer om destinationen"). Kan stängas av och sökvägen ändras i inställningarna.
- **1.5.0** – AI-sök flyttar till den gemensamma menyn **Cykla&Vandra → AI-sök** (samma som Bokningsformulär), med ett kort på översiktssidan. Den gamla adressen under Inställningar skickas vidare.
- **1.4.12** – Borttagen regel om att grupper på 4+ kan välja startdatum fritt på resor på egen hand (stämmer inte: de kan bokas från 1 person och vissa har fast avresedag). AI:n får inte lova valfritt startdatum som inte står i katalogen.
- **1.4.11** – Byte till Claude Sonnet 5.5 (följer extrareglerna bättre). Sajter som hade Haiku byts automatiskt en gång; ett eget val lämnas orört. Låg ansträngning för snabbare svar.
- **1.4.10** – Extrareglerna följs bättre: de ligger efter katalogen som obligatoriska, AI:n måste ange vilka regler som gäller innan den väljer, och resor i länder som reglerna utesluter tas bort av servern. Tillämpade regler syns i sökhistoriken.
- **1.4.9** – Ungern och Ecuador får landsetikett på resekorten (alla språk). Katalogen byggs om automatiskt efter en uppdatering av pluginen.
- **1.4.8** – Skydd mot förväxlade resor: AI:n anger även resans namn och servern rättar id:t om det inte stämmer (t.ex. Galapagos med en motivering om en vinresa). Rättelser syns i sökhistoriken.
- **1.4.7** – Resekatalogen sparas i 24 timmar i stället för 12 (töms fortfarande direkt när något sparas).
- **1.4.6** – Luft mellan tolkningstaggarna och svarstexten (gick förlorad i Avada).
- **1.4.5** – Egen ikon för pluginen (syns bland uppdateringarna).
- **1.4.4** – Test av automatisk uppdatering från GitHub. Inga ändringar i funktionen.
- **1.4.3** – Säkrare uppdateringskoll: reserv om GitHubs API inte svarar och fungerar även om wordpress.org inte svarar. "Sök efter uppdatering" visar resultatet och eventuellt fel.
- **1.4.2** – Första versionen som släpps automatiskt via Run workflow. Inga ändringar i funktionen.
- **1.4.1** – Exempelfrågorna i två kolumner (en på mobil) och döljs när man sökt. Tydligare laddning med snurra och förloppsstapel.
- **1.4.0** – Automatiska uppdateringar från GitHub-releaser. Länken "Sök efter uppdatering" i tilläggslistan.
- **1.3.0** – Exempelfrågor per språk: egna fält i inställningarna och inbyggda exempel på alla åtta språken.
- **1.2.1** – Skydd mot krasch om pluginen är installerad två gånger.
- **1.2.0** – Färginställningar, hörnradie, bilder av/på, max antal träffar och alternativ. Texten i sökrutan får rätt färg i Avada.
- **1.1.0** – WPML-stöd: en katalog per språk och texter på åtta språk.
- **1.0.1** – Strukturerat svar via verktygsanrop (rättar "oväntat svar"). Rubrik och ingress borttagna ur pluginen.
- **1.0.0** – Första versionen.
