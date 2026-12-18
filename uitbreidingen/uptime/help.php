<?php
// help.php (uitbreiding "Uptime", map uitbreidingen/uptime)
//
// Uitleg bij de uitbreiding "Uptime". De vraagtekentjes op uptime.php
// verwijzen naar de ankers in deze pagina (hulpIcoon() maakt relatieve
// links naar help.php, dus naar deze pagina in dezelfde map).
require_once __DIR__ . '/basis.php';
require_once MONITOR_MAP . '/sessie_start.php';
if (!isset($_SESSION['ingelogd'])) {
    header("Location: " . MONITOR_URL . "login.php");
    exit;
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
require_once MONITOR_MAP . '/config.php';
require_once MONITOR_MAP . '/instellingen_functies.php';
require_once __DIR__ . '/uptime_functies.php';
?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<script>
// Voorkeur voor licht/donker zo vroeg mogelijk toepassen (vóór de rest van
// de pagina rendert), zodat er geen flits van het verkeerde thema is.
(function () {
    var voorkeur = localStorage.getItem('thema_voorkeur');
    if (voorkeur === 'licht' || voorkeur === 'donker') {
        document.documentElement.setAttribute('data-thema', voorkeur);
    }
})();
</script>
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php echo uptimeFaviconTags($pdo); ?>
<title>Help - Uptime</title>
<style>

body {
    font-family: Arial, sans-serif;
    margin: 20px;
    font-size: 15px;
    line-height: 1.6;
}

.help-inhoud {
    max-width: 900px;
}

header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 5px;
}

h1 {
    margin: 0 0 5px 0;
}

.subtitel {
    color: #555;
    margin-bottom: 20px;
}

.hoofdstuk-knoppen {
    display: flex;
    gap: 8px;
    justify-content: flex-end;
    margin-bottom: 10px;
}
.knop.knop-licht {
    background: transparent;
    color: var(--thema-link);
    border: 1px solid var(--thema-rand);
    padding: 5px 10px;
    font-size: 13px;
    cursor: pointer;
}
.knop.knop-licht:hover {
    background: var(--thema-zebra);
}
details.hoofdstuk {
    border: 1px solid var(--thema-rand);
    border-radius: 6px;
    margin-bottom: 8px;
    overflow: hidden;
}
details.hoofdstuk > summary {
    list-style: none;
    cursor: pointer;
    /* Vast blauw (gelijk aan de kopkleur in donkere weergave), ook in lichte
       weergave - daar is de algemene kopkleur zwart. */
    background: #2c5f8a;
    color: #fff;
    padding: 10px 14px 10px 36px;
    position: relative;
    user-select: none;
}
details.hoofdstuk > summary::-webkit-details-marker {
    display: none;
}
details.hoofdstuk > summary::before {
    content: "\25B8";
    position: absolute;
    left: 14px;
    top: 50%;
    transform: translateY(-50%);
    transition: transform 0.15s;
}
details.hoofdstuk[open] > summary::before {
    transform: translateY(-50%) rotate(90deg);
}
details.hoofdstuk > summary:hover {
    filter: brightness(1.1);
}
details.hoofdstuk > summary h2 {
    display: inline;
    font-size: 17px;
    margin: 0;
    padding: 0;
    background: none;
    color: inherit;
}
.hoofdstuk-inhoud {
    padding: 4px 18px 16px 18px;
}
ol.stappenlijst {
    margin: 8px 0;
    padding-left: 24px;
}
ol.stappenlijst li {
    margin-bottom: 3px;
}
h3 {
    font-size: 16px;
    margin: 18px 0 6px 0;
    color: var(--thema-link);
}

code {
    background: #eef1f4;
    padding: 1px 6px;
    border-radius: 3px;
    font-size: 14px;
}

.stap {
    margin-bottom: 10px;
    padding: 10px 14px;
    background: #f9f9f9;
    border-left: 3px solid #1f6fa8;
}

.tip {
    padding: 10px 14px;
    background: #eef6fb;
    border: 1px solid #cfe4f0;
    border-radius: 6px;
    margin-top: 10px;
}

.waarschuwing {
    padding: 10px 14px;
    background: #fff3cd;
    border: 1px solid #ffe69c;
    border-radius: 6px;
    margin-top: 10px;
    color: #664d03;
}

table {
    border-collapse: collapse;
    width: 100%;
    margin: 10px 0;
}

th, td {
    border: 1px solid var(--thema-rand);
    padding: 6px 8px;
    font-size: 14px;
    text-align: left;
    vertical-align: top;
}

th {
    background: var(--thema-zebra);
}

.badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 12px;
    font-weight: bold;
    color: white;
}

