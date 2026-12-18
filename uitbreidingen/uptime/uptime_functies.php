<?php
// uptime_functies.php
//
// Gedeelde functies van de uitbreiding "Uptime": de eigen databasetabellen,
// de controle van de sites, het bijhouden van storingen, de e-mails en de
// cijfers voor de pagina en voor de kolom Website op de monitorpagina.
//
// Hoe een controle werkt (zie uptimeVoerControleUit()):
//   1. Alle sites met de controle aan worden opgevraagd zoals een bezoeker
//      dat doet: een gewone GET van de homepage, met omleidingen gevolgd en
//      met controle van het certificaat. Hooguit 8 sites tegelijk, zodat
//      sites op dezelfde server niet allemaal in dezelfde seconde een
//      verzoek krijgen.
//   2. Een site die niet goed antwoordt, wordt na 20 seconden nog één keer
//      geprobeerd. Pas als dat ook mislukt, telt de meting als "storing".
//   3. Faalt meer dan de helft van de sites tegelijk, dan kijkt de monitor
//      eerst of hijzelf het internet wel op kan. Lukt dat niet, dan ligt
//      het aan de monitor en niet aan de sites: die metingen tellen dan als
//      "onbekend", zonder storingen of e-mails.
//   4. Wordt een site geweigerd door een firewall of beveiligingsdienst
//      (een controlepagina in plaats van de site), dan heet dat
//      "geblokkeerd": dat is geen storing, maar een teken dat de monitor op
//      die site op een uitzonderingslijst moet.
//
// Dit bestand laadt bewust niet basis.php: het wordt ook geladen door
// kolom_website.php, en die draait vanuit index.php van de monitor.

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Niet toegestaan.');
}

require_once dirname(__DIR__, 2) . '/instellingen_functies.php';
require_once __DIR__ . '/uitbreiding_versie.php';

// Schema van de eigen tabellen. Ophogen bij elke wijziging in zorgUptimeTabellen().
const UPTIME_SCHEMA_VERSIE = 4;

// De uitkomst van één meting.
const UPTIME_OK          = 1;
const UPTIME_TRAAG       = 2;
const UPTIME_STORING     = 3;
const UPTIME_GEBLOKKEERD = 4;
const UPTIME_ONBEKEND    = 5;

// Wat er misging (bij een storing of blokkade).
const UPTIME_FOUT_GEEN        = 0;
const UPTIME_FOUT_DNS         = 1;
const UPTIME_FOUT_VERBINDING  = 2;
const UPTIME_FOUT_TIMEOUT     = 3;
const UPTIME_FOUT_CERTIFICAAT = 4;
const UPTIME_FOUT_HTTP        = 5;
const UPTIME_FOUT_TREFWOORD   = 6;
const UPTIME_FOUT_BLOKKADE    = 7;
const UPTIME_FOUT_OMLEIDINGEN = 8;

// Hoeveel sites tegelijk, hoe lang wachten, en na hoeveel minuten zonder
// meting de kolom Website "geen recente meting" toont.
const UPTIME_TEGELIJK          = 8;
const UPTIME_TIMEOUT           = 20;
const UPTIME_HERHAAL_NA        = 20;
const UPTIME_VEROUDERD_MINUTEN = 15;

// De twee user-agents waaruit je kunt kiezen (zie help.php#uptime-useragent).
// "eigen": eerlijk en herkenbaar, zodat de controles in de logboeken van de
// site als monitor te herkennen zijn en de bezoekersstatistieken van de
// server ze als robot tellen. "browser": dezelfde als de dagelijkse
// controle van de monitor zelf.
const UPTIME_UA_EIGEN   = 'Mozilla/5.0 (compatible; Compact-UptimeBot/1.0; +https://github.com/WoodyF4u/Compact-Uptime)';
const UPTIME_UA_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

// Om na te gaan of de monitor zelf het internet op kan.
const UPTIME_REFERENTIE_URLS = ['https://www.joomla.org/', 'https://www.google.com/'];

// Twee onafhankelijke openbare DNS-diensten (DNS via HTTPS, JSON-antwoord),
// om "domeinnaam niet gevonden" na te gaan (zie uptimeDnsDubbelcheck()).
const UPTIME_DNS_DIENSTEN = [
    'https://dns.google/resolve?name=',
    'https://cloudflare-dns.com/dns-query?name=',
];

/**
 * Maakt de eigen tabellen aan of werkt ze bij. Gaat snel als het schema al
 * klopt (één instelling lezen), dus mag bij elk openen worden aangeroepen.
 */
