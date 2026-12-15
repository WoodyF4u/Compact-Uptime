# Uitbreiding "Uptime"

Houdt bij of de sites bereikbaar zijn: elke 5 minuten een controle zoals een bezoeker de homepage opvraagt, met storingen, e-mails bij een storing en bij herstel, percentages over 24 uur, 7 dagen, 30 dagen en een jaar, en een extra regel in de kolom Website van de monitorpagina.

Dit is een **uitbreiding**: hij staat los van de monitor in de map `uitbreidingen/uptime` en gebruikt alleen de inlogsessie, database, instellingen en opmaak van de monitor. Staat de map er niet, dan merkt de monitor daar niets van. De uitbreiding wordt apart van de monitor bijgehouden, in een eigen repository.

## Bestanden (alles in `uitbreidingen/uptime/`)

- `basis.php`: laadt de monitor (vaste paden naar de hoofdmap) en past de favicon-paden aan
- `uptime.php`: de pagina (overzicht, storingen, details per site, instellingen)
- `uptime_actie.php`: de acties van de pagina (JSON)
- `uptime_functies.php`: de gedeelde functies, inclusief de eigen databasetabellen (`uptime_metingen`, `uptime_dagtotalen`, `uptime_storingen`, `uptime_sites`) en instellingen die met `uptime_` beginnen
- `kolom_website.php`: de extra regel in de kolom Website van de monitorpagina
- `cron_uptime.php`: de cronjob (elke 5 minuten)
- `mail_versturen.php`: verstuurt de openstaande e-mails via de website; de cronjob roept dit aan als hij via de commandoregel draait
- `help.php`: de uitleg; de vraagtekentjes op de pagina verwijzen hierheen
- `uitbreiding_versie.php`: het versienummer van de uitbreiding zelf
- `zelf_bijwerken_functies.php`: de uitbreiding zichzelf laten bijwerken vanaf GitHub (de knop rechtsboven)

## Raakvlakken met de monitor zelf

Alleen in `index.php`, en alleen als de uitbreiding er staat:

1. De knop in de samenvattingsbalk, direct na de knop van de uitbreiding Updates:

   ```php
   <?php if (is_file(__DIR__ . '/uitbreidingen/uptime/uptime.php')): ?>
       <a class="knop" href="uitbreidingen/uptime/uptime.php?categorie=<?php echo urlencode($categorie); ?>"><span class="icoon-glyph">⏰</span> Uptime</a>
   <?php endif; ?>
   ```

2. Vóór de lus die de tabelrijen toont: één keer de uptime-regels voor alle sites ophalen. Gaat er in de uitbreiding iets mis, dan blijft de kolom zoals zonder uitbreiding:

   ```php
   $uptimeKolom = [];
   if (is_file(__DIR__ . '/uitbreidingen/uptime/kolom_website.php')) {
       try {
           require_once __DIR__ . '/uitbreidingen/uptime/kolom_website.php';
           if (function_exists('uptimeKolomWebsite')) {
               $uptimeKolom = uptimeKolomWebsite($pdo);
           }
       } catch (Throwable $e) {
           $uptimeKolom = [];
       }
   }
   ```

3. In de cel van de kolom Website, achter de bestaande status:

   ```php
   <?php echo $websiteStatus; ?><?php echo $uptimeKolom[(int) ($site['id'] ?? 0)] ?? ''; ?>
   ```

Verder niets: de monitor zelf heeft geen uitzonderingen voor de uitbreiding, en de uitbreiding wijzigt geen tabellen van de monitor.

## Hoe een controle werkt

Zie de kop van `uptime_functies.php`. Kort: alle sites met de controle aan worden opgevraagd (hooguit 8 tegelijk, met certificaatcontrole); wat mislukt wordt na 20 seconden herhaald; faalt meer dan de helft tegelijk, dan controleert de monitor eerst zijn eigen internetverbinding (lukt die niet, dan tellen de metingen als "onbekend"); een controlepagina van een firewall of beveiligingsdienst telt als "geblokkeerd", niet als storing. Er lopen nooit twee controles tegelijk (een databasevergrendeling per monitordatabase).

## Nieuwe versie van de uitbreiding uitbrengen

De uitbreiding heeft een eigen versienummer (los van de monitor). De pagina Uptime kijkt in

```
https://raw.githubusercontent.com/WoodyF4u/Compact-Uptime/main/uitbreiding.json
```

of er een nieuwere versie is, en kan zich dan met één klik bijwerken. Bij een nieuwe versie:

1. Versie ophogen in `uitbreiding_versie.php`, en dat bestand ook echt in de repository zetten (controleer na het uploaden dat de versie in de repository klopt).
2. Vanuit de hoofdmap van de repository inpakken: `zip -r uitbreiding-uptime.zip uitbreidingen` (de zip mag alleen de map `uitbreidingen/uptime` bevatten).
3. Een release maken met als naam en tag `uptime-vX.Y.Z` (dus met het nieuwe versienummer, bijv. `uptime-v1.0.2`), met `uitbreiding-uptime.zip` erbij.
4. In `uitbreiding.json` de versie, de datum, de downloadlink, de `sha256` van de zip en de wijzigingen (een paar korte regels) bijwerken. Pas daarna zien de monitors de nieuwe versie (na hooguit 6 uur, of meteen na een klik op de versie).

De sha256 bereken je bijvoorbeeld met `sha256sum uitbreiding-uptime.zip` (Linux/macOS) of `Get-FileHash uitbreiding-uptime.zip` (PowerShell).

Wijzigt het databaseschema, verhoog dan ook `UPTIME_SCHEMA_VERSIE` in `uptime_functies.php` en breid `zorgUptimeTabellen()` uit; dat wordt bij het openen van de pagina en bij de cronjob vanzelf uitgevoerd.
