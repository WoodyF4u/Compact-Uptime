# Compact Uptime

Uitbreiding **Uptime** voor [Mijn Websites Monitor](https://github.com/JVNL/joomlanl-monitor).

Met deze uitbreiding houdt de monitor bij of je sites bereikbaar zijn. Elke 5 minuten vraagt hij de homepage van elke site op zoals een bezoeker dat doet. Je ziet per site of hij nu online is, de responstijd, hoe lang hij al gemeten wordt, de uptime over die periode en het aantal storingen. Bij een storing krijg je een e-mail, en ook weer als de site online is.

## Wat zit hierin

| Onderdeel | Wat het is |
|---|---|
| `uitbreidingen/uptime/` | De uitbreiding voor de monitor. Een zelfstandig PHP-programma, net als de monitor zelf; geen Joomla-extensie. Er hoeft niets op de sites te worden geïnstalleerd. |
| `uitbreiding.json` | De nieuwste versie van de uitbreiding, waarmee de monitor ziet of hij zichzelf kan bijwerken. |
| `.github/` | Een GitHub Action die bij elke nieuwe release vanzelf het pakket maakt en `uitbreiding.json` bijwerkt. |

## Wat het kan

- Elke 5 minuten een controle van alle sites, hooguit 8 tegelijk, met controle van het beveiligingscertificaat.
- Uitkomsten: online, traag, storing, of geblokkeerd (een firewall of beveiligingsdienst houdt de monitor tegen; dat telt niet als storing).
- Geen vals alarm door een enkele hapering: een mislukte meting wordt na 20 seconden herhaald, en je kiest of een storing na 1, 2 of 3 mislukte controles op rij wordt gemeld.
- Geen vals alarm als de monitor zelf geen internet heeft: dan tellen de metingen als onbekend.
- Eén e-mail per controle bij nieuwe storingen en bij herstel (met de duur), naar het adres dat in de monitor is ingesteld. Voor websites van anderen alleen als je dat aanzet.
- Per site: de controle aan of uit, en een trefwoord dat op de homepage moet staan (zo valt ook een foutpagina met code 200 op).
- Per site een grafiek van de responstijd over de laatste 24 uur, week, maand of jaar, een balk met de laatste 90 dagen en alle storingen.
- Sorteren op status en storingen, zodat sites met problemen bovenaan staan.
- In de kolom Website op de monitorpagina een extra regel met de stand van nu en de uptime over de opnameperiode.
- Een vergelijking van de twee manieren waarop de monitor zich kan voorstellen (eigen naam of als browser), op alle sites tegelijk.

## Wat je nodig hebt

- Een werkende installatie van [Mijn Websites Monitor](https://github.com/JVNL/joomlanl-monitor) in een versie met de knop **Uptime** en de extra regel in de kolom Website (de aanpassing in `index.php`, zie `uitbreidingen/uptime/LEES_DIT.md`).
- Een cronjob die elke 5 minuten draait.

## Installeren

1. Download `uitbreiding-uptime.zip` bij de nieuwste [release](https://github.com/WoodyF4u/Compact-Uptime/releases).
2. Pak de zip uit in de hoofdmap van de monitor (waar ook `index.php` staat), zodat de map `uitbreidingen/uptime` ontstaat.
3. Open de monitor: rechts in de samenvattingsbalk staat nu de knop **⏰ Uptime**.
4. Stel een cronjob in die elke 5 minuten (`*/5 * * * *`) dit draait, met de geheime cron-code van de monitor (Configuratie):

   ```
   php /pad/naar/monitor/uitbreidingen/uptime/cron_uptime.php --cron_code=JOUWCODE
   ```

   Het juiste pad staat op de pagina Uptime onder **⚙️ Instellingen**.

Verdere uitleg staat in de uitbreiding zelf: elk vraagtekentje op de pagina verwijst naar de helppagina.

## Bijwerken

Naast de titel op de pagina Uptime staat de versie. Is er een nieuwere, dan wordt dat een knop **⬆️ Nieuwe versie … beschikbaar**. Na een klik en akkoord werkt de monitor de uitbreiding meteen zelf bij: hij downloadt de nieuwe versie van GitHub, controleert de controlesom, bewaart de huidige versie als `uitbreidingen/uptime-vorige-versie.zip` en zet de nieuwe bestanden neer. Instellingen, metingen en storingen blijven bewaard.

Daarvoor moet de monitor zijn eigen bestanden mogen wijzigen en moet PHP de uitbreiding `zip` hebben; meestal is dat zo. Lukt het niet, dan zegt de melding waarom. Download dan `uitbreiding-uptime.zip` bij de nieuwste release en pak hem uit in de hoofdmap van de monitor.

## Licentie

GNU General Public License versie 2 of later; zie [LICENSE](LICENSE).

(C) 2026 CompactWeb