function zorgUptimeTabellen(PDO $pdo): void
{
    $huidig = (int) haalInstelling($pdo, 'uptime_schema_versie', '0');
    if ($huidig >= UPTIME_SCHEMA_VERSIE) {
        return;
    }

    // Eén rij per meting. Compact gehouden (geen los id, getallen in plaats
    // van tekst): bij 33 sites en een meting per 5 minuten zijn dat zo'n
    // 3,5 miljoen rijen per jaar, ongeveer 175 tot 250 MB.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `uptime_metingen` (
            `site_id` int(11) NOT NULL,
            `tijdstip` datetime NOT NULL,
            `status` tinyint(3) unsigned NOT NULL,
            `http_code` smallint(5) unsigned NOT NULL DEFAULT 0,
            `responstijd_ms` mediumint(8) unsigned DEFAULT NULL,
            `fouttype` tinyint(3) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`site_id`, `tijdstip`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    // Per site per dag de tellingen, voor de percentages over langere
    // periodes. Blijft altijd bewaard (een paar duizend rijen per jaar).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `uptime_dagtotalen` (
            `site_id` int(11) NOT NULL,
            `datum` date NOT NULL,
            `metingen` smallint(5) unsigned NOT NULL DEFAULT 0,
            `ok` smallint(5) unsigned NOT NULL DEFAULT 0,
            `traag` smallint(5) unsigned NOT NULL DEFAULT 0,
            `storing` smallint(5) unsigned NOT NULL DEFAULT 0,
            `geblokkeerd` smallint(5) unsigned NOT NULL DEFAULT 0,
            `onbekend` smallint(5) unsigned NOT NULL DEFAULT 0,
            `som_ms` int(10) unsigned NOT NULL DEFAULT 0,
            `aantal_ms` smallint(5) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`site_id`, `datum`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    // Elke storing met begin en einde. Blijft altijd bewaard.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `uptime_storingen` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `site_id` int(11) NOT NULL,
            `begin` datetime NOT NULL,
            `einde` datetime DEFAULT NULL,
            `fouttype` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `http_code` smallint(5) unsigned NOT NULL DEFAULT 0,
            `oorzaak` varchar(255) NOT NULL DEFAULT '',
            `gemaild_begin` tinyint(1) NOT NULL DEFAULT 0,
            `gemaild_einde` tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `site_begin` (`site_id`, `begin`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    // Per site: of de controle aan staat, het trefwoord, en de laatste stand.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `uptime_sites` (
            `site_id` int(11) NOT NULL,
            `actief` tinyint(1) NOT NULL DEFAULT 1,
            `trefwoord` varchar(255) NOT NULL DEFAULT '',
            `status` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `status_sinds` datetime DEFAULT NULL,
            `laatste_meting` datetime DEFAULT NULL,
            `laatste_http` smallint(5) unsigned NOT NULL DEFAULT 0,
            `laatste_ms` mediumint(8) unsigned DEFAULT NULL,
            `laatste_fouttype` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `fout_teller` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `storing_sinds` datetime DEFAULT NULL,
            `open_storing_id` int(11) DEFAULT NULL,
            `eerste_meting` datetime DEFAULT NULL,
            `pauze_tot` datetime DEFAULT NULL,
            PRIMARY KEY (`site_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    // Schema 3: per site tot wanneer de meting gepauzeerd is (de knop ⏸).
    $kolommen = $pdo->query("SHOW COLUMNS FROM `uptime_sites`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('pauze_tot', $kolommen, true)) {
        $pdo->exec("ALTER TABLE `uptime_sites` ADD COLUMN `pauze_tot` datetime DEFAULT NULL");
    }

    // Schema 2: per site het moment van de eerste meting, zodat een
    // percentage pas verschijnt als de hele periode gemeten is. Bij een
    // bestaande installatie afgeleid uit de metingen en dagtotalen.
    $kolommen = $pdo->query("SHOW COLUMNS FROM `uptime_sites`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('eerste_meting', $kolommen, true)) {
        $pdo->exec("ALTER TABLE `uptime_sites` ADD COLUMN `eerste_meting` datetime DEFAULT NULL");
    }
    $leesMeting = $pdo->prepare("SELECT MIN(tijdstip) FROM uptime_metingen WHERE site_id = ?");
    $leesDag    = $pdo->prepare("SELECT MIN(datum) FROM uptime_dagtotalen WHERE site_id = ?");
    $schrijf    = $pdo->prepare("UPDATE uptime_sites SET eerste_meting = ? WHERE site_id = ?");
    foreach ($pdo->query("SELECT site_id FROM uptime_sites WHERE eerste_meting IS NULL")->fetchAll(PDO::FETCH_COLUMN) as $siteId) {
        $leesMeting->execute([(int) $siteId]);
        $leesDag->execute([(int) $siteId]);
        // De oudste losse meting is precies. Alleen als de dagtotalen verder
        // teruggaan (de losse metingen zijn dan al opgeruimd), geldt het
        // begin van de oudste dag.
        $meting = $leesMeting->fetchColumn() ?: null;
        $dag    = $leesDag->fetchColumn() ?: null;
        $eerste = $meting;
        if ($dag !== null && ($meting === null || $dag < substr($meting, 0, 10))) {
            $eerste = $dag . ' 00:00:00';
        }
        if ($eerste !== null) {
            $schrijf->execute([$eerste, (int) $siteId]);
        }
    }

    // Schema 4: eenmalig opruimen van "domeinnaam niet gevonden" van vóór de
    // DNS-dubbelcheck. Die meldingen waren vrijwel altijd een hapering bij
    // het opzoeken door de monitorserver zelf, niet een storing van de site.
    // De storingen verdwijnen uit de lijst; de bijbehorende metingen tellen
    // voortaan als "onbekend" (dus niet mee in de status), en de dagtotalen
    // van die dagen worden opnieuw berekend.
    if ($huidig >= 1 && $huidig < 4) {
        uptimeRuimOudeDnsStoringenOp($pdo);
    }

    slaInstellingOp($pdo, 'uptime_schema_versie', (string) UPTIME_SCHEMA_VERSIE);
}

/** Zie schema 4 in zorgUptimeTabellen(). */
function uptimeRuimOudeDnsStoringenOp(PDO $pdo): void
{
    // Een lopende DNS-storing loskoppelen van de site.
    $pdo->exec("
        UPDATE uptime_sites u JOIN uptime_storingen st ON st.id = u.open_storing_id
        SET u.open_storing_id = NULL, u.fout_teller = 0, u.storing_sinds = NULL
        WHERE st.fouttype = " . UPTIME_FOUT_DNS
    );
    $pdo->exec("DELETE FROM uptime_storingen WHERE fouttype = " . UPTIME_FOUT_DNS);

    // De metingen met een DNS-fout als onbekend markeren, per site (primaire
    // sleutel), en daarna de dagtotalen vanaf de eerste zo'n dag herberekenen.
    $zoek   = $pdo->prepare("SELECT MIN(tijdstip) FROM uptime_metingen WHERE site_id = ? AND status = " . UPTIME_STORING . " AND fouttype = " . UPTIME_FOUT_DNS);
    $wijzig = $pdo->prepare("UPDATE uptime_metingen SET status = " . UPTIME_ONBEKEND . ", fouttype = " . UPTIME_FOUT_GEEN . " WHERE site_id = ? AND status = " . UPTIME_STORING . " AND fouttype = " . UPTIME_FOUT_DNS);
    foreach ($pdo->query("SELECT site_id FROM uptime_sites")->fetchAll(PDO::FETCH_COLUMN) as $siteId) {
        $zoek->execute([(int) $siteId]);
        $eerste = $zoek->fetchColumn();
        if ($eerste) {
            $wijzig->execute([(int) $siteId]);
            uptimeWerkDagtotalenBij($pdo, [(int) $siteId], substr((string) $eerste, 0, 10));
        }
    }
}

/** De instellingen van de uitbreiding, met de standaardwaarden. */
function uptimeInstellingen(PDO $pdo): array
{
    $waarde = function (string $sleutel, string $standaard) use ($pdo): string {
        return (string) haalInstelling($pdo, $sleutel, $standaard);
    };

    return [
        'useragent'    => $waarde('uptime_useragent', 'eigen') === 'browser' ? 'browser' : 'eigen',
        'traag_sec'    => max(1, min(30, (int) $waarde('uptime_traag_sec', '5'))),
        'bewaar_dagen' => max(30, min(730, (int) $waarde('uptime_bewaar_dagen', '365'))),
        'drempel'      => max(1, min(3, (int) $waarde('uptime_drempel', '2'))),
        'mail'         => $waarde('uptime_mail', '1') === '1',
        'mail_herstel' => $waarde('uptime_mail_herstel', '1') === '1',
        'mail_anderen' => $waarde('uptime_mail_anderen', '0') === '1',
    ];
}

function uptimeUserAgent(string $keuze): string
{
    return $keuze === 'browser' ? UPTIME_UA_BROWSER : UPTIME_UA_EIGEN;
}

/** Korte tekst, icoon en kleurklasse per uitkomst. */
function uptimeStatusInfo(int $status): array
{
    switch ($status) {
        case UPTIME_OK:
            return ['tekst' => 'Online', 'icoon' => '🟢', 'klasse' => 'groen'];
        case UPTIME_TRAAG:
            return ['tekst' => 'Traag', 'icoon' => '🟡', 'klasse' => 'geel'];
        case UPTIME_STORING:
            return ['tekst' => 'Storing', 'icoon' => '🔴', 'klasse' => 'rood'];
        case UPTIME_GEBLOKKEERD:
            return ['tekst' => 'Geblokkeerd', 'icoon' => '⚠️', 'klasse' => 'geel'];
        case UPTIME_ONBEKEND:
            return ['tekst' => 'Onbekend', 'icoon' => '⚪', 'klasse' => 'klein'];
        default:
            return ['tekst' => 'Nog niet gemeten', 'icoon' => '⚪', 'klasse' => 'klein'];
    }
}

/** Leesbare oorzaak bij een storing of blokkade. */
function uptimeFoutTekst(int $fouttype, int $http = 0): string
{
    switch ($fouttype) {
        case UPTIME_FOUT_DNS:
            return 'Domeinnaam niet gevonden';
        case UPTIME_FOUT_VERBINDING:
            return 'Geen verbinding met de server';
        case UPTIME_FOUT_TIMEOUT:
            return 'Geen antwoord binnen ' . UPTIME_TIMEOUT . ' seconden';
        case UPTIME_FOUT_CERTIFICAAT:
            return 'Probleem met het beveiligingscertificaat';
        case UPTIME_FOUT_HTTP:
            return 'De site gaf een foutcode (HTTP ' . $http . ')';
        case UPTIME_FOUT_TREFWOORD:
            return 'Het trefwoord staat niet op de pagina';
        case UPTIME_FOUT_BLOKKADE:
            return 'Tegengehouden door een firewall of beveiligingsdienst' . ($http > 0 ? ' (HTTP ' . $http . ')' : '');
        case UPTIME_FOUT_OMLEIDINGEN:
            return 'Te veel doorverwijzingen';
        default:
            return '';
    }
}

/**
 * Uitleg in gewone taal bij de oorzaak van een storing of blokkade: wat de
 * foutcode betekent, wat er meestal achter zit, en waar je kunt kijken.
 * Wordt getoond als pop-up bij de oorzaak, en staat ook in de e-mail.
 */
function uptimeFoutUitleg(int $fouttype, int $http = 0, ?int $drempel = null): string
{
    $tekst = uptimeFoutUitlegOorzaak($fouttype, $http);
    if ($tekst === '' || $fouttype === UPTIME_FOUT_BLOKKADE) {
        return $tekst;
    }

    return $tekst . ' ' . uptimePogingenTekst($fouttype, $drempel);
}

/**
 * Hoe vaak de monitor het probeert voordat er een storing is: bij elke
 * controle twee pogingen, 20 seconden na elkaar, en een storing pas na het
 * ingestelde aantal mislukte controles op rij.
 */
function uptimePogingenTekst(int $fouttype, ?int $drempel = null): string
{
    $drempel = $drempel ?? 2;
    $tekst = 'Zo vaak is het geprobeerd: bij elke controle (elke 5 minuten) twee pogingen, met '
        . UPTIME_HERHAAL_NA . ' seconden ertussen'
        . ($fouttype === UPTIME_FOUT_TIMEOUT ? ', waarbij de monitor elke keer ' . UPTIME_TIMEOUT . ' seconden op antwoord wachtte' : '')
        . '. Pas als beide pogingen mislukken, telt de controle als mislukt';
    if ($fouttype === UPTIME_FOUT_DNS) {
        $tekst .= ', en bij deze oorzaak moeten ook twee openbare DNS-diensten de naam niet kunnen vinden';
    }

    return $tekst . '. Een storing wordt gemeld na ' . ($drempel === 1 ? '1 mislukte controle' : $drempel . ' mislukte controles op rij')
        . ' (instelling "Een storing melden na").';
}

/** De uitleg bij de oorzaak zelf (zonder de pogingen). */
function uptimeFoutUitlegOorzaak(int $fouttype, int $http = 0): string
{
    switch ($fouttype) {
        case UPTIME_FOUT_DNS:
            return 'De domeinnaam verwees nergens naartoe, ook niet volgens twee openbare DNS-diensten. Meestal is het domein '
                . 'verlopen, kloppen de DNS-instellingen niet (bijvoorbeeld kort na een verhuizing), of waren de naamservers van '
                . 'het domein onbereikbaar.';
        case UPTIME_FOUT_VERBINDING:
            return 'De server reageerde helemaal niet. Hij lag eruit of werd herstart, een firewall weigerde de verbinding, '
                . 'of het domein wijst naar een verkeerd IP-adres.';
        case UPTIME_FOUT_TIMEOUT:
            return 'De server nam de verbinding aan, maar maakte de pagina niet op tijd. Meestal door overbelasting, een trage '
                . 'database of een vastgelopen proces.';
        case UPTIME_FOUT_CERTIFICAAT:
            return 'Het beveiligingscertificaat is verlopen, hoort bij een andere domeinnaam, of is niet compleet geïnstalleerd. '
                . 'Bezoekers krijgen dan een waarschuwing in de browser. Vernieuw of herstel het certificaat in het hostingpaneel.';
        case UPTIME_FOUT_TREFWOORD:
            return 'De pagina kwam wel binnen, maar het ingestelde trefwoord stond er niet op. Waarschijnlijk was het een '
                . 'foutpagina, een lege pagina of een andere site.';
        case UPTIME_FOUT_OMLEIDINGEN:
            return 'De site bleef doorverwijzen (een lus). Vaak door tegenstrijdige regels voor http/https of met/zonder www, '
                . 'in .htaccess of in de instellingen van de site.';
        case UPTIME_FOUT_BLOKKADE:
            return 'Een firewall of beveiligingsdienst hield de monitor tegen en toonde een controlepagina in plaats van de site. '
                . 'Voor bezoekers werkt de site meestal gewoon. Zet het IP-adres van de monitorserver op de uitzonderingslijst, '
                . 'bijvoorbeeld in Admin Tools.';
        case UPTIME_FOUT_HTTP:
            break;
        default:
            return '';
    }

    switch ($http) {
        case 401:
            return 'HTTP 401: de site vraagt om een wachtwoord (bijvoorbeeld een beveiligde map). Bij zo\'n site kun je de '
                . 'meting beter stoppen.';
        case 403:
            return 'HTTP 403: de server weigert de pagina. Mogelijke oorzaken: verkeerde bestandsrechten, een regel in .htaccess, '
                . 'of een beveiliging die de monitor tegenhoudt (zet dan het IP-adres van de monitor op de uitzonderingslijst, '
                . 'bijvoorbeeld in Admin Tools).';
        case 404:
        case 410:
            return 'HTTP ' . $http . ': de homepage bestaat niet op dit adres. Controleer de URL-submap van de site, of het domein '
                . 'naar de juiste map of server wijst (bijvoorbeeld na een verhuizing).';
        case 500:
            return 'HTTP 500: interne serverfout. De server kon de pagina niet maken, meestal door een fout in PHP: een kapotte of '
                . 'net bijgewerkte extensie, een fout in .htaccess, een te lage geheugenlimiet of een databaseprobleem. Het '
                . 'foutlogboek van de hosting vertelt meestal precies wat er misging.';
        case 501:
            return 'HTTP 501: de server ondersteunt dit soort verzoek niet. Dat wijst op een probleem in de configuratie van de '
                . 'webserver of een beveiligingsregel.';
        case 502:
            return 'HTTP 502: bad gateway. De webserver kreeg geen goed antwoord van het onderdeel dat PHP uitvoert, of van een '
                . 'tussenliggende server. Meestal kortdurend: PHP liep vast of werd herstart, of de server was overbelast. Komt '
                . 'het vaak terug, meld het dan bij de hostingpartij.';
        case 503:
            return 'HTTP 503: dienst tijdelijk niet beschikbaar. De server was overbelast of in onderhoud. Joomla geeft deze code '
                . 'ook als de site offline staat (Algemene instellingen), en sommige firewalls gebruiken hem bij het weigeren '
                . 'van verzoeken.';
        case 504:
            return 'HTTP 504: gateway time-out. Een tussenliggende server of PHP deed er te lang over. Vaak een trage database, '
                . 'een zware pagina of overbelasting.';
        case 507:
            return 'HTTP 507: onvoldoende opslagruimte op de server. Kijk in het hostingpaneel of de schijfruimte van het '
                . 'pakket vol is.';
        case 508:
            return 'HTTP 508: limiet van het hostingaccount bereikt. Officieel betekent 508 "lus gedetecteerd", maar op veel '
                . 'gedeelde hostingpakketten betekent het dat de site even te veel tegelijk deed: te veel gelijktijdige '
                . 'processen, CPU of geheugen. Vaak door veel bezoekers of bots tegelijk, een zware taak of een cronjob. '
                . 'Kortdurend is dat meestal onschuldig; komt het vaak voor, kijk dan in het hostingpaneel naar het gebruik '
                . 'van het account, of vraag de hostingpartij om meer ruimte.';
    }
    if ($http >= 520 && $http <= 530) {
        return 'HTTP ' . $http . ': een tussenliggende dienst (zoals een beveiligingsdienst of een netwerk voor snelle levering) '
            . 'kon geen goed antwoord krijgen van de eigen server van de site. Die server lag eruit, was te traag, of weigerde '
            . 'de verbinding.';
    }
    if ($http >= 500) {
        return 'HTTP ' . $http . ': een fout op de server zelf. Het foutlogboek van de hosting vertelt meestal meer.';
    }
    if ($http >= 400) {
        return 'HTTP ' . $http . ': de site weigerde het verzoek.';
    }

    return 'De site gaf geen geldig antwoord.';
}

/**
 * Alle sites die nu gemeten worden (of, met $ookUit, ook de gepauzeerde en
 * gestopte), met de uptime-gegevens erbij. Een pauze die voorbij is, telt
 * weer als meten.
 */
function uptimeHaalSites(PDO $pdo, ?string $categorie = null, bool $ookUit = false): array
{
    $sql = "SELECT s.id, s.domein, s.url_subpad, s.categorie,
                   COALESCE(u.actief, 1) AS uptime_actief, COALESCE(u.trefwoord, '') AS trefwoord,
                   u.status, u.status_sinds, u.laatste_meting, u.laatste_http, u.laatste_ms, u.laatste_fouttype,
                   u.fout_teller, u.storing_sinds, u.open_storing_id, u.eerste_meting, u.pauze_tot
            FROM sites s
            LEFT JOIN uptime_sites u ON u.site_id = s.id";
    $voorwaarden = [];
    $param = [];
    if ($categorie !== null) {
        $voorwaarden[] = 's.categorie = ?';
        $param[] = $categorie;
    }
    if (!$ookUit) {
        $voorwaarden[] = 'COALESCE(u.actief, 1) = 1';
        $voorwaarden[] = '(u.pauze_tot IS NULL OR u.pauze_tot <= ?)';
        $param[] = date('Y-m-d H:i:s');
    }
    if ($voorwaarden) {
        $sql .= ' WHERE ' . implode(' AND ', $voorwaarden);
    }
    $sql .= ' ORDER BY s.domein ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($param);

    $sites = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sites[(int) $s['id']] = $s;
    }

    return $sites;
}

/**
 * De stand van de meting van een site, zoals de knoppen in de kolom Actie
 * die zetten: 'meet' (▶), 'pauze' (⏸, tot pauze_tot; daarna vanzelf weer
 * 'meet') of 'stop' (⏹, tot je zelf weer op ▶ drukt).
 */
function uptimeSiteStand(array $site): string
{
    if ((int) ($site['uptime_actief'] ?? 1) !== 1) {
        return 'stop';
    }
    if (!empty($site['pauze_tot']) && strtotime($site['pauze_tot']) > time()) {
        return 'pauze';
    }

    return 'meet';
}

/** "tot 21:00" vandaag, of "tot 05-12 21:00" op een andere dag. */
function uptimePauzeTotTekst(string $pauzeTot): string
{
    $t = strtotime($pauzeTot);

    return 'tot ' . (date('Y-m-d', $t) === date('Y-m-d') ? date('H:i', $t) : date('d-m H:i', $t));
}

/** Vaste sleutel voor een curl-verzoek (een object sinds PHP 8, een resource daarvoor). */
function uptimeHandleSleutel($ch): string
{
    return is_object($ch) ? 'o' . spl_object_id($ch) : 'r' . (int) $ch;
}

/**
 * Vraagt een reeks adressen op, hooguit UPTIME_TEGELIJK tegelijk.
 * $verzoeken: sleutel => url. Geeft per sleutel: errno, http, ms, body, headers.
 */
function uptimeVraagOp(array $verzoeken, string $userAgent, array $vasteAdressen = []): array
{
    $resultaten = [];
    foreach (array_chunk($verzoeken, UPTIME_TEGELIJK, true) as $blok) {
        $multi   = curl_multi_init();
        $handles = [];
        $headers = [];
        foreach ($blok as $sleutel => $url) {
            $headers[$sleutel] = [];
            $ch = curl_init($url);
            $opties = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => UPTIME_TIMEOUT,
                // Een bezoeker krijgt bij een ongeldig certificaat een
                // waarschuwing; dat telt dus ook als storing.
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => $userAgent,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: nl-NL,nl;q=0.9,en;q=0.8',
                ],
                // Alleen de headers van het laatste antwoord bewaren (na omleidingen).
                CURLOPT_HEADERFUNCTION => function ($ch, $regel) use (&$headers, $sleutel) {
                    if (preg_match('#^HTTP/\S+\s+\d+#i', $regel)) {
                        $headers[$sleutel] = [];
                    } elseif (strpos($regel, ':') !== false) {
                        [$naam, $waarde] = explode(':', $regel, 2);
                        $headers[$sleutel][strtolower(trim($naam))] = trim($waarde);
                    }

                    return strlen($regel);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS')) {
                $opties[CURLOPT_PROTOCOLS]       = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                $opties[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (!empty($vasteAdressen[$sleutel])) {
                // Het adres van de server zelf meegeven (zie uptimeDnsDubbelcheck()).
                $opties[CURLOPT_RESOLVE] = $vasteAdressen[$sleutel];
            }
            curl_setopt_array($ch, $opties);
            curl_multi_add_handle($multi, $ch);
            $handles[$sleutel] = $ch;
        }

        // Let op: bij parallelle verzoeken geeft curl_errno() altijd 0. De
        // foutcode per verzoek komt alleen via curl_multi_info_read().
        $foutcodes = [];
        $actief = null;
        do {
            $status = curl_multi_exec($multi, $actief);
            while (($info = curl_multi_info_read($multi)) !== false) {
                if ($info['msg'] === CURLMSG_DONE) {
                    $foutcodes[uptimeHandleSleutel($info['handle'])] = (int) $info['result'];
                }
            }
            if ($actief) {
                curl_multi_select($multi, 1.0);
            }
        } while ($actief && $status === CURLM_OK);

        foreach ($handles as $sleutel => $ch) {
            $resultaten[$sleutel] = [
                'errno'   => $foutcodes[uptimeHandleSleutel($ch)] ?? curl_errno($ch),
                'http'    => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'ms'      => (int) round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
                'body'    => (string) curl_multi_getcontent($ch),
                'headers' => $headers[$sleutel],
            ];
            curl_multi_remove_handle($multi, $ch);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
        }
        curl_multi_close($multi);
    }

    return $resultaten;
}

/**
 * Lijkt het antwoord op een controlepagina van een firewall of
 * beveiligingsdienst (in plaats van de site zelf)? Herkend aan de
 * statuscode samen met kenmerkende headers of tekst op de pagina.
 */
function uptimeIsBlokkade(int $http, array $headers, string $body): bool
{
    if ($http === 429) {
        return true;
    }
    if (!in_array($http, [401, 403, 406, 503], true)) {
        return false;
    }
    if (isset($headers['cf-mitigated'])) {
        return true;
    }
    $begin = strtolower(substr($body, 0, 20000));
    foreach (['challenge-platform', 'cf-chl', 'just a moment', 'captcha', 'attention required', 'bot protection',
                 'bot-protection', 'imunify', 'access denied by', 'are you a robot', 'verify you are human'] as $kenmerk) {
        if (strpos($begin, $kenmerk) !== false) {
            return true;
        }
    }

    return false;
}

/** Bepaalt uit één antwoord de uitkomst van de meting. */
function uptimeBeoordeel(array $r, int $traagMs, string $trefwoord): array
{
    $uitkomst = function (int $status, int $fouttype) use ($r): array {
        return [
            'status'   => $status,
            'http'     => $r['http'],
            'ms'       => $r['errno'] === 0 ? min($r['ms'], 16000000) : null,
            'fouttype' => $fouttype,
        ];
    };

    if ($r['errno'] !== 0) {
        switch ($r['errno']) {
            case 6:   // host niet gevonden
                return $uitkomst(UPTIME_STORING, UPTIME_FOUT_DNS);
            case 28:  // tijd verstreken
                return $uitkomst(UPTIME_STORING, UPTIME_FOUT_TIMEOUT);
            case 35: case 51: case 53: case 54: case 58: case 59: case 60: case 77: case 80: case 83: case 90: case 91:
                return $uitkomst(UPTIME_STORING, UPTIME_FOUT_CERTIFICAAT);
            case 47:  // te veel omleidingen
                return $uitkomst(UPTIME_STORING, UPTIME_FOUT_OMLEIDINGEN);
            default:
                return $uitkomst(UPTIME_STORING, UPTIME_FOUT_VERBINDING);
        }
    }

    if (uptimeIsBlokkade($r['http'], $r['headers'], $r['body'])) {
        return $uitkomst(UPTIME_GEBLOKKEERD, UPTIME_FOUT_BLOKKADE);
    }

    if ($r['http'] < 200 || $r['http'] > 299) {
        return $uitkomst(UPTIME_STORING, UPTIME_FOUT_HTTP);
    }

    if ($trefwoord !== '' && mb_stripos($r['body'], $trefwoord) === false) {
        return $uitkomst(UPTIME_STORING, UPTIME_FOUT_TREFWOORD);
    }

    return $uitkomst($r['ms'] > $traagMs ? UPTIME_TRAAG : UPTIME_OK, UPTIME_FOUT_GEEN);
}

/** Meet een reeks sites en geeft per site-id de uitkomst. Zonder herhaling. */
function uptimeMeet(array $sites, string $userAgent, int $traagMs): array
{
    $verzoeken = [];
    foreach ($sites as $id => $site) {
        $verzoeken[$id] = bepaalSiteUrl($site);
    }
    $uitkomsten = [];
    foreach (uptimeVraagOp($verzoeken, $userAgent) as $id => $r) {
        $uitkomsten[$id] = uptimeBeoordeel($r, $traagMs, trim((string) ($sites[$id]['trefwoord'] ?? '')));
    }

    return $uitkomsten;
}

/**
 * Vraagt het IP-adres van een domeinnaam op bij de openbare DNS-diensten.
 * Geeft ['ip' => '1.2.3.4'] als het gevonden is, ['bestaat_niet' => true]
 * als de DNS-diensten zeggen dat de naam niet (goed) bestaat, of null als
 * geen enkele DNS-dienst bereikt kon worden.
 */
function uptimeOpenbareDns(string $naam): ?array
{
    $verzoeken = [];
    foreach (UPTIME_DNS_DIENSTEN as $i => $dienst) {
        foreach (['A', 'AAAA'] as $soort) {
            $verzoeken[$i . $soort] = $dienst . rawurlencode($naam) . '&type=' . $soort;
        }
    }
    $multi = curl_multi_init();
    $handles = [];
    foreach ($verzoeken as $sleutel => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['Accept: application/dns-json'],
            CURLOPT_USERAGENT      => UPTIME_UA_EIGEN,
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$sleutel] = $ch;
    }
    $actief = null;
    do {
        $status = curl_multi_exec($multi, $actief);
        if ($actief) {
            curl_multi_select($multi, 1.0);
        }
    } while ($actief && $status === CURLM_OK);

    $bereikt = false;
    $bestaatNiet = false;
    $ip = null;
    foreach ($handles as $sleutel => $ch) {
        $antwoord = json_decode((string) curl_multi_getcontent($ch), true);
        curl_multi_remove_handle($multi, $ch);
        if (!is_array($antwoord) || !isset($antwoord['Status'])) {
            continue;
        }
        $bereikt = true;
        if ((int) $antwoord['Status'] !== 0) {
            $bestaatNiet = true; // NXDOMAIN, SERVFAIL e.d.: ook openbaar geen antwoord
            continue;
        }
        foreach ($antwoord['Answer'] ?? [] as $record) {
            // Type 1 = A (IPv4), 28 = AAAA (IPv6); een CNAME (5) slaan we over.
            if (in_array((int) ($record['type'] ?? 0), [1, 28], true) && filter_var($record['data'] ?? '', FILTER_VALIDATE_IP)) {
                if ($ip === null || (int) $record['type'] === 1) {
                    $ip = $record['data'];
                }
                if ((int) $record['type'] === 1) {
                    break;
                }
            }
        }
    }
    curl_multi_close($multi);

    if ($ip !== null) {
        return ['ip' => $ip];
    }
    if ($bereikt && $bestaatNiet) {
        return ['bestaat_niet' => true];
    }

    return $bereikt ? ['bestaat_niet' => true] : null;
}

/**
 * Dubbelcheck bij "domeinnaam niet gevonden". De monitorserver kan een
 * domeinnaam soms even niet opzoeken (bijvoorbeeld door een trage
 * naamserver), terwijl bezoekers de site gewoon kunnen bereiken. Daarom:
 *  - het adres opvragen bij twee openbare DNS-diensten;
 *  - vinden die het, de site rechtstreeks op dat adres opvragen: dat is wat
 *    een bezoeker ziet, dus die uitkomst telt;
 *  - vinden ook die de naam niet, dan blijft het een echte storing;
 *  - zijn de DNS-diensten niet te bereiken, dan is de meting "onbekend".
 * $sites: alleen de sites met een DNS-fout. Geeft per site-id de nieuwe uitkomst.
 */
function uptimeDnsDubbelcheck(array $sites, string $userAgent, int $traagMs): array
{
    $uitkomsten  = [];
    $verzoeken   = [];
    $vasteAdressen = [];
    foreach ($sites as $id => $site) {
        $url  = bepaalSiteUrl($site);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $poort = (int) (parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443));
        $dns  = $host !== '' ? uptimeOpenbareDns($host) : null;
        if ($dns === null) {
            $uitkomsten[$id] = ['status' => UPTIME_ONBEKEND, 'http' => 0, 'ms' => null, 'fouttype' => UPTIME_FOUT_GEEN];
            continue;
        }
        if (empty($dns['ip'])) {
            continue; // ook openbaar niet te vinden: de DNS-fout blijft staan
        }
        // Ook de variant met/zonder www vastleggen, voor een doorverwijzing daarheen.
        $ander = strpos($host, 'www.') === 0 ? substr($host, 4) : 'www.' . $host;
        $adressen = [];
        $anderDns = uptimeOpenbareDns($ander);
        foreach ([[$host, $dns['ip']], [$ander, $anderDns['ip'] ?? null]] as [$naam, $ip]) {
            if ($ip === null) {
                continue;
            }
            $ipTekst = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
            foreach (array_unique([$poort, 80, 443]) as $p) {
                $adressen[] = $naam . ':' . $p . ':' . $ipTekst;
            }
        }
        $verzoeken[$id] = $url;
        $vasteAdressen[$id] = $adressen;
    }

    if ($verzoeken) {
        foreach (uptimeVraagOp($verzoeken, $userAgent, $vasteAdressen) as $id => $r) {
            $uitkomsten[$id] = uptimeBeoordeel($r, $traagMs, trim((string) ($sites[$id]['trefwoord'] ?? '')));
        }
    }

    return $uitkomsten;
}

/** Kan de monitor zelf het internet op? Eén geslaagd adres is genoeg. */
function uptimeMonitorHeeftInternet(string $userAgent): bool
{
    $verzoeken = [];
    foreach (UPTIME_REFERENTIE_URLS as $i => $url) {
        $verzoeken[$i] = $url;
    }
    foreach (uptimeVraagOp($verzoeken, $userAgent) as $r) {
        if ($r['errno'] === 0 && $r['http'] >= 200 && $r['http'] < 500) {
            return true;
        }
    }

    return false;
}

/** Naam voor de databasevergrendeling, uniek per monitordatabase. */
function uptimeSlotNaam(PDO $pdo): string
{
    return 'uptime_' . md5((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
}

/**
 * Eén volledige controle: meten, herhalen, storingen bijhouden, e-mailen,
 * dagtotalen bijwerken en (eens per dag) oude metingen opruimen.
 * Met $alleenSiteId alleen die ene site (de knop ▶ meet meteen één keer).
 */
function uptimeVoerControleUit(PDO $pdo, ?string $categorie = null, ?int $alleenSiteId = null): array
{
    zorgUptimeTabellen($pdo);

    // Nooit twee controles tegelijk (bijv. cronjob en knop).
    $slot = uptimeSlotNaam($pdo);
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$slot]);
    if ((int) $stmt->fetchColumn() !== 1) {
        return ['ok' => false, 'bericht' => 'Er loopt al een controle. Probeer het over een minuut opnieuw.'];
    }

    try {
        return uptimeVoerControleUitBinnenSlot($pdo, $categorie, $alleenSiteId);
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$slot]);
    }
}

function uptimeVoerControleUitBinnenSlot(PDO $pdo, ?string $categorie, ?int $alleenSiteId = null): array
{
    $inst      = uptimeInstellingen($pdo);
    $userAgent = uptimeUserAgent($inst['useragent']);
    $traagMs   = $inst['traag_sec'] * 1000;
    $sites     = uptimeHaalSites($pdo, $categorie);
    if ($alleenSiteId !== null) {
        $sites = array_intersect_key($sites, [$alleenSiteId => true]);
    }

    if (!$sites) {
        return ['ok' => true, 'bericht' => 'Er zijn geen sites om te controleren.', 'gemeten' => 0, 'storingen' => [], 'herstellingen' => []];
    }

    // 1. Meten.
    $uitkomsten = uptimeMeet($sites, $userAgent, $traagMs);

    // 2. Wat niet goed ging, na een korte pauze nog één keer.
    $opnieuw = array_filter($uitkomsten, function ($u) {
        return $u['status'] === UPTIME_STORING;
    });
    if ($opnieuw) {
        sleep(UPTIME_HERHAAL_NA);
        foreach (uptimeMeet(array_intersect_key($sites, $opnieuw), $userAgent, $traagMs) as $id => $u) {
            $uitkomsten[$id] = $u;
        }
    }

    // 2b. "Domeinnaam niet gevonden" nagaan bij openbare DNS-diensten: vaak
    //     ligt het aan het opzoeken door de monitorserver zelf, terwijl
    //     bezoekers de site gewoon bereiken.
    $dnsFout = array_filter($uitkomsten, function ($u) {
        return $u['status'] === UPTIME_STORING && $u['fouttype'] === UPTIME_FOUT_DNS;
    });
    if ($dnsFout) {
        foreach (uptimeDnsDubbelcheck(array_intersect_key($sites, $dnsFout), $userAgent, $traagMs) as $id => $u) {
            $uitkomsten[$id] = $u;
        }
    }

    // 3. Faalt meer dan de helft tegelijk: ligt het aan de monitor zelf?
    $tijd     = time();
    $tijdTekst = date('Y-m-d H:i:s', $tijd);
    $storingen = count(array_filter($uitkomsten, function ($u) {
        return $u['status'] === UPTIME_STORING;
    }));
    $monitorProbleem = false;
    if ($storingen >= 3 && $storingen * 2 >= count($uitkomsten) && !uptimeMonitorHeeftInternet($userAgent)) {
        $monitorProbleem = true;
        foreach ($uitkomsten as $id => $u) {
            if ($u['status'] === UPTIME_STORING) {
                $uitkomsten[$id] = ['status' => UPTIME_ONBEKEND, 'http' => 0, 'ms' => null, 'fouttype' => UPTIME_FOUT_GEEN];
            }
        }
    }

    // 4. Opslaan en storingen bijhouden.
    $meting = $pdo->prepare("INSERT IGNORE INTO uptime_metingen (site_id, tijdstip, status, http_code, responstijd_ms, fouttype) VALUES (?, ?, ?, ?, ?, ?)");
    $pdo->prepare("INSERT IGNORE INTO uptime_sites (site_id) SELECT id FROM sites")->execute();

    foreach ($uitkomsten as $id => $u) {
        $site = $sites[$id];
        $meting->execute([$id, $tijdTekst, $u['status'], $u['http'], $u['ms'], $u['fouttype']]);

        $vorigeStatus = (int) ($site['status'] ?? 0);
        $velden = [
            'laatste_meting'   => $tijdTekst,
            'laatste_http'     => $u['http'],
            'laatste_ms'       => $u['ms'],
            'laatste_fouttype' => $u['fouttype'],
        ];
        if (empty($site['eerste_meting'])) {
            $velden['eerste_meting'] = $tijdTekst;
        }
        if (!empty($site['pauze_tot'])) {
            $velden['pauze_tot'] = null; // de pauze is voorbij
        }
        $velden['status'] = $u['status'];
        if ($vorigeStatus !== $u['status']) {
            $velden['status_sinds'] = $tijdTekst;
        }

        $teller   = (int) ($site['fout_teller'] ?? 0);
        $openId   = $site['open_storing_id'] !== null ? (int) $site['open_storing_id'] : 0;
        $sinds    = $site['storing_sinds'];

        if ($u['status'] === UPTIME_STORING) {
            $teller = min(255, $teller + 1);
            if ($teller === 1 || $sinds === null) {
                $sinds = $tijdTekst;
            }
            $velden['fout_teller']   = $teller;
            $velden['storing_sinds'] = $sinds;
            if ($openId === 0 && $teller >= $inst['drempel']) {
                $pdo->prepare("INSERT INTO uptime_storingen (site_id, begin, fouttype, http_code, oorzaak) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$id, $sinds, $u['fouttype'], $u['http'], uptimeFoutTekst($u['fouttype'], $u['http'])]);
                $velden['open_storing_id'] = (int) $pdo->lastInsertId();
            }
        } elseif ($u['status'] === UPTIME_OK || $u['status'] === UPTIME_TRAAG) {
            $velden['fout_teller']   = 0;
            $velden['storing_sinds'] = null;
            if ($openId > 0) {
                uptimeSluitStoring($pdo, $openId, $tijdTekst);
                $velden['open_storing_id'] = null;
            }
        }
        // Geblokkeerd of onbekend: de teller en een lopende storing blijven zoals ze zijn.

        uptimeWerkSiteBij($pdo, $id, $velden);
    }

    // 5. E-mail (één bericht voor deze hele controle). Wat nog niet gemaild
    //    is, komt uit de database: zo krijgt een mail die eerder mislukte
    //    bij de volgende controle vanzelf een nieuwe kans.
    //    Draait de controle via de commandoregel (cronjob met PHP-CLI), dan
    //    gaat het versturen via de website (zie mail_versturen.php), zodat
    //    de e-mail net zo verstuurd wordt als de testmail.
    [$nieuweStoringen, $herstellingen] = uptimeMailWachtrij($pdo, $inst);
    $mailTekst = '';
    if ($nieuweStoringen || $herstellingen) {
        $viaWebsite = PHP_SAPI === 'cli' ? uptimeMailViaWebsite($pdo) : null;
        $mailTekst  = $viaWebsite ?? uptimeVerstuurMail($pdo, $nieuweStoringen, $herstellingen);
    }

    // 6. Dagtotalen van vandaag (en gisteren, rond middernacht) bijwerken.
    uptimeWerkDagtotalenBij($pdo, array_keys($uitkomsten), date('Y-m-d', $tijd - 86400));

    // 7. Eens per dag: oude metingen en gegevens van verwijderde sites opruimen.
    if (haalInstelling($pdo, 'uptime_laatste_opruiming', '') !== date('Y-m-d', $tijd)) {
        uptimeRuimOp($pdo, $inst['bewaar_dagen']);
        slaInstellingOp($pdo, 'uptime_laatste_opruiming', date('Y-m-d', $tijd));
    }

    $tellingen = array_count_values(array_map(function ($u) {
        return $u['status'];
    }, $uitkomsten));
    $samenvatting = count($uitkomsten) . ' site(s) gecontroleerd: '
        . (($tellingen[UPTIME_OK] ?? 0) + ($tellingen[UPTIME_TRAAG] ?? 0)) . ' online'
        . (!empty($tellingen[UPTIME_TRAAG]) ? ' (waarvan ' . $tellingen[UPTIME_TRAAG] . ' traag)' : '')
        . (!empty($tellingen[UPTIME_STORING]) ? ', ' . $tellingen[UPTIME_STORING] . ' storing' : '')
        . (!empty($tellingen[UPTIME_GEBLOKKEERD]) ? ', ' . $tellingen[UPTIME_GEBLOKKEERD] . ' geblokkeerd' : '')
        . ($monitorProbleem ? '. De monitor kon zelf het internet niet op; de mislukte metingen tellen als onbekend' : '')
        . '.';

    if ($categorie === null && $alleenSiteId === null) {
        // Alleen een volledige controle telt voor "laatste controle"
        // (de waarschuwing als de cronjob niet meer draait).
        slaInstellingOp($pdo, 'uptime_laatste_run', $tijdTekst);
    }
    slaInstellingOp($pdo, 'uptime_laatste_samenvatting', mb_substr($samenvatting, 0, 480));

    return [
        'ok'              => true,
        'bericht'         => $samenvatting . ($mailTekst !== '' ? ' ' . $mailTekst : ''),
        'gemeten'         => count($uitkomsten),
        'storingen'       => $nieuweStoringen,
        'herstellingen'   => $herstellingen,
        'monitorprobleem' => $monitorProbleem,
    ];
}

/** Werkt velden in uptime_sites bij (de rij bestaat al). */
function uptimeWerkSiteBij(PDO $pdo, int $siteId, array $velden): void
{
    if (!$velden) {
        return;
    }
    $delen = [];
    foreach (array_keys($velden) as $naam) {
        $delen[] = "`$naam` = ?";
    }
    $param   = array_values($velden);
    $param[] = $siteId;
    $pdo->prepare('UPDATE uptime_sites SET ' . implode(', ', $delen) . ' WHERE site_id = ?')->execute($param);
}

/** Sluit een lopende storing af en geeft de gegevens ervan terug. */
function uptimeSluitStoring(PDO $pdo, int $storingId, string $einde): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM uptime_storingen WHERE id = ? AND einde IS NULL");
    $stmt->execute([$storingId]);
    $storing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$storing) {
        return null;
    }
    $pdo->prepare("UPDATE uptime_storingen SET einde = ? WHERE id = ?")->execute([$einde, $storingId]);

    return $storing;
}

/**
 * Wijzigt het trefwoord van één site. (Voor de stand van de meting: zie
 * uptimeZetStand(); $actief bestaat nog voor oudere aanroepen.)
 */
function uptimeZetSite(PDO $pdo, int $siteId, ?bool $actief, ?string $trefwoord): void
{
    zorgUptimeTabellen($pdo);
    $pdo->prepare("INSERT IGNORE INTO uptime_sites (site_id) VALUES (?)")->execute([$siteId]);
    if ($trefwoord !== null) {
        uptimeWerkSiteBij($pdo, $siteId, ['trefwoord' => mb_substr(trim($trefwoord), 0, 255)]);
    }
    if ($actief !== null) {
        uptimeZetStand($pdo, $siteId, $actief ? 'meet' : 'stop');
    }
}

/**
 * Zet de meting van één site op 'meet' (▶), 'pauze' (⏸, voor $uren uur;
 * daarna vanzelf weer meten) of 'stop' (⏹, tot je zelf weer op ▶ drukt).
 * Bij pauze en stop wordt een lopende storing afgesloten, zonder e-mail;
 * de historie blijft bewaard.
 */
function uptimeZetStand(PDO $pdo, int $siteId, string $stand, int $uren = 0): void
{
    zorgUptimeTabellen($pdo);
    $pdo->prepare("INSERT IGNORE INTO uptime_sites (site_id) VALUES (?)")->execute([$siteId]);

    if ($stand === 'meet') {
        uptimeWerkSiteBij($pdo, $siteId, ['actief' => 1, 'pauze_tot' => null]);

        return;
    }

    $stmt = $pdo->prepare("SELECT open_storing_id FROM uptime_sites WHERE site_id = ?");
    $stmt->execute([$siteId]);
    $openId = (int) $stmt->fetchColumn();
    if ($openId > 0) {
        uptimeSluitStoring($pdo, $openId, date('Y-m-d H:i:s'));
    }
    $velden = ['status' => 0, 'status_sinds' => null, 'fout_teller' => 0, 'storing_sinds' => null, 'open_storing_id' => null];
    if ($stand === 'pauze') {
        $velden += ['actief' => 1, 'pauze_tot' => date('Y-m-d H:i:s', time() + max(1, $uren) * 3600)];
    } else {
        $velden += ['actief' => 0, 'pauze_tot' => null];
    }
    uptimeWerkSiteBij($pdo, $siteId, $velden);
}

/**
 * Wist alle uptime-historie van één site: de losse metingen, de dagtotalen
 * en de storingen, en zet de stand terug alsof de site nog nooit gemeten
 * is. Bedoeld voor een nieuwe start, bijvoorbeeld na een verhuizing naar
 * een andere hostingpartij. Of de controle aan staat en het trefwoord
 * blijven zoals ze zijn; de telling begint bij de volgende controle opnieuw.
 */
function uptimeWisHistorie(PDO $pdo, int $siteId): void
{
    zorgUptimeTabellen($pdo);
    foreach (['uptime_metingen', 'uptime_dagtotalen', 'uptime_storingen'] as $tabel) {
        $pdo->prepare("DELETE FROM `$tabel` WHERE site_id = ?")->execute([$siteId]);
    }
    $pdo->prepare("INSERT IGNORE INTO uptime_sites (site_id) VALUES (?)")->execute([$siteId]);
    uptimeWerkSiteBij($pdo, $siteId, [
        'status'           => 0,
        'status_sinds'     => null,
        'laatste_meting'   => null,
        'laatste_http'     => 0,
        'laatste_ms'       => null,
        'laatste_fouttype' => 0,
        'fout_teller'      => 0,
        'storing_sinds'    => null,
        'open_storing_id'  => null,
        'eerste_meting'    => null,
    ]);
}

/** Herberekent de dagtotalen vanaf $vanafDatum voor de opgegeven sites. */
function uptimeWerkDagtotalenBij(PDO $pdo, array $siteIds, string $vanafDatum): void
{
    $lees = $pdo->prepare("
        SELECT DATE(tijdstip) AS datum, status, COUNT(*) AS aantal,
               SUM(CASE WHEN status IN (" . UPTIME_OK . ", " . UPTIME_TRAAG . ") THEN responstijd_ms ELSE 0 END) AS som_ms
        FROM uptime_metingen
        WHERE site_id = ? AND tijdstip >= ?
        GROUP BY DATE(tijdstip), status
    ");
    $schrijf = $pdo->prepare("
        REPLACE INTO uptime_dagtotalen (site_id, datum, metingen, ok, traag, storing, geblokkeerd, onbekend, som_ms, aantal_ms)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $kolom = [UPTIME_OK => 'ok', UPTIME_TRAAG => 'traag', UPTIME_STORING => 'storing', UPTIME_GEBLOKKEERD => 'geblokkeerd', UPTIME_ONBEKEND => 'onbekend'];

    foreach ($siteIds as $siteId) {
        $lees->execute([(int) $siteId, $vanafDatum . ' 00:00:00']);
        $dagen = [];
        foreach ($lees->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = $r['datum'];
            if (!isset($dagen[$d])) {
                $dagen[$d] = ['metingen' => 0, 'ok' => 0, 'traag' => 0, 'storing' => 0, 'geblokkeerd' => 0, 'onbekend' => 0, 'som_ms' => 0, 'aantal_ms' => 0];
            }
            $status = (int) $r['status'];
            $aantal = (int) $r['aantal'];
            $dagen[$d]['metingen'] += $aantal;
            if (isset($kolom[$status])) {
                $dagen[$d][$kolom[$status]] += $aantal;
            }
            if ($status === UPTIME_OK || $status === UPTIME_TRAAG) {
                $dagen[$d]['som_ms']    += (int) $r['som_ms'];
                $dagen[$d]['aantal_ms'] += $aantal;
            }
        }
        foreach ($dagen as $datum => $t) {
            $schrijf->execute([(int) $siteId, $datum, $t['metingen'], $t['ok'], $t['traag'], $t['storing'],
                $t['geblokkeerd'], $t['onbekend'], min($t['som_ms'], 4294967295), $t['aantal_ms']]);
        }
    }
}

/**
 * Ruimt metingen op die ouder zijn dan de bewaartermijn, en alle gegevens
 * van sites die niet meer in de monitor staan. Storingen en dagtotalen van
 * bestaande sites blijven altijd bewaard.
 */
function uptimeRuimOp(PDO $pdo, int $bewaarDagen): void
{
    $grens = date('Y-m-d 00:00:00', time() - $bewaarDagen * 86400);

    // Per site, zodat MySQL de primaire sleutel (site_id, tijdstip) gebruikt.
    $wis = $pdo->prepare("DELETE FROM uptime_metingen WHERE site_id = ? AND tijdstip < ?");
    foreach ($pdo->query("SELECT site_id FROM uptime_sites")->fetchAll(PDO::FETCH_COLUMN) as $siteId) {
        $wis->execute([(int) $siteId, $grens]);
    }

    $verdwenen = $pdo->query("SELECT u.site_id FROM uptime_sites u LEFT JOIN sites s ON s.id = u.site_id WHERE s.id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($verdwenen as $siteId) {
        foreach (['uptime_metingen', 'uptime_dagtotalen', 'uptime_storingen', 'uptime_sites'] as $tabel) {
            $pdo->prepare("DELETE FROM `$tabel` WHERE site_id = ?")->execute([(int) $siteId]);
        }
    }
}

/**
 * Uptime als percentage uit tellingen: storingen ten opzichte van alle
 * metingen die iets zeggen (geblokkeerd en onbekend tellen niet mee).
 * null als er niets te zeggen valt.
 */
function uptimePercentage(int $metingen, int $storing, int $nietMeetellen): ?float
{
    $geldig = $metingen - $nietMeetellen;
    if ($geldig <= 0) {
        return null;
    }

    return ($geldig - $storing) / $geldig * 100;
}

/** "99,98%", naar beneden afgerond zodat er nooit 100% staat als er een storing was. */
function uptimeToonPercentage(?float $pct): string
{
    if ($pct === null) {
        return '–';
    }
    if ($pct >= 100) {
        return '100%';
    }

    return number_format(floor($pct * 100) / 100, 2, ',', '') . '%';
}

/** Kleurklasse bij een percentage. */
function uptimePercentageKlasse(?float $pct): string
{
    if ($pct === null) {
        return 'klein';
    }
    if ($pct >= 99.9) {
        return 'groen';
    }

    return $pct >= 99 ? 'geel' : 'rood';
}

/**
 * Is een site al de hele periode gemeten? Een percentage over 7 dagen zegt
 * pas iets als er ook 7 dagen gemeten is; tot dan staat er een streepje.
 * Een kwartier speling, zodat bijvoorbeeld "24 uur" niet net een paar
 * minuten te laat verschijnt doordat de eerste meting op de cronjob wachtte.
 */
function uptimePeriodeGemeten(?string $eersteMeting, int $dagen): bool
{
    if ($eersteMeting === null || $eersteMeting === '') {
        return false;
    }

    return strtotime($eersteMeting) <= time() - $dagen * 86400 + 900;
}

/** "Nog geen 7 dagen gemeten (sinds 01-12-2026)", voor een tooltip bij het streepje. */
function uptimePeriodeNogNietTekst(?string $eersteMeting, int $dagen): string
{
    $periode = $dagen === 1 ? '24 uur' : ($dagen === 365 ? 'jaar' : $dagen . ' dagen');

    return 'Nog geen ' . $periode . ' gemeten'
        . ($eersteMeting ? ' (gemeten sinds ' . date('d-m-Y H:i', strtotime($eersteMeting)) . ')' : '') . '.';
}

/**
 * Percentage, gemiddelde responstijd en aantal storingen per site over de
 * laatste $dagen dagen (vandaag meegeteld), uit de dagtotalen.
 */
function uptimeTotalenPerSite(PDO $pdo, int $dagen): array
{
    $vanaf = date('Y-m-d', time() - ($dagen - 1) * 86400);
    $stmt = $pdo->prepare("
        SELECT site_id, SUM(metingen) AS metingen, SUM(storing) AS storing,
               SUM(geblokkeerd) + SUM(onbekend) AS niet_meetellen, SUM(som_ms) AS som_ms, SUM(aantal_ms) AS aantal_ms
        FROM uptime_dagtotalen WHERE datum >= ? GROUP BY site_id
    ");
    $stmt->execute([$vanaf]);
    $totalen = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $totalen[(int) $r['site_id']] = [
            'pct'       => uptimePercentage((int) $r['metingen'], (int) $r['storing'], (int) $r['niet_meetellen']),
            'gem_ms'    => (int) $r['aantal_ms'] > 0 ? (int) round($r['som_ms'] / $r['aantal_ms']) : null,
            'metingen'  => (int) $r['metingen'],
            'storingen' => 0,
        ];
    }
    $stmt = $pdo->prepare("SELECT site_id, COUNT(*) FROM uptime_storingen WHERE begin >= ? GROUP BY site_id");
    $stmt->execute([$vanaf . ' 00:00:00']);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $siteId => $aantal) {
        if (isset($totalen[(int) $siteId])) {
            $totalen[(int) $siteId]['storingen'] = (int) $aantal;
        }
    }

    return $totalen;
}

/**
 * Hoe lang een site al gemeten wordt (sinds de eerste meting of de laatste
 * reset): eerst in uren ("5 uur"), vanaf een etmaal in dagen ("3 dagen").
 * Met $kort de korte vorm voor de monitorpagina ("5 u", "3 d").
 */
function uptimeOpnameTekst(?string $eersteMeting, bool $kort = false): string
{
    if ($eersteMeting === null || $eersteMeting === '') {
        return '';
    }
    $seconden = max(0, time() - strtotime($eersteMeting));
    if ($seconden < 3600) {
        return $kort ? '< 1 u' : 'minder dan 1 uur';
    }
    if ($seconden < 86400) {
        $uren = intdiv($seconden, 3600);

        return $kort ? $uren . ' u' : $uren . ' uur';
    }
    $dagen = intdiv($seconden, 86400);

    return $kort ? $dagen . ' d' : $dagen . ($dagen === 1 ? ' dag' : ' dagen');
}

/**
 * Per site de cijfers over de hele opnameperiode (alles sinds de eerste
 * meting of de laatste reset): het uptime-percentage ("status"), de
 * gemiddelde responstijd, het aantal metingen en het aantal storingen.
 */
function uptimeTotalenOpname(PDO $pdo): array
{
    $totalen = [];
    $stmt = $pdo->query("
        SELECT site_id, SUM(metingen) AS metingen, SUM(storing) AS storing,
               SUM(geblokkeerd) + SUM(onbekend) AS niet_meetellen, SUM(som_ms) AS som_ms, SUM(aantal_ms) AS aantal_ms
        FROM uptime_dagtotalen GROUP BY site_id
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $totalen[(int) $r['site_id']] = [
            'pct'       => uptimePercentage((int) $r['metingen'], (int) $r['storing'], (int) $r['niet_meetellen']),
            'gem_ms'    => (int) $r['aantal_ms'] > 0 ? (int) round($r['som_ms'] / $r['aantal_ms']) : null,
            'metingen'  => (int) $r['metingen'],
            'storingen' => 0,
        ];
    }
    foreach ($pdo->query("SELECT site_id, COUNT(*) FROM uptime_storingen GROUP BY site_id")->fetchAll(PDO::FETCH_KEY_PAIR) as $siteId => $aantal) {
        if (isset($totalen[(int) $siteId])) {
            $totalen[(int) $siteId]['storingen'] = (int) $aantal;
        }
    }

    return $totalen;
}

/** Percentage over de laatste 24 uur voor één site (uit de losse metingen). */
function uptimeTotaal24Uur(PDO $pdo, int $siteId): ?float
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS metingen,
               SUM(status = " . UPTIME_STORING . ") AS storing,
               SUM(status IN (" . UPTIME_GEBLOKKEERD . ", " . UPTIME_ONBEKEND . ")) AS niet_meetellen
        FROM uptime_metingen WHERE site_id = ? AND tijdstip >= ?
    ");
    $stmt->execute([$siteId, date('Y-m-d H:i:s', time() - 86400)]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    return uptimePercentage((int) $r['metingen'], (int) $r['storing'], (int) $r['niet_meetellen']);
}

/**
 * De duur van een storing, eerlijk weergegeven. De echte duur is niet exact
 * bekend: de monitor meet elke 5 minuten. Bij één mislukte meting staat er
 * daarom "kort (1 meting)"; anders "ca. 34 min (7 metingen)". Zonder
 * bekende metingen (al opgeruimd) gewoon de tijd tussen begin en einde.
 */
function uptimeStoringDuurTekst(string $begin, ?string $einde, int $mislukteMetingen): string
{
    $seconden = ($einde ? strtotime($einde) : time()) - strtotime($begin);
    if (!$einde) {
        return 'nog bezig, ' . uptimeDuurTekst($seconden);
    }
    if ($mislukteMetingen === 1) {
        return 'kort (1 meting)';
    }
    if ($mislukteMetingen > 1) {
        return 'ca. ' . uptimeDuurTekst($seconden) . ' (' . $mislukteMetingen . ' metingen)';
    }

    return uptimeDuurTekst($seconden);
}

/** Tooltip bij de duur van een storing. */
function uptimeStoringDuurUitleg(?string $einde, int $mislukteMetingen): string
{
    if ($einde && $mislukteMetingen === 1) {
        return 'De site antwoordde bij één controle niet (twee pogingen, ' . UPTIME_HERHAAL_NA . ' seconden na elkaar); bij de '
            . 'controle ervoor en erna wel. De echte storing duurde dus tussen enkele tientallen seconden en hooguit 10 minuten.';
    }

    return 'De monitor meet elke 5 minuten. De duur loopt van de eerste mislukte tot de eerste geslaagde meting, en is daarom '
        . 'tot ongeveer 5 minuten nauwkeurig.';
}

/** Per storing het aantal mislukte metingen (voegt 'mislukt' toe aan elke rij). */
function uptimeTelMislukteMetingen(PDO $pdo, array $storingen): array
{
    $tel = $pdo->prepare("SELECT COUNT(*) FROM uptime_metingen WHERE site_id = ? AND tijdstip BETWEEN ? AND ? AND status = " . UPTIME_STORING);
    foreach ($storingen as $i => $st) {
        $tel->execute([(int) $st['site_id'], $st['begin'], $st['einde'] ?: date('Y-m-d H:i:s')]);
        $storingen[$i]['mislukt'] = (int) $tel->fetchColumn();
    }

    return $storingen;
}

/** "2 u 15 min", "3 d 4 u", "minder dan 1 min". */
function uptimeDuurTekst(int $seconden): string
{
    $minuten = intdiv(max(0, $seconden), 60);
    if ($minuten < 1) {
        return 'minder dan 1 min';
    }
    $dagen = intdiv($minuten, 1440);
    $uren  = intdiv($minuten % 1440, 60);
    $min   = $minuten % 60;
    if ($dagen > 0) {
        return $dagen . ' d' . ($uren > 0 ? ' ' . $uren . ' u' : '');
    }
    if ($uren > 0) {
        return $uren . ' u' . ($min > 0 ? ' ' . $min . ' min' : '');
    }

    return $min . ' min';
}

/** Is de laatste volledige controle te lang geleden (of nooit gedaan)? */
function uptimeControleVerouderd(PDO $pdo): bool
{
    $laatste = (string) haalInstelling($pdo, 'uptime_laatste_run', '');

    return $laatste === '' || strtotime($laatste) < time() - UPTIME_VEROUDERD_MINUTEN * 60;
}

/**
 * Wat er nog gemaild moet worden:
 *  - storingen die nog bezig zijn en waarover nog geen e-mail is verstuurd;
 *  - storingen die voorbij zijn, waarvan de begin-mail wel verstuurd is
 *    maar de herstelmail nog niet (hooguit een etmaal terug).
 * Websites van anderen alleen als dat bij Instellingen aan staat.
 */
function uptimeMailWachtrij(PDO $pdo, array $inst): array
{
    $storingen = [];
    $herstellingen = [];
    if (!$inst['mail']) {
        return [$storingen, $herstellingen];
    }
    $categorie = $inst['mail_anderen'] ? '' : " AND s.categorie <> 'anderen'";

    $rijen = $pdo->query("
        SELECT st.id, st.begin, st.fouttype, st.http_code, st.oorzaak, s.domein
        FROM uptime_storingen st JOIN sites s ON s.id = st.site_id
        WHERE st.einde IS NULL AND st.gemaild_begin = 0 $categorie
        ORDER BY st.begin
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rijen as $r) {
        $storingen[] = [
            'storing_id' => (int) $r['id'],
            'domein'     => $r['domein'],
            'begin'      => $r['begin'],
            'oorzaak'    => $r['oorzaak'],
            'uitleg'     => uptimeFoutUitleg((int) $r['fouttype'], (int) $r['http_code'], $inst['drempel']),
        ];
    }

    if ($inst['mail_herstel']) {
        $stmt = $pdo->prepare("
            SELECT st.id, st.site_id, st.begin, st.einde, st.oorzaak, s.domein
            FROM uptime_storingen st JOIN sites s ON s.id = st.site_id
            WHERE st.einde IS NOT NULL AND st.einde >= ? AND st.gemaild_begin = 1 AND st.gemaild_einde = 0 $categorie
            ORDER BY st.einde
        ");
        $stmt->execute([date('Y-m-d H:i:s', time() - 86400)]);
        foreach (uptimeTelMislukteMetingen($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $herstellingen[] = [
                'storing_id' => (int) $r['id'],
                'domein'     => $r['domein'],
                'begin'      => $r['begin'],
                'duur'       => uptimeStoringDuurTekst($r['begin'], $r['einde'], $r['mislukt']),
                'oorzaak'    => $r['oorzaak'],
            ];
        }
    }

    return [$storingen, $herstellingen];
}

/**
 * Laat de website de openstaande e-mails versturen (mail_versturen.php,
 * aangeroepen via het adres van de monitor met de geheime cron-code). Geeft
 * de uitkomst als tekst, of null als de website niet bereikt kon worden;
 * dan mailt de aanroeper zelf.
 */
function uptimeMailViaWebsite(PDO $pdo): ?string
{
    $basis = rtrim((string) haalInstelling($pdo, 'monitor_basis_url', ''), '/');
    $code  = function_exists('ontsleutelWaarde') ? (string) ontsleutelWaarde(haalInstelling($pdo, 'cron_geheime_code', '')) : '';
    if ($basis === '' || $code === '' || !function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init($basis . '/uitbreidingen/uptime/mail_versturen.php?cron_code=' . rawurlencode($code));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => UPTIME_UA_EIGEN,
    ]);
    $antwoord = curl_exec($ch);
    $http     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }

    $uitkomst = is_string($antwoord) ? json_decode($antwoord, true) : null;
    if ($http !== 200 || !is_array($uitkomst) || empty($uitkomst['ok'])) {
        return null;
    }

    return (string) $uitkomst['tekst'] . ' (via de website)';
}

/**
 * Verstuurt één e-mail (HTML) naar het adres bij Configuratie > E-mail, op
 * dezelfde manier als de monitor zelf. Bewaart de uitkomst als "laatste
 * e-mail" (tijd, gelukt, reden, en of het via de cronjob op de
 * commandoregel of via de website ging), zodat de pagina kan laten zien
 * waarom een e-mail niet aankwam.
 */
function uptimeMailVersturen(PDO $pdo, string $onderwerp, string $inhoud): array
{
    $naar = trim((string) haalInstelling($pdo, 'notificatie_email', ''));
    if ($naar === '' || !filter_var($naar, FILTER_VALIDATE_EMAIL)) {
        $uitkomst = ['ok' => false, 'tekst' => 'Er is geen (geldig) e-mailadres ingesteld bij Configuratie > E-mail.'];
    } elseif (!function_exists('mail')) {
        $uitkomst = ['ok' => false, 'tekst' => 'De functie mail() is op deze server uitgeschakeld.'];
    } else {
        $afzenderNaam = trim((string) haalInstelling($pdo, 'email_afzendernaam', '')) ?: 'Mijn Websites Monitor';
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=utf-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";
        $headers .= 'From: ' . mb_encode_mimeheader($afzenderNaam, 'UTF-8', 'B') . " <$naar>\r\n";

        error_clear_last();
        $gelukt = @mail($naar, mb_encode_mimeheader($onderwerp, 'UTF-8', 'B'), $inhoud, $headers);
        if ($gelukt) {
            $uitkomst = ['ok' => true, 'tekst' => "Verstuurd naar $naar."];
        } else {
            $fout = error_get_last();
            $uitkomst = ['ok' => false, 'tekst' => 'De server weigerde de e-mail te versturen'
                . (!empty($fout['message']) ? ': ' . mb_substr(strip_tags($fout['message']), 0, 200) : '') . '.'];
        }
    }

    $uitkomst['via']  = PHP_SAPI === 'cli' ? 'cli' : 'web';
    $uitkomst['tijd'] = date('Y-m-d H:i:s');
    slaInstellingOp($pdo, 'uptime_laatste_mail', mb_substr((string) json_encode($uitkomst, JSON_UNESCAPED_UNICODE), 0, 480));

    return $uitkomst;
}

/** De laatst bewaarde mailpoging (zie uptimeMailVersturen()), of null. */
function uptimeLaatsteMail(PDO $pdo): ?array
{
    $m = json_decode((string) haalInstelling($pdo, 'uptime_laatste_mail', ''), true);

    return is_array($m) && isset($m['ok'], $m['tijd']) ? $m : null;
}

/** Een korte testmail, om na te gaan of e-mails vanuit de uitbreiding aankomen. */
function uptimeVerstuurTestmail(PDO $pdo): array
{
    $inhoud = '<!DOCTYPE html><html><body style="font-family: Arial, sans-serif; font-size: 14px; color: #222222;">'
        . '<p><strong>⏱️ Uptime: testmail</strong></p>'
        . '<p>Deze e-mail is verstuurd vanuit de uitbreiding Uptime van de monitor, op ' . date('d-m-Y H:i') . '. '
        . 'Komt hij aan, dan werken de e-mails bij een storing en bij herstel op dezelfde manier.</p></body></html>';

    return uptimeMailVersturen($pdo, '⏱️ Uptime: testmail', $inhoud);
}

/**
 * Eén e-mail met de nieuwe storingen en de herstelde sites van deze
 * controle, naar het adres bij Configuratie > E-mail van de monitor.
 */
function uptimeVerstuurMail(PDO $pdo, array $storingen, array $herstellingen): string
{
    $h = function ($tekst): string {
        return htmlspecialchars((string) $tekst, ENT_QUOTES, 'UTF-8');
    };
    $tijd = function (string $datum): string {
        return date('d-m-Y H:i', strtotime($datum));
    };
    $blok = function (string $titel, string $kleur, array $rijen) use ($h): string {
        if (!$rijen) {
            return '';
        }
        $html = '<tr><td style="padding: 16px 24px 4px 24px; font-size: 15px; font-weight: bold; color: ' . $kleur . ';">' . $h($titel) . '</td></tr>'
            . '<tr><td style="padding: 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
        foreach ($rijen as $r) {
            $html .= '<tr><td style="padding: 6px 0; border-bottom: 1px solid #eeeeee;"><strong>' . $h($r[0]) . '</strong><br>'
                . '<span style="color: #555555; font-size: 13px;">' . $h($r[1]) . '</span>'
                . (!empty($r[2]) ? '<br><span style="color: #777777; font-size: 12px;">' . $h($r[2]) . '</span>' : '')
                . '</td></tr>';
        }

        return $html . '</table></td></tr>';
    };

    $storingRijen = array_map(function ($s) use ($tijd) {
        return [$s['domein'], 'Sinds ' . $tijd($s['begin']) . ' - ' . $s['oorzaak'], $s['uitleg'] ?? ''];
    }, $storingen);
    $herstelRijen = array_map(function ($s) use ($tijd) {
        return [$s['domein'], 'Weer online. Storing sinds ' . $tijd($s['begin']) . ', duur: ' . $s['duur'] . ' - ' . $s['oorzaak']];
    }, $herstellingen);

    if (count($storingen) === 1 && !$herstellingen) {
        $onderwerp = '🔴 Storing: ' . $storingen[0]['domein'];
    } elseif (count($herstellingen) === 1 && !$storingen) {
        $onderwerp = '🟢 Weer online: ' . $herstellingen[0]['domein'];
    } else {
        $delen = [];
        if ($storingen) {
            $delen[] = count($storingen) . ' storing(en)';
        }
        if ($herstellingen) {
            $delen[] = count($herstellingen) . ' weer online';
        }
        $onderwerp = '⏱️ Uptime: ' . implode(', ', $delen);
    }

    $monitorUrl = rtrim((string) haalInstelling($pdo, 'monitor_basis_url', ''), '/');
    $inhoud = '<!DOCTYPE html><html><body style="margin: 0; padding: 0; background: #f4f4f4; font-family: Arial, sans-serif; font-size: 14px; color: #222222;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" style="padding: 20px 10px;">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="background: #ffffff; max-width: 640px;">'
        . '<tr><td style="background: #333333; color: #ffffff; padding: 16px 24px; font-size: 16px; font-weight: bold;">⏱️ Uptime</td></tr>'
        . $blok('Storing', '#c0392b', $storingRijen)
        . $blok('Weer online', '#1e7e34', $herstelRijen)
        . '<tr><td style="padding: 20px 24px; font-size: 12px; color: #888888;">'
        . ($monitorUrl !== '' ? '<a href="' . $h($monitorUrl) . '/uitbreidingen/uptime/uptime.php" style="color: #1f6fa8;">Open het uptime-overzicht in de monitor</a>' : '')
        . '</td></tr></table></td></tr></table></body></html>';

    $uitkomst = uptimeMailVersturen($pdo, $onderwerp, $inhoud);
    if (!$uitkomst['ok']) {
        return 'E-mail niet verstuurd: ' . $uitkomst['tekst'] . ' Bij de volgende controle volgt een nieuwe poging.';
    }

    $markeerBegin = $pdo->prepare("UPDATE uptime_storingen SET gemaild_begin = 1 WHERE id = ?");
    foreach ($storingen as $s) {
        $markeerBegin->execute([$s['storing_id']]);
    }
    $markeerEinde = $pdo->prepare("UPDATE uptime_storingen SET gemaild_einde = 1 WHERE id = ?");
    foreach ($herstellingen as $s) {
        $markeerEinde->execute([$s['storing_id']]);
    }

    return 'E-mail: ' . $uitkomst['tekst'];
}

/**
 * Vraagt elke site één keer op met beide user-agents (eerst de eigen,
 * daarna die van een browser) en zet de uitkomsten naast elkaar. Slaat
 * niets op. Zie help.php#uptime-useragent.
 */
function uptimeVergelijkUserAgents(PDO $pdo): array
{
    $inst    = uptimeInstellingen($pdo);
    $traagMs = $inst['traag_sec'] * 1000;
    $sites   = uptimeHaalSites($pdo);
    $eigen   = uptimeMeet($sites, UPTIME_UA_EIGEN, $traagMs);
    $browser = uptimeMeet($sites, UPTIME_UA_BROWSER, $traagMs);

    $rijen = [];
    foreach ($sites as $id => $site) {
        $rijen[] = [
            'site_id' => $id,
            'domein'  => $site['domein'],
            'eigen'   => $eigen[$id],
            'browser' => $browser[$id],
            'gelijk'  => uptimeIsGoed($eigen[$id]['status']) === uptimeIsGoed($browser[$id]['status']),
        ];
    }

    return $rijen;
}

function uptimeIsGoed(int $status): bool
{
    return $status === UPTIME_OK || $status === UPTIME_TRAAG;
}