.badge-rood   { background: #c0392b; }
.badge-groen  { background: #2e8b3d; }
.badge-grijs  { background: #888; }
.badge-oranje { background: #e67e22; }

.knop {
    display: inline-block;
    padding: 8px 14px;
    background: #333;
    color: white;
    text-decoration: none;
    border-radius: 4px;
    font-size: 14px;
}

.knop:hover {
    background: #555;
}

</style>
<?php include MONITOR_MAP . '/responsive_stijlen.php'; ?>
</head>
<body>

<header>
    <div>
        <h1>❓ Help: Uptime</h1>
        <div class="subtitel">Bijhouden of de sites bereikbaar zijn (uitbreiding van de monitor).</div>
    </div>
    <div style="display: flex; gap: 8px;">
        <button type="button" class="knop" onclick="history.back()" style="padding: 8px 12px;" title="Eén stap terug">←</button>
        <a class="knop" href="uptime.php">Naar Uptime</a>
        <a class="knop" href="<?php echo MONITOR_URL; ?>index.php">Terug naar monitor</a>
    </div>
</header>

<div class="help-inhoud">

<div class="hoofdstuk-knoppen">
    <button type="button" class="knop knop-licht" onclick="zetAlleHoofdstukken(true)">Alles openklappen</button>
    <button type="button" class="knop knop-licht" onclick="zetAlleHoofdstukken(false)">Alles dichtklappen</button>
</div>

<details class="hoofdstuk" id="uptime" open>
    <summary><h2>Wat de uptime-controle doet</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>De monitor controleert elke 5 minuten of de sites bereikbaar zijn. Hij vraagt de homepage op zoals een bezoeker dat doet,
    en houdt bij of dat lukte, hoe lang het duurde en of er een storing was. Bij een storing kun je een e-mail krijgen, en
    ook weer als de site online is.</p>
    <p>Dit staat los van de gewone scan van de monitor. Die controleert eens per dag (of als je erom vraagt) de beveiliging,
    de versies en het certificaat, en zet in de kolom <strong>Website</strong> of de site op dat moment online was. De uptime-controle
    kijkt veel vaker, en laat daarom ook korte storingen zien.</p>
    <p>De knop <strong>⏰ Uptime</strong> staat rechts in de samenvattingsbalk op de monitorpagina, zodra deze uitbreiding in de map
    <code>uitbreidingen/uptime</code> staat. Op de pagina Uptime zie je:</p>
    <ul>
        <li><strong>📊 Overzicht</strong> - per site de stand van nu, de laatste responstijd, de opnameperiode, de status en het aantal
        storingen (zie <a href="#uptime-opname">Opnameperiode, status en storingen</a>). Klik op een site voor de details: een grafiek van
        de responstijd, een balk met de laatste 90 dagen en alle storingen van die site.</li>
        <li><strong>🔴 Storingen</strong> - alle storingen, de nieuwste bovenaan, met begin, einde, duur en oorzaak.</li>
    </ul>
    <p>De controle loopt vanzelf via een cronjob (zie <a href="#uptime-cron">De cronjob</a>); je hoeft er op deze pagina niets
    voor te doen. Bovenaan staat wanneer de laatste controle was en wat die opleverde.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-meten">
    <summary><h2>Wat er gemeten wordt</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Bij elke controle vraagt de monitor de homepage van elke site op, met doorverwijzingen gevolgd (bijvoorbeeld van
    <code>http</code> naar <code>https</code>), en met controle van het beveiligingscertificaat. Hooguit 8 sites tegelijk, zodat
    sites op dezelfde server niet allemaal in dezelfde seconde een verzoek krijgen. Elke meting krijgt een van deze uitkomsten:</p>
    <table>
        <tr><th>Uitkomst</th><th>Betekenis</th><th>Telt als</th></tr>
        <tr><td>🟢 Online</td><td>De pagina kwam goed binnen.</td><td>bereikbaar</td></tr>
        <tr><td>🟡 Traag</td><td>De pagina kwam goed binnen, maar het duurde langer dan ingesteld (standaard 5 seconden).</td><td>bereikbaar</td></tr>
        <tr><td>🔴 Storing</td><td>Geen antwoord, een foutcode, een probleem met het certificaat, of het trefwoord stond niet op de pagina.</td><td>niet bereikbaar</td></tr>
        <tr><td>⚠️ Geblokkeerd</td><td>Een firewall of beveiligingsdienst hield de monitor tegen (zie <a href="#uptime-geblokkeerd">Geblokkeerd</a>).</td><td>telt niet mee</td></tr>
        <tr><td>⚪ Onbekend</td><td>De monitor kon zelf het internet niet op (zie hieronder).</td><td>telt niet mee</td></tr>
    </table>
    <p>Het <strong>uptime-percentage</strong> is het deel van de metingen waarbij de site bereikbaar was. Geblokkeerd en onbekend
    tellen niet mee: daarvan weet de monitor niet of de site voor bezoekers werkte. Het percentage wordt naar beneden afgerond, dus
    er staat nooit 100% als er een storing was. Groen is 99,9% of meer, geel 99% of meer, rood minder dan 99%.</p>
    <h3>Een probleem bij de monitor zelf</h3>
    <p>Mislukt bij meer dan de helft van de sites tegelijk de meting, dan kijkt de monitor eerst of hij zelf het internet op kan.
    Lukt dat niet, dan ligt het probleem bij de server van de monitor en niet bij de sites. Die metingen tellen dan als
    <em>onbekend</em>, zonder storingen en zonder e-mails.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-opname">
    <summary><h2>Opnameperiode, status en storingen</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>In het overzicht staan per site drie cijfers die bij elkaar horen:</p>
    <ul>
        <li><strong>Opnameperiode</strong> - hoe lang de site al gemeten wordt: sinds de eerste meting, of sinds de laatste
        <a href="#uptime-opnieuw">reset</a>. Het eerste etmaal in uren (<em>5 uur</em>), daarna in dagen (<em>12 dagen</em>).</li>
        <li><strong>Status</strong> - het uptime-percentage over die hele opnameperiode: welk deel van de metingen de site bereikbaar
        was. Ga erop staan om te zien over hoeveel metingen het gaat.</li>
        <li><strong>Storingen</strong> - het aantal storingen in die opnameperiode.</li>
    </ul>
    <p>Bij een pauze of stop loopt de opnameperiode door; de tijd zonder metingen telt alleen niet mee in de status.</p>
    <h3>Sorteren</h3>
    <p>Klik op de kolomkop <strong>Status</strong> om de sites met de laagste status bovenaan te zetten, of op <strong>Storingen</strong>
    voor de sites met de meeste storingen bovenaan. Nog een keer klikken draait de volgorde om; een pijltje in de kop laat zien waarop
    gesorteerd is (⇅ betekent: hierop kun je sorteren). Met <strong>Website</strong> sorteer je weer op naam. Sites die nog niet gemeten zijn, staan altijd onderaan. De
    monitor onthoudt je keuze in deze browser.</p>
    <h3>Het tabblad Storingen</h3>
    <p>Ook in de lijst met storingen (op het tabblad <em>Storingen</em> en op de pagina van een site) kun je op <strong>elke
    kolom</strong> sorteren door op de kop te klikken. Met de keuzelijst <strong>Website</strong> boven de lijst zet je alle
    storingen van één website bij elkaar; het getal achter de naam is het aantal storingen.</p>
    <h3>De grafiek op de pagina van een site</h3>
    <p>Boven de grafiek van de responstijd kies je de periode: <strong>laatste 24 uur</strong> (elke meting apart),
    <strong>laatste week</strong> (gemiddelde per uur), <strong>laatste maand</strong> (gemiddelde per 3 uur) of
    <strong>laatste jaar</strong> (gemiddelde per dag). Mislukte metingen staan als rode streepjes onderaan, geblokkeerde als gele.
    Ga met de muis op een punt of streepje staan voor de details.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-storingen">
    <summary><h2>Wanneer iets een storing is</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Een enkele mislukte meting kan toeval zijn: een seconde haperen van de server of het netwerk. Daarom:</p>
    <ul>
        <li>doet de monitor bij elke controle <strong>twee pogingen, met 20 seconden ertussen</strong>. Pas als ze allebei
        mislukken, telt de controle als mislukt;</li>
        <li>wordt bij <strong>"domeinnaam niet gevonden"</strong> eerst nagegaan of twee openbare DNS-diensten de naam wel kunnen
        vinden. De server van de monitor kan een naam soms even niet opzoeken (bijvoorbeeld door een trage naamserver), terwijl
        bezoekers de site gewoon bereiken. Vinden de openbare diensten het adres wel, dan vraagt de monitor de site rechtstreeks
        op dat adres op, en telt die uitkomst. Vinden ook zij de naam niet, dan is het een echte storing;</li>
        <li>wordt een storing standaard pas gemeld na <strong>2 mislukte controles op rij</strong>. Bij
        <a href="#uptime-instellingen">Instellingen</a> kun je dat op 1 zetten (sneller, maar ook bij een eenmalige hapering) of
        op 3 (minder meldingen, maar ongeveer 10 minuten later).</li>
    </ul>
    <p>Het begin van een storing is het moment van de eerste mislukte meting. De storing is voorbij bij de eerste meting
    waarbij de site weer bereikbaar is.</p>
    <h3 id="uptime-duur">De duur van een storing</h3>
    <p>De monitor meet elke 5 minuten, dus de echte duur van een storing is niet precies bekend. Daarom staat er:</p>
    <ul>
        <li><strong>kort (1 meting)</strong> - bij één controle antwoordde de site niet, bij de controle ervoor en erna wel. De
        storing duurde tussen enkele tientallen seconden en hooguit 10 minuten;</li>
        <li><strong>ca. 34 min (7 metingen)</strong> - de tijd van de eerste mislukte tot de eerste geslaagde meting, tot ongeveer
        5 minuten nauwkeurig, met het aantal mislukte metingen;</li>
        <li><strong>nog bezig</strong> - de storing loopt nog.</li>
    </ul>
    <h3>E-mails</h3>
    <p>Bij een nieuwe storing stuurt de monitor een e-mail naar het adres bij <em>Configuratie &gt; E-mail</em>, en (als dat aan
    staat) nog een als de site weer online is, met hoe lang de storing duurde. Gaan er bij één controle meer sites tegelijk mis,
    dan komen die samen in één e-mail. Tijdens een storing komen er geen herhaalde e-mails. Voor websites van anderen worden
    standaard geen e-mails verstuurd; dat kun je aanzetten. In de e-mail staat bij elke storing ook de
    <a href="#uptime-oorzaken">uitleg bij de oorzaak</a>.</p>
    <p>Draait de cronjob via PHP op de commandoregel, dan laat hij het versturen over aan de website, zodat de e-mail net zo
    verstuurd wordt als de testmail. Lukt het versturen niet, dan probeert de monitor het bij elke volgende controle opnieuw,
    zolang de storing duurt. Hoe je
    nagaat of de e-mails aankomen, staat bij <a href="#uptime-mail-controle">E-mails controleren</a>.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-oorzaken">
    <summary><h2>Oorzaken van een storing</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Bij elke storing staat de oorzaak: de foutcode die de site gaf, of wat er misging bij het opvragen. Ga in het tabblad
    <em>Storingen</em>, op de pagina van een site of in de kolom <em>Nu</em> met de muis op de oorzaak staan voor een pop-up met
    uitleg, en hoe vaak het geprobeerd is. Dezelfde uitleg staat hieronder bij elkaar.</p>
    <p><strong>Hoe vaak is het geprobeerd?</strong> Bij elke controle (elke 5 minuten) doet de monitor twee pogingen, met
    20 seconden ertussen; bij "geen antwoord" wacht hij elke keer 20 seconden op antwoord. Pas als beide pogingen mislukken, telt
    de controle als mislukt. Een storing wordt gemeld na het aantal mislukte controles op rij dat bij Instellingen staat
    (standaard 2).</p>
    <table>
        <tr><th style="width: 190px;">Oorzaak</th><th>Wat het betekent</th></tr>
        <?php
        $oorzaken = [
            [UPTIME_FOUT_DNS, 0], [UPTIME_FOUT_VERBINDING, 0], [UPTIME_FOUT_TIMEOUT, 0], [UPTIME_FOUT_CERTIFICAAT, 0],
            [UPTIME_FOUT_HTTP, 500], [UPTIME_FOUT_HTTP, 502], [UPTIME_FOUT_HTTP, 503], [UPTIME_FOUT_HTTP, 504],
            [UPTIME_FOUT_HTTP, 508], [UPTIME_FOUT_HTTP, 520], [UPTIME_FOUT_HTTP, 403], [UPTIME_FOUT_HTTP, 404],
            [UPTIME_FOUT_HTTP, 401], [UPTIME_FOUT_TREFWOORD, 0], [UPTIME_FOUT_OMLEIDINGEN, 0], [UPTIME_FOUT_BLOKKADE, 0],
        ];
        foreach ($oorzaken as [$soort, $code]):
            $naam = $soort === UPTIME_FOUT_HTTP ? ($code === 520 ? 'HTTP 520 tot 530' : 'HTTP ' . $code) : uptimeFoutTekst($soort, 0);
            $uitleg = preg_replace('/^HTTP \d+: /', '', uptimeFoutUitlegOorzaak($soort, $code));
        ?>
        <tr><td><strong><?php echo htmlspecialchars($naam, ENT_QUOTES, 'UTF-8'); ?></strong></td><td><?php echo htmlspecialchars($uitleg, ENT_QUOTES, 'UTF-8'); ?></td></tr>
        <?php endforeach; ?>
    </table>
    </div>
</details>

<details class="hoofdstuk" id="uptime-mail-controle">
    <summary><h2>E-mails controleren</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>In het tabblad <em>Storingen</em> laat de kolom <strong>E-mail</strong> per storing zien of er gemaild is:</p>
    <ul>
        <li><span class="groen">✓</span> <strong>begin</strong> / <strong>herstel</strong> - de e-mail bij het begin of bij het herstel
        is verstuurd;</li>
        <li><span class="geel">⏳</span> <strong>begin</strong> - de e-mail is nog niet gelukt; bij de volgende controle volgt een nieuwe
        poging;</li>
        <li><span class="rood">✗</span> - er is geen e-mail verstuurd;</li>
        <li><strong>uit</strong> - e-mails staan uit voor deze site (Instellingen).</li>
    </ul>
    <p>Bij <strong>⚙️ Instellingen</strong> staat hoe de laatste e-mail ging, met de reden als het mislukte. Met
    <strong>✉ Testmail versturen</strong> stuur je een korte e-mail naar het adres bij <em>Configuratie &gt; E-mail</em>.</p>
    <h3>Komt er geen e-mail?</h3>
    <ul>
        <li><strong>Lukt de testmail niet</strong>: controleer het e-mailadres bij Configuratie, en of de server e-mail mag
        versturen (de melding geeft de reden). Kijk ook in de map met ongewenste e-mail.</li>
        <li><strong>Lukt de testmail wel, maar komen e-mails bij een storing niet</strong>: die worden verstuurd tijdens de controle
        van de cronjob. Draait de cronjob via PHP op de commandoregel, dan gebruikt PHP daar soms andere instellingen: de server
        neemt de e-mail aan, maar hij komt niet aan. Daarom laat de cronjob het versturen dan over aan de website, zodat de e-mail
        precies zo verstuurd wordt als de testmail. Bij de laatste e-mail staat dan "via de website". Staat daar "door de cronjob
        via de commandoregel", dan kon de website niet bereikt worden; controleer dan bij <em>Configuratie</em> het pad naar de
        monitorsite, of gebruik voor de cronjob de opdracht met <code>wget</code> of <code>curl</code> (zie Instellingen).</li>
        <li><strong>Staat er "verstuurd" maar komt er niets binnen</strong>: kijk in de map met ongewenste e-mail, en eventueel in
        het e-mailoverzicht of de maillogboeken van het hostingpaneel.</li>
    </ul>
    </div>
</details>

<details class="hoofdstuk" id="uptime-geblokkeerd">
    <summary><h2>Geblokkeerd</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Sommige sites hebben een firewall of een beveiligingsdienst die verzoeken van servers tegenhoudt, of eerst een
    controlepagina toont ("bent u een mens?"). De monitor krijgt dan niet de site zelf te zien. Dat heet <strong>Geblokkeerd</strong>:
    het is geen storing (bezoekers kunnen de site meestal gewoon bekijken), maar de monitor kan de site zo ook niet controleren.</p>
    <p>De oplossing is de monitor op de uitzonderingslijst van die site te zetten: het IP-adres van de server waarop de monitor
    draait. In Admin Tools staat die lijst bij <em>Nooit deze IP-adressen blokkeren</em>. Bij een beveiligingsdienst of een firewall
    van de hostingpartij gaat dat in het beheer daarvan, of via de hostingpartij.</p>
    <div class="tip">Twijfel je of de naam waarmee de monitor zich meldt een rol speelt, gebruik dan de vergelijking bij
    <a href="#uptime-useragent">Hoe de monitor zich voorstelt</a>.</div>
    </div>
</details>

<details class="hoofdstuk" id="uptime-kolom">
    <summary><h2>De kolom Website op de monitorpagina</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Met deze uitbreiding staat in de kolom <strong>Website</strong> op de monitorpagina, onder <em>Online/Offline</em> van de
    dagelijkse controle, een extra regel:</p>
    <ul>
        <li><strong>● 99,98% · 5 d</strong> - het bolletje is de uitkomst van de laatste uptime-meting (groen, geel of rood), het
        percentage de status over de opnameperiode, met die periode erachter (<em>5 u</em> is 5 uur, <em>5 d</em> is 5 dagen). Ga er met
        de muis op staan voor de details, of klik voor de pagina van die site. In het eerste uur staat er <em>net begonnen</em>.</li>
        <li><strong>⚪ geen recente meting</strong> - er is al meer dan een kwartier niet gemeten. Meestal draait de cronjob dan niet
        (meer). Zo zie je nooit een groen bolletje dat eigenlijk verouderd is.</li>
        <li><strong>⏱️ nog geen meting</strong> - de site is nog niet gecontroleerd.</li>
    </ul>
    <p>Is de meting van een site gestopt, dan staat er niets extra's; bij een pauze staat er <em>gepauzeerd tot …</em>.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-actie">
    <summary><h2>De knoppen in de kolom Actie</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Elke site wordt standaard gemeten, ook sites die er later bij komen. Met de knoppen in de kolom <strong>Actie</strong> (en dezelfde
    knoppen op de pagina van een site) bedien je de meting per site, net als op een recorder. Er staan steeds alleen de knoppen die op
    dat moment iets doen. Ga met de muis op een knop staan voor een korte uitleg.</p>
    <table>
        <tr><th>Knop</th><th>Wat hij doet</th></tr>
        <tr><td><strong>▶ Start</strong></td><td>Zet de meting (weer) aan en meet de site meteen één keer, zodat je direct ziet hoe hij ervoor
        staat. Staat er alleen als de meting gepauzeerd of gestopt is.</td></tr>
        <tr><td><strong>❚❚ Pauze</strong></td><td>Meet de site tijdelijk niet: je kiest 1 uur, 4 uur, 24 uur of 3 dagen. Daarna gaat de meting
        vanzelf verder, dus je kunt niet vergeten hem weer aan te zetten. Handig bij onderhoud of een verhuizing. In de kolom <em>Nu</em>
        staat tot wanneer.</td></tr>
        <tr><td><strong>■ Stop</strong></td><td>Meet de site niet meer, tot je zelf weer op <strong>▶ Start</strong> drukt. Voor een site die
        je (voorlopig) niet wilt volgen, bijvoorbeeld een testsite of een site die bewust offline is.</td></tr>
        <tr><td><strong>↺ Reset</strong></td><td>Wist alle historie van de site, zie <a href="#uptime-opnieuw">Reset</a>.</td></tr>
    </table>
    <p>Bij <strong>pauze</strong> en <strong>stop</strong>:</p>
    <ul>
        <li>komen er geen e-mails over de site;</li>
        <li>wordt een storing die nog bezig is afgesloten (zonder e-mail "weer online");</li>
        <li>blijven alle metingen, percentages en storingen tot dan toe bewaard;</li>
        <li>wordt de regel in het overzicht grijs. Op de monitorpagina staat bij een pauze in de kolom Website "gepauzeerd tot …";
        bij een gestopte site staat daar niets extra's.</li>
    </ul>
    </div>
</details>

<details class="hoofdstuk" id="uptime-opnieuw">
    <summary><h2>Reset</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Soms wil je de cijfers van een site vanaf nul laten beginnen, bijvoorbeeld na een verhuizing naar een andere hostingpartij:
    de storing tijdens de verhuizing zegt niets over de nieuwe server. Daarvoor is de knop <strong>↺ Reset</strong>, in de
    kolom <em>Actie</em> van het overzicht en op de pagina van de site.</p>
    <p>Na een duidelijke waarschuwing worden van die site <strong>definitief</strong> gewist:</p>
    <ul>
        <li>alle losse metingen (en daarmee de grafiek van de responstijd);</li>
        <li>de dagtotalen, dus de status, de grafiek over een maand en een jaar, en de balk met de laatste 90 dagen;</li>
        <li>alle storingen, ook een storing die nog bezig is.</li>
    </ul>
    <p>De opnameperiode begint daarna opnieuw. Dit kan niet ongedaan worden gemaakt. Of de site gemeten, gepauzeerd of gestopt is, en het trefwoord, blijven zoals ze zijn.
    Bij de volgende meting begint de telling opnieuw, net als bij een site die pas is toegevoegd: de percentages tonen weer een
    streepje tot er gemeten is.</p>
    <div class="tip">Bij een verhuizing: druk vooraf op <strong>❚❚ Pauze</strong>, en na de verhuizing op <strong>↺ Reset</strong>
    en <strong>▶ Start</strong>. Dan krijg je tijdens de verhuizing geen storingsmails, en meten de cijfers daarna alleen de nieuwe server.</div>
    </div>
</details>

<details class="hoofdstuk" id="uptime-trefwoord">
    <summary><h2>Trefwoord</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Soms geeft een site wel een pagina terug met de code "in orde", terwijl er een foutmelding op staat in plaats van de site,
    of een lege pagina. Met een <strong>trefwoord</strong> vang je dat op: de meting telt dan alleen als bereikbaar als het trefwoord
    op de homepage staat. Kies een woord of korte zin die altijd op de homepage staat, bijvoorbeeld een stuk tekst uit de voettekst.
    Hoofd- en kleine letters maken niet uit.</p>
    <p>Je stelt het trefwoord in op de pagina van de site. In het overzicht staat dan een 🔎 achter de naam.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-instellingen">
    <summary><h2>Instellingen</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Via <strong>⚙️ Instellingen</strong> rechts op de pagina Uptime (naast <strong>❓ Help</strong>, dat naar deze uitleg gaat):</p>
    <ul>
        <li><strong>Hoe stelt de monitor zich voor?</strong> - zie <a href="#uptime-useragent">Hoe de monitor zich voorstelt</a>.</li>
        <li><strong>Traag</strong> - na hoeveel seconden een antwoord als traag telt (1 tot 30, standaard 5). Traag telt niet als storing.</li>
        <li><strong>Een storing melden na</strong> - 1, 2 of 3 mislukte controles op rij (zie <a href="#uptime-storingen">Wanneer iets een storing is</a>).</li>
        <li><strong>Losse metingen bewaren</strong> - zie <a href="#uptime-bewaren">Bewaren</a>.</li>
        <li><strong>E-mails</strong> - bij een storing, bij herstel, en of dat ook geldt voor websites van anderen.</li>
    </ul>
    </div>
</details>

<details class="hoofdstuk" id="uptime-useragent">
    <summary><h2>Hoe de monitor zich voorstelt</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Bij elk verzoek meldt de monitor met welk programma hij komt: de <em>user-agent</em>. Je kunt kiezen uit twee:</p>
    <ul>
        <li><strong>Eigen, herkenbare naam</strong> (aanbevolen) - de monitor zegt eerlijk dat hij een monitor is. Voordelen:
            <ul>
                <li>de controles zijn in de logboeken van de site (en van bijvoorbeeld Admin Tools) direct te herkennen;</li>
                <li>de bezoekersstatistieken op de server tellen ze als robot en niet als bezoeker. Met een controle elke 5 minuten
                scheelt dat zo'n 8.600 "bezoeken" per maand per site, wat bij een kleine site de echte bezoekers overschaduwt;</li>
                <li>sommige beveiligingsdiensten wantrouwen juist een verzoek dat zich als browser voordoet, maar technisch duidelijk
                geen browser is. Dat geldt nog sterker als de genoemde browserversie al jaren oud is.</li>
            </ul>
        </li>
        <li><strong>Als browser</strong> - dezelfde naam als de dagelijkse controle van de monitor. Dat kan helpen bij een site die
        alleen browsers toelaat.</li>
    </ul>
    <p>Met <strong>🧪 Beide vergelijken op alle sites</strong> vraagt de monitor elke site één keer op met beide namen en zet hij de
    uitkomsten naast elkaar. Er wordt niets opgeslagen. Is de uitkomst overal gelijk, dan kun je de eigen naam gebruiken. Verschilt
    hij bij een site, dan weet je precies waar je de monitor op de uitzonderingslijst moet zetten.</p>
    <p>Statistieken die in de pagina zelf met JavaScript worden bijgehouden, zien de controles hoe dan ook niet: de monitor voert geen JavaScript uit.</p>
    </div>
</details>

<details class="hoofdstuk" id="uptime-cron">
    <summary><h2>De cronjob</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>De controle elke 5 minuten loopt via een eigen cronjob, naast de gewone cronjob van de monitor. Gebruik dezelfde geheime
    cron-code als bij de gewone cronjob (zie <em>Configuratie</em> van de monitor). Bij voorkeur via PHP op de commandoregel:</p>
    <div class="stap"><code>php /pad/naar/monitor/uitbreidingen/uptime/cron_uptime.php --cron_code=JOUWCODE</code></div>
    <p>of, als dat bij je hostingpartij niet kan, via een URL:</p>
    <div class="stap"><code>https://adres-van-de-monitor/uitbreidingen/uptime/cron_uptime.php?cron_code=JOUWCODE</code></div>
    <p>Met als schema <code>*/5 * * * *</code> (elke 5 minuten). Op de pagina Uptime staan onder <strong>⚙️ Instellingen</strong> de
    opdrachten met het juiste pad, het adres van de monitor en de huidige cron-code al ingevuld, met een knop om ze te kopiëren.</p>
    <ul>
        <li>Een controle duurt meestal een paar seconden. Antwoordt een site niet goed, dan komt daar de herhaling na 20 seconden bij.</li>
        <li>Er lopen nooit twee controles tegelijk. Loopt er nog een, dan doet de volgende niets.</li>
        <li>Draait de cronjob niet, dan staat er een waarschuwing op de pagina Uptime en staat er in de kolom Website
        <em>geen recente meting</em>.</li>
        <li>Een keer per 5 minuten is ruim genoeg voor een betrouwbaar beeld: zo'n 8.600 metingen per site per maand. Vaker levert
        weinig extra op en geeft de sites meer verzoeken. Met 12 verzoeken per uur ziet een site de monitor als een rustige bezoeker,
        ruim onder de grens waarop beveiliging ingrijpt.</li>
    </ul>
    </div>
</details>

<details class="hoofdstuk" id="uptime-bewaren">
    <summary><h2>Bewaren</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Elke meting is een kleine rij in de database van de monitor. Bij een controle elke 5 minuten zijn dat 288 rijen per site per dag.
    Een indruk van de ruimte die dat inneemt:</p>
    <table>
        <tr><th>Aantal sites</th><th>Metingen per jaar</th><th>Ongeveer</th></tr>
        <tr><td>10</td><td>ruim 1 miljoen</td><td>55 - 75 MB</td></tr>
        <tr><td>30</td><td>ruim 3 miljoen</td><td>160 - 220 MB</td></tr>
        <tr><td>50</td><td>ruim 5 miljoen</td><td>265 - 370 MB</td></tr>
    </table>
    <p>Standaard blijven de losse metingen een jaar bewaard (in te stellen van 30 tot 730 dagen). Eens per dag ruimt de monitor
    oudere metingen op. Wat <strong>altijd</strong> bewaard blijft, ook na de bewaartermijn:</p>
    <ul>
        <li>de <strong>dagtotalen</strong>: per site per dag het aantal metingen, storingen en de gemiddelde responstijd. Daaruit komen
        de status over de hele opnameperiode en de grafiek over een jaar;</li>
        <li>alle <strong>storingen</strong> met begin, einde en oorzaak.</li>
    </ul>
    <p>Wordt een site uit de monitor verwijderd, dan ruimt de uitbreiding binnen een dag ook de uptime-gegevens van die site op.</p>
    <div class="tip">Let op de maximale grootte van de database bij je hostingpakket, en op de grootte van de back-ups van de monitor
    (bijvoorbeeld met Akeeba Backup): die worden evenveel groter.</div>
    </div>
</details>

<details class="hoofdstuk" id="uptime-zelf">
    <summary><h2>Deze uitbreiding bijwerken</h2></summary>
    <div class="hoofdstuk-inhoud">
    <p>Rechtsboven op de pagina Uptime staat de versie van de uitbreiding. De monitor kijkt hooguit eens per 6 uur of er een
    nieuwere versie is. Klik op de versie om dat meteen na te gaan. Is die er, dan wordt de versie een knop <strong>⬆️ Nieuwe versie … beschikbaar</strong>. Na een klik zie je
    wat er nieuw is, en na akkoord werkt de monitor de uitbreiding meteen bij:</p>
    <ul>
        <li>de nieuwe versie wordt gedownload en gecontroleerd op de controlesom die bij de release hoort;</li>
        <li>de huidige versie wordt eerst bewaard als <code>uitbreidingen/uptime-vorige-versie.zip</code>;</li>
        <li>daarna worden de nieuwe bestanden over de oude heen gezet. Instellingen, metingen en storingen staan in de database
        en blijven gewoon bestaan.</li>
    </ul>
    <p>Gaat er iets mis, dan is er niets veranderd, of zet je de vorige versie terug door
    <code>uptime-vorige-versie.zip</code> uit te pakken in de hoofdmap van de monitor. Mag de monitor op de server zijn eigen
    bestanden niet wijzigen, dan zegt de melding dat; pak dan de nieuwe <code>uitbreiding-uptime.zip</code> zelf uit en upload die
    via FTP.</p>
    <h3>Verwijderen</h3>
    <p>Haal de map <code>uitbreidingen/uptime</code> weg (en de cronjob). De knop en de extra regel in de kolom Website verdwijnen
    dan vanzelf. De tabellen in de database (die met <code>uptime_</code> beginnen) blijven staan; die kun je zo nodig zelf verwijderen.</p>
    </div>
</details>

</div>

<script>
// Hoofdstukken als uitklapbare blokken (accordion). Een link naar een anker
// (bijv. help.php#admin-tools, of een "?"-icoontje elders in de monitor)
// klapt het hoofdstuk waar dat anker in staat automatisch open en scrolt
// ernaartoe - ook als het anker een kopje binnen een hoofdstuk is.
function zetAlleHoofdstukken(open) {
    document.querySelectorAll('details.hoofdstuk').forEach(function (d) { d.open = open; });
}
function openAnker() {
    var id = decodeURIComponent(location.hash.replace(/^#/, ''));
    if (!id) {
        return;
    }
    var doel = document.getElementById(id);
    if (!doel) {
        return;
    }
    var hoofdstuk = doel.closest('details.hoofdstuk');
    if (hoofdstuk) {
        hoofdstuk.open = true;
    }
    doel.scrollIntoView({ block: 'start' });
}
window.addEventListener('hashchange', openAnker);
document.addEventListener('DOMContentLoaded', openAnker);
</script>

<?php include MONITOR_MAP . '/terug_naar_boven.php'; ?>
</body>
</html>
