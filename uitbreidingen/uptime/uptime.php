<?php
require_once __DIR__ . '/basis.php';
require_once MONITOR_MAP . '/sessie_start.php';
if (!isset($_SESSION['ingelogd'])) {
    header("Location: " . MONITOR_URL . "login.php");
    exit;
}
// Toont actuele gegevens - nooit uit een cache laten komen (zie "Geleerde lessen").
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once MONITOR_MAP . '/config.php';
require_once MONITOR_MAP . '/csrf_functies.php';
require_once MONITOR_MAP . '/instellingen_functies.php';
require_once MONITOR_MAP . '/versleuteling_functies.php';
require_once __DIR__ . '/uptime_functies.php';
require_once __DIR__ . '/zelf_bijwerken_functies.php';

// uptime.php
//
// Overzicht van de uptime van alle sites: of ze nu online zijn, de
// percentages over 24 uur, 7 dagen, 30 dagen en een jaar, en de storingen.
// Met ?site_id= de details van één site: een grafiek van de responstijd,
// een balk met de laatste 90 dagen, het trefwoord en de storingen.
// Bereikbaar via de knop "Uptime" in de samenvattingsbalk van index.php
// van de monitor, en via de kolom Website.
// Deze pagina hoort bij de uitbreiding in uitbreidingen/uptime.

zorgUptimeTabellen($pdo);

$programmaNaam = trim(haalInstelling($pdo, 'email_afzendernaam', '')) ?: 'Mijn Websites Monitor';
$categorie     = ($_GET['categorie'] ?? 'eigen') === 'anderen' ? 'anderen' : 'eigen';
$tab           = ($_GET['tab'] ?? '') === 'storingen' ? 'storingen' : 'overzicht';
$detailId      = (int) ($_GET['site_id'] ?? 0);
$inst          = uptimeInstellingen($pdo);

// De cronjob-opdrachten, met de huidige cron-code en het adres van de
// monitor ingevuld (zoals op de helppagina van de monitor). Alleen
// zichtbaar voor wie is ingelogd; de configuratiepagina toont de code ook.
$cronCode   = ontsleutelWaarde(haalInstelling($pdo, 'cron_geheime_code', ''));
$monitorUrl = rtrim((string) haalInstelling($pdo, 'monitor_basis_url', ''), '/');
$cronCodeWeergave   = $cronCode !== '' ? $cronCode : '<cron-beveiligingscode>';
$monitorUrlWeergave = $monitorUrl !== '' ? $monitorUrl : '<url>';
$cronOpdrachten = [
    'PHP-CLI (aanbevolen)' => 'php -q ' . (realpath(__DIR__) ?: __DIR__) . '/cron_uptime.php --cron_code=' . $cronCodeWeergave,
    'URL-aanroep (wget)'   => 'wget -q -O /dev/null "' . $monitorUrlWeergave . '/uitbreidingen/uptime/cron_uptime.php?cron_code=' . $cronCodeWeergave . '"',
    'URL-aanroep (curl)'   => 'curl -s -o /dev/null "' . $monitorUrlWeergave . '/uitbreidingen/uptime/cron_uptime.php?cron_code=' . $cronCodeWeergave . '"',
];

$laatsteRun     = (string) haalInstelling($pdo, 'uptime_laatste_run', '');
$verouderd      = uptimeControleVerouderd($pdo);

function h($tekst): string
{
    return htmlspecialchars((string) $tekst, ENT_QUOTES, 'UTF-8');
}

function uptimePaginaUrl(array $anders): string
{
    global $categorie, $tab;
    $param = array_filter(array_merge(['categorie' => $categorie, 'tab' => $tab], $anders), function ($w) {
        return $w !== null && $w !== '';
    });

    return '?' . http_build_query($param, '', '&amp;');
}

function datumTijd(?string $datum): string
{
    return $datum ? date('d-m-Y H:i', strtotime($datum)) : '–';
}

function msTekst($ms): string
{
    return $ms === null ? '–' : number_format((int) $ms, 0, ',', '.') . ' ms';
}

/**
 * De knoppen van de kolom Actie, zoals op een recorder: alleen de knoppen
 * die in de huidige stand iets doen, elk op een vaste plek (een lege plek
 * waar een knop ontbreekt, zodat ↺ altijd rechts staat).
 *   meet:   ⏸ ⏹ ↺      gepauzeerd: ▶ ⏹ ↺      gestopt: ▶ · ↺
 */
function actieKnoppen(array $site, int $id): string
{
    $stand  = uptimeSiteStand($site);
    $domein = h(json_encode($site['domein']));
    $knop = function (string $soort, string $titel, string $onclick) {
        $inhoud = $soort === 'reset' ? '<span class="sym sym-reset">↺</span>' : '<span class="sym sym-' . $soort . '"></span>';

        return '<button type="button" class="knop knop-symbool" onclick="' . $onclick . '" title="' . h($titel) . '" aria-label="' . h($titel) . '">' . $inhoud . '</button>';
    };
    $html = '<span class="actie-knoppen">';
    if ($stand !== 'meet') {
        $html .= $knop('play', 'Start: de meting (weer) aanzetten en meteen één keer meten', "zetStand(this, $id, $domein, 'meet')");
    }
    if ($stand === 'meet') {
        $html .= $knop('pauze', 'Pauze: tijdelijk niet meten (1 uur tot 3 dagen); daarna gaat de meting vanzelf verder', "zetStand(this, $id, $domein, 'pauze')");
    }
    if ($stand !== 'stop') {
        $html .= $knop('stop', 'Stop: niet meer meten, tot je zelf weer op start drukt', "zetStand(this, $id, $domein, 'stop')");
    } else {
        $html .= '<span class="knop-symbool-leeg"></span>';
    }
    $html .= $knop('reset', 'Reset: alle metingen, percentages en storingen van deze site wissen', "wisHistorie(this, $id, $domein)");

    return $html . '</span>';
}

/**
 * Een percentage, of een streepje zolang de site nog niet de hele periode
 * gemeten is (bijvoorbeeld "7 dagen" pas na 7 dagen).
 */
function pctCel(?float $pct, ?string $eersteMeting, int $dagen): string
{
    if (!uptimePeriodeGemeten($eersteMeting, $dagen)) {
        return '<span class="klein" title="' . h(uptimePeriodeNogNietTekst($eersteMeting, $dagen)) . '">–</span>';
    }

    return '<span class="' . uptimePercentageKlasse($pct) . '">' . h(uptimeToonPercentage($pct)) . '</span>';
}

/** Het bolletje met de huidige stand van een site. */
function nuCel(array $site, bool $verouderd): string
{
    $stand = uptimeSiteStand($site);
    if ($stand === 'stop') {
        return '<span class="klein"><span class="sym sym-stop"></span> Gestopt</span>';
    }
    if ($stand === 'pauze') {
        return '<span class="klein"><span class="sym sym-pauze"></span> Gepauzeerd ' . h(uptimePauzeTotTekst($site['pauze_tot'])) . '</span>';
    }
    if (empty($site['laatste_meting'])) {
        return '<span class="klein">⚪ Nog niet gemeten</span>';
    }
    $status = (int) $site['status'];
    $info   = uptimeStatusInfo($status);
    $oud    = strtotime($site['laatste_meting']) < time() - UPTIME_VEROUDERD_MINUTEN * 60;
    $titel  = 'Laatste meting: ' . datumTijd($site['laatste_meting'])
        . ($site['status_sinds'] ? '. Zo sinds ' . datumTijd($site['status_sinds']) : '') . '.';
    $html = '<span class="' . ($oud ? 'klein' : $info['klasse']) . '" title="' . h($titel) . '">' . $info['icoon'] . ' ' . h($info['tekst']) . '</span>';
    if ($status === UPTIME_STORING || $status === UPTIME_GEBLOKKEERD) {
        $html .= '<div class="klein">' . h(uptimeFoutTekst((int) $site['laatste_fouttype'], (int) $site['laatste_http'])) . '</div>';
    }
    if ($status === UPTIME_STORING && $site['storing_sinds']) {
        $html .= '<div class="klein">Sinds ' . h(datumTijd($site['storing_sinds'])) . '</div>';
    }
    if ($oud) {
        $html .= '<div class="klein">Geen recente meting</div>';
    }

    return $html;
}

$aantalPerCategorie = $pdo->query("SELECT categorie, COUNT(*) AS aantal FROM sites GROUP BY categorie")->fetchAll(PDO::FETCH_KEY_PAIR);
$aantalEigen   = (int) ($aantalPerCategorie['eigen'] ?? 0);
$aantalAnderen = (int) ($aantalPerCategorie['anderen'] ?? 0);

// ------------------------------------------------------------------
// Gegevens voor het overzicht (of voor één site)
// ------------------------------------------------------------------
$detail = null;
if ($detailId > 0) {
    $alle = uptimeHaalSites($pdo, null, true);
    $detail = $alle[$detailId] ?? null;
    if ($detail !== null) {
        $categorie = $detail['categorie'] === 'anderen' ? 'anderen' : 'eigen';
    }
}

$sites = uptimeHaalSites($pdo, $categorie, true);
$tot7   = uptimeTotalenPerSite($pdo, 7);
$tot30  = uptimeTotalenPerSite($pdo, 30);
$tot365 = uptimeTotalenPerSite($pdo, 365);
$aantalActief      = count(array_filter($sites, function ($s) { return uptimeSiteStand($s) === 'meet'; }));
$aantalGeblokkeerd = count(array_filter($sites, function ($s) { return uptimeSiteStand($s) === 'meet' && (int) $s['status'] === UPTIME_GEBLOKKEERD; }));
$aantalStoring     = count(array_filter($sites, function ($s) { return uptimeSiteStand($s) === 'meet' && (int) $s['status'] === UPTIME_STORING; }));

// "Laatste controle" voor de gekozen categorie: alleen de sites van die
// categorie tellen mee (eigen websites of websites van anderen).
$gemetenSites = array_filter($sites, function ($s) {
    return uptimeSiteStand($s) === 'meet' && !empty($s['laatste_meting']);
});
$laatsteControleTekst = '';
if ($gemetenSites) {
    $tel = [UPTIME_OK => 0, UPTIME_TRAAG => 0, UPTIME_STORING => 0, UPTIME_GEBLOKKEERD => 0, UPTIME_ONBEKEND => 0];
    $laatsteTijd = '';
    foreach ($gemetenSites as $s) {
        $st = (int) $s['status'];
        if (isset($tel[$st])) {
            $tel[$st]++;
        }
        $laatsteTijd = max($laatsteTijd, (string) $s['laatste_meting']);
    }
    $n = count($gemetenSites);
    $delen = [($tel[UPTIME_OK] + $tel[UPTIME_TRAAG]) . ' online' . ($tel[UPTIME_TRAAG] > 0 ? ' (waarvan ' . $tel[UPTIME_TRAAG] . ' traag)' : '')];
    if ($tel[UPTIME_STORING] > 0) {
        $delen[] = $tel[UPTIME_STORING] . ' storing';
    }
    if ($tel[UPTIME_GEBLOKKEERD] > 0) {
        $delen[] = $tel[UPTIME_GEBLOKKEERD] . ' geblokkeerd';
    }
    if ($tel[UPTIME_ONBEKEND] > 0) {
        $delen[] = $tel[UPTIME_ONBEKEND] . ' onbekend';
    }
    $laatsteControleTekst = 'Laatste controle: ' . datumTijd($laatsteTijd) . ' - '
        . $n . ($n === 1 ? ' website' : ' websites') . ' gecontroleerd: ' . implode(', ', $delen) . '.';
}

if ($detail === null) {
    $tot24 = [];
    foreach ($sites as $id => $s) {
        $tot24[$id] = !empty($s['eerste_meting']) ? uptimeTotaal24Uur($pdo, $id) : null;
    }
    $stmt = $pdo->prepare("
        SELECT st.*, s.domein FROM uptime_storingen st JOIN sites s ON s.id = st.site_id
        WHERE s.categorie = ? ORDER BY st.begin DESC LIMIT 200
    ");
    $stmt->execute([$categorie]);
    $storingen = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("SELECT * FROM uptime_storingen WHERE site_id = ? ORDER BY begin DESC LIMIT 50");
    $stmt->execute([$detailId]);
    $storingen = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Metingen van de laatste 24 uur, voor de grafiek.
    $stmt = $pdo->prepare("SELECT tijdstip, status, responstijd_ms FROM uptime_metingen WHERE site_id = ? AND tijdstip >= ? ORDER BY tijdstip");
    $stmt->execute([$detailId, date('Y-m-d H:i:s', time() - 86400)]);
    $metingen24 = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // De laatste 90 dagen, voor de dagbalk.
    $stmt = $pdo->prepare("SELECT * FROM uptime_dagtotalen WHERE site_id = ? AND datum >= ?");
    $stmt->execute([$detailId, date('Y-m-d', time() - 89 * 86400)]);
    $dagen = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $dagen[$d['datum']] = $d;
    }
    $pct24 = uptimeTotaal24Uur($pdo, $detailId);
}

/**
 * Grafiek (SVG) van de responstijd over de laatste 24 uur. Een lijn per
 * aaneengesloten stuk met goede metingen; storingen als rode streepjes
 * onderaan. Elk punt heeft een tooltip.
 */
function responstijdGrafiek(array $metingen): string
{
    if (!$metingen) {
        return '<div class="leeg">Nog geen metingen in de laatste 24 uur.</div>';
    }
    $breedte = 900;
    $hoogte  = 200;
    $links   = 56;
    $rechts  = 10;
    $boven   = 10;
    $onder   = 34;
    $plotB   = $breedte - $links - $rechts;
    $plotH   = $hoogte - $boven - $onder;
    $eind    = time();
    $begin   = $eind - 86400;

    $max = 0;
    foreach ($metingen as $m) {
        if (uptimeIsGoed((int) $m['status']) && $m['responstijd_ms'] !== null) {
            $max = max($max, (int) $m['responstijd_ms']);
        }
    }
    // Een rond maximum voor de as: 500, 1000, 2000, 5000 ...
    $stap = 250;
    foreach ([250, 500, 1000, 2000, 2500, 5000, 10000, 20000] as $s) {
        $stap = $s;
        if ($max <= $s * 4) {
            break;
        }
    }
    $asMax = max($stap * 2, (int) ceil(max($max, 1) / $stap) * $stap);

    $x = function (int $t) use ($begin, $links, $plotB): float {
        return round($links + ($t - $begin) / 86400 * $plotB, 1);
    };
    $y = function (int $ms) use ($asMax, $boven, $plotH): float {
        return round($boven + $plotH - min($ms, $asMax) / $asMax * $plotH, 1);
    };

    $svg = '<svg class="grafiek" viewBox="0 0 ' . $breedte . ' ' . $hoogte . '" role="img" aria-label="Responstijd van de laatste 24 uur">';

    // Rasterlijnen en waarden op de y-as.
    for ($w = 0; $w <= $asMax; $w += $stap) {
        $yy = $y($w);
        $svg .= '<line x1="' . $links . '" x2="' . ($breedte - $rechts) . '" y1="' . $yy . '" y2="' . $yy . '" class="raster"/>'
            . '<text x="' . ($links - 6) . '" y="' . ($yy + 4) . '" text-anchor="end" class="as-tekst">' . h(number_format($w, 0, ',', '.')) . ' ms</text>';
    }
    // Tijden op de x-as, elke 3 uur.
    $eersteUur = (int) (ceil($begin / 10800) * 10800);
    for ($t = $eersteUur; $t <= $eind; $t += 10800) {
        $svg .= '<text x="' . $x($t) . '" y="' . ($hoogte - 12) . '" text-anchor="middle" class="as-tekst">' . date('H:i', $t) . '</text>';
    }

    // Lijnstukken: onderbroken bij een storing of een gat van meer dan 12 minuten.
    $stukken = [];
    $huidig  = [];
    $vorigeT = null;
    $punten  = '';
    $streepjes = '';
    foreach ($metingen as $m) {
        $t  = strtotime($m['tijdstip']);
        $st = (int) $m['status'];
        if (uptimeIsGoed($st) && $m['responstijd_ms'] !== null) {
            if ($vorigeT !== null && $t - $vorigeT > 720 && $huidig) {
                $stukken[] = $huidig;
                $huidig = [];
            }
            $huidig[] = $x($t) . ',' . $y((int) $m['responstijd_ms']);
            $punten .= '<circle cx="' . $x($t) . '" cy="' . $y((int) $m['responstijd_ms']) . '" r="5" class="punt"><title>'
                . date('H:i', $t) . ' - ' . h(msTekst($m['responstijd_ms'])) . ($st === UPTIME_TRAAG ? ' (traag)' : '') . '</title></circle>';
            $vorigeT = $t;
        } else {
            if ($huidig) {
                $stukken[] = $huidig;
                $huidig = [];
            }
            if ($st === UPTIME_STORING || $st === UPTIME_GEBLOKKEERD) {
                $info = uptimeStatusInfo($st);
                $streepjes .= '<rect x="' . ($x($t) - 2) . '" y="' . ($boven + $plotH + 2) . '" width="4" height="8" rx="1" class="'
                    . ($st === UPTIME_STORING ? 'streep-rood' : 'streep-geel') . '"><title>' . date('H:i', $t) . ' - ' . h($info['tekst']) . '</title></rect>';
            }
            $vorigeT = null;
        }
    }
    if ($huidig) {
        $stukken[] = $huidig;
    }
    foreach ($stukken as $stuk) {
        if (count($stuk) === 1) {
            [$px, $py] = explode(',', $stuk[0]);
            $svg .= '<circle cx="' . $px . '" cy="' . $py . '" r="2" class="lijn-punt"/>';
        } else {
            $svg .= '<polyline points="' . implode(' ', $stuk) . '" class="lijn"/>';
        }
    }

    return $svg . $streepjes . $punten . '</svg>';
}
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
<title>Uptime - <?php echo h($programmaNaam); ?></title>
<style>

body {
    margin: 20px;
    font-size: 13px;
    font-family: Arial, sans-serif;
}

header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 15px;
    gap: 10px;
    flex-wrap: wrap;
}

h1 {
    margin: 0 0 5px 0;
}

h2 {
    font-size: 16px;
    margin: 25px 0 10px 0;
}

.knop {
    display: inline-block;
    padding: 6px 12px;
    background: #333;
    color: white;
    text-decoration: none;
    border: none;
    border-radius: 4px;
    font-size: 13px;
    white-space: nowrap;
    cursor: pointer;
}

.knop:hover:not(:disabled) {
    background: #555;
}

.knop:disabled {
    background: transparent;
    color: var(--thema-uitleg-tekst);
    outline: 1px dashed var(--thema-invoer-rand);
    outline-offset: -1px;
    cursor: not-allowed;
}

.knop-klein {
    padding: 4px 9px;
}

/* Opslaan: blauw, zoals op de configuratiepagina. */
.knop.opslaan,
.knop.knop-blauw {
    background: #1f6fa8;
    color: white;
}

.knop.opslaan:hover,
.knop.knop-blauw:hover:not(:disabled) {
    background: #175a87;
}

/* Een knop waar je iets mee moet: geel met zwarte tekst. */
.knop.knop-geel:not(:disabled) {
    background: #f5c518;
    color: #000;
    font-weight: bold;
}

.knop.knop-geel:hover:not(:disabled) {
    background: #ddb012;
}

/* Rechtsboven: de versie van deze uitbreiding, of een knop als er een
   nieuwere versie is. */
.zelf-versie {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border: 1px solid var(--thema-rand);
    border-radius: 12px;
    font-size: 12px;
    color: var(--thema-uitleg-tekst);
    white-space: nowrap;
}

button.zelf-versie {
    background: transparent;
    font-family: inherit;
    cursor: pointer;
}

button.zelf-versie:hover:not(:disabled) {
    border-color: var(--thema-link);
    color: var(--thema-link);
}

button.zelf-versie:disabled {
    cursor: wait;
}

.knop.zelf-nieuw:not(:disabled) {
    background: #1f6fa8;
    color: white;
    font-weight: bold;
    box-shadow: 0 0 0 2px var(--thema-kader-bg), 0 0 0 4px #f5c518;
}

/* Tabbladen: het gekozen tabblad blauw met witte tekst. */
.tabbladen {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin: 20px 0 18px 0;
    padding: 8px 8px 0 8px;
    background: var(--thema-zebra);
    border: 1px solid var(--thema-rand);
    border-bottom: 4px solid #1f6fa8;
    border-radius: 8px 8px 0 0;
}

.tabblad {
    padding: 11px 20px;
    border: 1px solid var(--thema-rand);
    border-bottom: none;
    border-radius: 6px 6px 0 0;
    background: var(--thema-kader-bg);
    color: var(--thema-tekst);
    font-size: 15px;
    font-weight: bold;
    text-decoration: none;
}

.tabblad:hover:not(.actief) {
    border-color: #1f6fa8;
    color: var(--thema-link);
}

.tabblad.actief {
    background: #1f6fa8;
    border-color: #1f6fa8;
    color: #fff;
}

.categorie-schakelaar {
    display: flex;
    gap: 8px;
    margin-bottom: 15px;
    flex-wrap: wrap;
}

.categorie-tab {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    border-radius: 6px;
    text-decoration: none;
    color: var(--thema-tekst);
    background: var(--thema-badge-bg);
    border: 2px solid transparent;
    font-size: 14px;
}

.categorie-tab.actief {
    border-color: var(--thema-groen);
    font-weight: bold;
}

.categorie-aantal {
    display: inline-block;
    min-width: 20px;
    padding: 1px 6px;
    border-radius: 10px;
    background: var(--thema-rand);
    font-size: 12px;
    text-align: center;
}

.uitleg {
    margin-bottom: 15px;
    padding: 12px 15px;
    border: 1px solid var(--thema-rand);
    background: var(--thema-zebra);
    border-radius: 6px;
    line-height: 1.5;
}

.uitleg.waarschuwing {
    border: 2px solid #f5c518;
}

.uitleg.fout {
    border: 2px solid var(--thema-rood);
}

.werkbalk {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
    margin-bottom: 10px;
}

/* Instellingen en Help: rechts in de werkbalk. */
.werkbalk-rechts {
    display: flex;
    gap: 8px;
    margin-left: auto;
}

.paneel {
    margin-bottom: 15px;
    padding: 12px 15px;
    border: 1px solid var(--thema-rand);
    background: var(--thema-kader-bg);
    border-radius: 6px;
}

.paneel .regel {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    flex-wrap: wrap;
}

.paneel label {
    display: inline;
    font-weight: normal;
}

table {
    border-collapse: collapse;
    width: 100%;
    margin-bottom: 10px;
}

/* Kolomkoppen zoals op de monitorpagina en bij Updates: altijd donkergrijs
   met witte tekst, in het lichte en het donkere thema. */
th {
    background: #333;
    color: white;
    padding: 6px 4px;
    text-align: left;
    vertical-align: top;
    font-weight: bold;
}

td {
    padding: 5px 4px;
    border-bottom: 1px solid var(--thema-rand);
    vertical-align: top;
}

tr.gedimd td {
    opacity: 0.55;
}

td.getal, th.getal {
    text-align: right;
    white-space: nowrap;
}

/* De kolom Actie: duidelijk los van het aantal storingen ervoor. */
td.actie, th.actie {
    padding-left: 28px;
    white-space: nowrap;
}

tr.gedimd td.actie {
    opacity: 1;
}

.actie-knoppen {
    display: inline-flex;
    gap: 4px;
}

/* Knoppen met alleen een symbool, zoals op een recorder. De vormen zijn
   met CSS getekend: tekens als ⏸ en ⏹ verschillen te veel per lettertype. */
.knop.knop-symbool {
    width: 30px;
    height: 26px;
    padding: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.knop-symbool-leeg {
    display: inline-block;
    width: 30px;
}

.sym {
    display: inline-block;
    vertical-align: middle;
}

.sym-play {
    width: 0;
    height: 0;
    border-top: 6px solid transparent;
    border-bottom: 6px solid transparent;
    border-left: 10px solid currentColor;
    margin-left: 2px;
}

.sym-pauze {
    width: 10px;
    height: 11px;
    border-left: 3.5px solid currentColor;
    border-right: 3.5px solid currentColor;
    box-sizing: border-box;
}

.sym-stop {
    width: 10px;
    height: 10px;
    background: currentColor;
    border-radius: 1px;
}

.sym-reset {
    font-size: 16px;
    line-height: 1;
    font-weight: bold;
}

/* In gewone tekst (kolom Nu) iets kleiner. */
.klein .sym-pauze {
    width: 8px;
    height: 9px;
    border-left-width: 3px;
    border-right-width: 3px;
}

.klein .sym-stop {
    width: 8px;
    height: 8px;
}

.pauze-keuzes {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 14px;
}

/* Bevestigen van iets wat niet terug te draaien is: rood. */
.knop.knop-rood:not(:disabled) {
    background: #c0392b;
    color: white;
    font-weight: bold;
}

.knop.knop-rood:hover:not(:disabled) {
    background: #a5281b;
}

select,
input[type="number"],
input[type="text"] {
    background: var(--thema-invoer-bg);
    color: var(--thema-invoer-tekst);
    border: 1px solid var(--thema-invoer-rand);
    border-radius: 4px;
    padding: 3px 4px;
}

input[type="number"] {
    width: 60px;
}

input[type="text"] {
    width: 320px;
    max-width: 100%;
}

.klein {
    color: var(--thema-uitleg-tekst);
}

.groen {
    color: var(--thema-groen);
}

.rood {
    color: var(--thema-rood);
}

.geel {
    color: var(--thema-geel);
}

.leeg {
    padding: 15px;
    color: var(--thema-uitleg-tekst);
    border: 1px dashed var(--thema-rand);
    border-radius: 6px;
}

/* Kaartjes met de cijfers van één site. */
.kaartjes {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 15px;
}

.kaartje {
    min-width: 120px;
    padding: 10px 14px;
    border: 1px solid var(--thema-rand);
    border-radius: 6px;
    background: var(--thema-kader-bg);
}

.kaartje .label {
    font-size: 12px;
    color: var(--thema-uitleg-tekst);
    margin-bottom: 4px;
}

.kaartje .waarde {
    font-size: 20px;
    font-weight: bold;
}

/* De toelichting onder "Storing" in het kaartje Nu: gewoon klein. */
.kaartje .waarde .klein {
    font-size: 12px;
    font-weight: normal;
}

/* Grafiek van de responstijd. */
.grafiek-kader {
    padding: 10px;
    border: 1px solid var(--thema-rand);
    border-radius: 6px;
    background: var(--thema-kader-bg);
    margin-bottom: 15px;
}

.grafiek {
    width: 100%;
    height: auto;
    display: block;
}

.grafiek .raster {
    stroke: var(--thema-rand);
    stroke-width: 1;
}

.grafiek .as-tekst {
    fill: var(--thema-uitleg-tekst);
    font-size: 11px;
    font-family: Arial, sans-serif;
}

.grafiek .lijn {
    fill: none;
    stroke: var(--thema-link);
    stroke-width: 2;
    stroke-linejoin: round;
    stroke-linecap: round;
}

.grafiek .lijn-punt {
    fill: var(--thema-link);
}

/* Onzichtbare, ruime doelen voor de tooltip per meting. */
.grafiek .punt {
    fill: transparent;
}

.grafiek .punt:hover {
    fill: var(--thema-link);
    fill-opacity: 0.35;
}

.grafiek .streep-rood {
    fill: var(--thema-rood);
}

.grafiek .streep-geel {
    fill: var(--thema-geel);
}

/* De laatste 90 dagen als balk: één vakje per dag. */
.dagbalk {
    display: flex;
    gap: 2px;
    margin: 6px 0 4px 0;
}

.dagbalk span {
    flex: 1;
    height: 28px;
    border-radius: 2px;
    background: var(--thema-rand);
}

.dagbalk span.groen { background: var(--thema-groen); }
.dagbalk span.geel  { background: var(--thema-geel); }
.dagbalk span.rood  { background: var(--thema-rood); }

.dagbalk-as {
    display: flex;
    justify-content: space-between;
    font-size: 12px;
    color: var(--thema-uitleg-tekst);
    margin-bottom: 15px;
}

.cron-tabel td code {
    word-break: break-all;
}

#ua-uitkomst table {
    margin-top: 10px;
}

/* Eigen venster voor vragen en meldingen (zie toonDialoog()). */
.dialoog {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(0, 0, 0, 0.55);
}

.dialoog[hidden] {
    display: none;
}

.dialoog-venster {
    max-width: 560px;
    width: 100%;
    max-height: 85vh;
    overflow-y: auto;
    padding: 20px 22px;
    border: 1px solid var(--thema-rand);
    border-radius: 8px;
    background: var(--thema-kader-bg);
    color: var(--thema-tekst);
    box-shadow: 0 8px 30px rgba(0, 0, 0, 0.4);
}

.dialoog-tekst {
    font-size: 14px;
    line-height: 1.5;
    white-space: pre-line;
}

.dialoog-knoppen {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 18px;
}

.dialoog-knoppen .knop {
    padding: 8px 18px;
    font-size: 14px;
}

</style>
<?php include MONITOR_MAP . '/responsive_stijlen.php'; ?>
</head>
<body>
<header>
    <div>
        <h1>⏱️ Uptime<?php echo $detail !== null ? ': ' . h($detail['domein']) : ''; ?></h1>
        <div class="klein">Controle of de websites nog online en bereikbaar zijn.<?php echo hulpIcoon('uptime', 'Hoe de uptime-controle werkt: wat er gemeten wordt, wanneer iets een storing is, en wat je op deze pagina ziet.'); ?></div>
    </div>
    <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap; justify-content: flex-end;">
        <button type="button" id="zelf-versie" class="zelf-versie" onclick="zelfControleNu(this)" title="Versie van de uitbreiding Uptime. Klik om na te gaan of er een nieuwere versie is.">Versie <?php echo h(UPTIME_UITBREIDING_VERSIE); ?></button>
        <button type="button" class="knop" onclick="history.back()" style="padding: 8px 12px;" title="Eén stap terug">←</button>
        <?php if ($detail !== null): ?>
        <a class="knop" href="<?php echo uptimePaginaUrl(['site_id' => null]); ?>">Naar het overzicht</a>
        <?php endif; ?>
        <a class="knop" href="<?php echo MONITOR_URL; ?>index.php?categorie=<?php echo urlencode($categorie); ?>">Terug naar monitor</a>
    </div>
</header>

<?php if ($verouderd): ?>
<div class="uitleg waarschuwing">⚠️ <?php if ($laatsteRun === ''): ?>De uptime-controle heeft nog niet gedraaid.<?php else: ?>De laatste volledige uptime-controle was op <strong><?php echo h(datumTijd($laatsteRun)); ?></strong>; dat is te lang geleden.<?php endif; ?>
    Stel een cronjob in die elke 5 minuten draait (zie <a href="#" onclick="toonInstellingen(); return false;">Instellingen</a>), anders worden storingen niet opgemerkt.<?php echo hulpIcoon('uptime-cron', 'De cronjob voert elke 5 minuten de controle uit. Zonder cronjob wordt er niet gemeten.'); ?></div>
<?php endif; ?>

<?php if ($detail === null && $aantalGeblokkeerd > 0): ?>
<div class="uitleg waarschuwing">⚠️ <?php echo $aantalGeblokkeerd; ?> site(s) houden de monitor tegen met een firewall of beveiligingsdienst. Dat is geen storing, maar zo kan de monitor die site(s) niet controleren. Zet het IP-adres van de monitorserver op de uitzonderingslijst van die site(s), bijvoorbeeld in Admin Tools.<?php echo hulpIcoon('uptime-geblokkeerd', 'Wat Geblokkeerd betekent en hoe je de monitor op een uitzonderingslijst zet.'); ?></div>
<?php endif; ?>

<?php if ($detailId > 0 && $detail === null): ?>
<div class="uitleg fout">Deze site bestaat niet (meer) in de monitor.</div>
<?php endif; ?>

<?php if ($detail === null): ?>
<div class="categorie-schakelaar">
    <a href="<?php echo uptimePaginaUrl(['categorie' => 'eigen']); ?>" class="categorie-tab<?php echo $categorie === 'eigen' ? ' actief' : ''; ?>">
        🏠 Eigen websites <span class="categorie-aantal"><?php echo $aantalEigen; ?></span>
    </a>
    <a href="<?php echo uptimePaginaUrl(['categorie' => 'anderen']); ?>" class="categorie-tab<?php echo $categorie === 'anderen' ? ' actief' : ''; ?>">
        👥 Websites van anderen <span class="categorie-aantal"><?php echo $aantalAnderen; ?></span>
    </a>
</div>
<?php endif; ?>

<div class="werkbalk">
    <span id="voortgang-tekst" class="klein"><?php echo h($laatsteControleTekst); ?></span>
    <div class="werkbalk-rechts">
        <button type="button" class="knop" onclick="toonInstellingen()"><span class="icoon-glyph">⚙️</span> Instellingen</button>
        <a class="knop" href="help.php" title="De volledige uitleg bij de uitbreiding Uptime"><span class="icoon-glyph">❓</span> Help</a>
    </div>
</div>

<div class="paneel" id="instellingen" style="display: none;">
    <div class="regel">
        <label><strong>Hoe stelt de monitor zich voor?</strong></label>
        <?php echo hulpIcoon('uptime-useragent', 'De user-agent is de naam waarmee de monitor zich bij elke site meldt. De eigen naam is eerlijk en herkenbaar; de browsernaam is gelijk aan die van de dagelijkse controle.'); ?>
    </div>
    <div class="regel">
        <input type="radio" name="inst-useragent" id="inst-ua-eigen" value="eigen" <?php echo $inst['useragent'] === 'eigen' ? 'checked' : ''; ?>>
        <label for="inst-ua-eigen">Met een <strong>eigen, herkenbare naam</strong> als monitor (aanbevolen)</label>
    </div>
    <div class="regel">
        <input type="radio" name="inst-useragent" id="inst-ua-browser" value="browser" <?php echo $inst['useragent'] === 'browser' ? 'checked' : ''; ?>>
        <label for="inst-ua-browser">Als <strong>browser</strong>, net als de dagelijkse controle van de monitor</label>
    </div>
    <div class="regel">
        <button type="button" class="knop knop-klein" id="knop-ua-test" onclick="vergelijkUserAgents()"><span class="icoon-glyph">🧪</span> Beide vergelijken op alle sites</button>
        <span class="klein">Vraagt elke site één keer op met beide namen en zet de uitkomsten naast elkaar. Er wordt niets opgeslagen.</span>
    </div>
    <div id="ua-uitkomst"></div>
    <hr style="border: none; border-top: 1px solid var(--thema-rand); margin: 12px 0;">
    <div class="regel">
        <label for="inst-traag">Een site is <strong>traag</strong> als het antwoord langer duurt dan</label>
        <input type="number" id="inst-traag" min="1" max="30" value="<?php echo (int) $inst['traag_sec']; ?>">
        <label>seconden (traag telt niet als storing)</label>
    </div>
    <div class="regel">
        <label for="inst-drempel">Een <strong>storing</strong> melden na</label>
        <select id="inst-drempel">
            <?php foreach ([1 => '1 mislukte controle (na de herhaling binnen dezelfde controle)', 2 => '2 mislukte controles op rij (ongeveer 5 minuten later)', 3 => '3 mislukte controles op rij (ongeveer 10 minuten later)'] as $w => $label): ?>
            <option value="<?php echo $w; ?>" <?php echo $inst['drempel'] === $w ? 'selected' : ''; ?>><?php echo h($label); ?></option>
            <?php endforeach; ?>
        </select>
        <?php echo hulpIcoon('uptime-storingen', 'Elke mislukte meting wordt binnen dezelfde controle na 20 seconden herhaald. Pas daarna telt hij. Hier kies je hoeveel controles op rij moeten mislukken voordat er een storing wordt gemeld.'); ?>
    </div>
    <div class="regel">
        <label for="inst-bewaar">Losse metingen bewaren gedurende</label>
        <input type="number" id="inst-bewaar" min="30" max="730" value="<?php echo (int) $inst['bewaar_dagen']; ?>">
        <label>dagen (storingen en dagtotalen blijven altijd bewaard)</label>
        <?php echo hulpIcoon('uptime-bewaren', 'Hoeveel ruimte de metingen in de database innemen, en wat er bewaard blijft na de bewaartermijn.'); ?>
    </div>
    <div class="regel">
        <input type="checkbox" id="inst-mail" <?php echo $inst['mail'] ? 'checked' : ''; ?>>
        <label for="inst-mail">Een <strong>e-mail</strong> sturen bij een storing (naar het adres bij Configuratie &gt; E-mail)</label>
    </div>
    <div class="regel">
        <input type="checkbox" id="inst-mail-herstel" <?php echo $inst['mail_herstel'] ? 'checked' : ''; ?>>
        <label for="inst-mail-herstel">Ook een e-mail sturen als de site <strong>weer online</strong> is</label>
    </div>
    <div class="regel">
        <input type="checkbox" id="inst-mail-anderen" <?php echo $inst['mail_anderen'] ? 'checked' : ''; ?>>
        <label for="inst-mail-anderen">Ook e-mails sturen voor <strong>websites van anderen</strong></label>
    </div>
    <div class="regel">
        <button type="button" class="knop opslaan" onclick="slaInstellingenOp()">Opslaan</button>
    </div>
    <hr style="border: none; border-top: 1px solid var(--thema-rand); margin: 12px 0;">
    <div class="regel">
        <label><strong>Cronjob</strong></label>
        <?php echo hulpIcoon('uptime-cron', 'De cronjob voert elke 5 minuten de controle uit, met dezelfde geheime cron-code als de gewone cronjob van de monitor.'); ?>
    </div>
    <p class="klein" style="margin: 0 0 8px 0;">Laat een cronjob <strong>elke 5 minuten</strong> een van deze opdrachten uitvoeren. Ze bevatten de huidige cron-beveiligingscode al (Configuratie); kies er één. Als schema: minuut <code>*/5</code>, uur, dag, maand en weekdag <code>*</code>.</p>
    <table class="cron-tabel">
        <tr><th>Soort</th><th>Opdracht</th><th style="width: 40px;"></th></tr>
        <?php foreach ($cronOpdrachten as $soort => $opdracht): ?>
        <tr>
            <td><?php echo h($soort); ?></td>
            <td><code><?php echo h($opdracht); ?></code></td>
            <td><button type="button" class="knop knop-klein" data-opdracht="<?php echo h($opdracht); ?>" onclick="kopieerOpdracht(this)" title="Kopiëren">📋</button></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php if ($cronCode === '' || $monitorUrl === ''): ?>
    <p class="geel" style="margin: 6px 0 0 0;">⚠️ <?php echo $cronCode === '' ? 'Er is nog geen cron-beveiligingscode ingesteld' : 'Het pad naar de monitorsite is nog niet ingesteld'; ?> bij Configuratie. Vul die eerst in; daarna staan de opdrachten hier compleet.</p>
    <?php endif; ?>
</div>

<?php if ($detail === null): ?>

<nav class="tabbladen">
    <a class="tabblad<?php echo $tab === 'overzicht' ? ' actief' : ''; ?>" href="<?php echo uptimePaginaUrl(['tab' => 'overzicht']); ?>">📊 Overzicht</a>
    <a class="tabblad<?php echo $tab === 'storingen' ? ' actief' : ''; ?>" href="<?php echo uptimePaginaUrl(['tab' => 'storingen']); ?>">🔴 Storingen<?php echo $aantalStoring > 0 ? ' (' . $aantalStoring . ' nu)' : ''; ?></a>
</nav>

<?php if ($tab === 'overzicht'): ?>

<?php if (!$sites): ?>
<div class="leeg">Er staan geen sites in deze categorie.</div>
<?php else: ?>
<table class="responsive-tabel">
<tr>
    <th>Website</th>
    <th>Nu<?php echo hulpIcoon('uptime-meten', 'Online, Traag, Storing of Geblokkeerd: de uitkomst van de laatste controle.'); ?></th>
    <th class="getal">Responstijd</th>
    <th class="getal">24 uur</th>
    <th class="getal">7 dagen</th>
    <th class="getal">30 dagen</th>
    <th class="getal">1 jaar</th>
    <th class="getal">Storingen<br><span style="font-weight: normal;">30 dagen</span></th>
    <th class="actie">Actie<?php echo hulpIcoon('uptime-actie', 'De knoppen zoals op een recorder. ▶ Start: de meting (weer) aanzetten en meteen één keer meten. ❚❚ Pauze: tijdelijk niet meten, 1 uur tot 3 dagen; daarna gaat de meting vanzelf verder. ■ Stop: niet meer meten, tot je zelf weer op start drukt. ↺ Reset: alle metingen, percentages en storingen van de site wissen. Bij pauze en stop blijft de historie bewaard en worden er geen e-mails verstuurd.'); ?></th>
</tr>
<?php foreach ($sites as $id => $s): ?>
<?php $aan = uptimeSiteStand($s) === 'meet'; ?>
<tr class="<?php echo $aan ? '' : 'gedimd'; ?>">
    <td data-label="Website"><a href="<?php echo uptimePaginaUrl(['site_id' => $id, 'tab' => null]); ?>"><?php echo h($s['domein']); ?></a><?php echo $s['trefwoord'] !== '' ? ' <span class="klein" title="Er wordt gecontroleerd of dit trefwoord op de pagina staat">🔎</span>' : ''; ?></td>
    <td data-label="Nu"><?php echo nuCel($s, $verouderd); ?></td>
    <td data-label="Responstijd" class="getal"><?php echo $aan && uptimeIsGoed((int) $s['status']) ? h(msTekst($s['laatste_ms'])) : '–'; ?></td>
    <td data-label="24 uur" class="getal"><?php echo pctCel($tot24[$id] ?? null, $s['eerste_meting'], 1); ?></td>
    <td data-label="7 dagen" class="getal"><?php echo pctCel($tot7[$id]['pct'] ?? null, $s['eerste_meting'], 7); ?></td>
    <td data-label="30 dagen" class="getal"><?php echo pctCel($tot30[$id]['pct'] ?? null, $s['eerste_meting'], 30); ?></td>
    <td data-label="1 jaar" class="getal"><?php echo pctCel($tot365[$id]['pct'] ?? null, $s['eerste_meting'], 365); ?></td>
    <td data-label="Storingen (30 d)" class="getal"><?php $n = (int) ($tot30[$id]['storingen'] ?? 0); echo $n > 0 ? '<span class="rood">' . $n . '</span>' : '<span class="klein">0</span>'; ?></td>
    <td data-label="Actie" class="actie"><?php echo actieKnoppen($s, $id); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php else: ?>

<?php if (!$storingen): ?>
<div class="leeg">Er zijn nog geen storingen geweest bij de sites in deze categorie.</div>
<?php else: ?>
<table class="responsive-tabel">
<tr>
    <th>Website</th>
    <th>Begin</th>
    <th>Einde</th>
    <th>Duur</th>
    <th>Oorzaak</th>
</tr>
<?php foreach ($storingen as $st): ?>
<tr>
    <td data-label="Website"><a href="<?php echo uptimePaginaUrl(['site_id' => (int) $st['site_id'], 'tab' => null]); ?>"><?php echo h($st['domein']); ?></a></td>
    <td data-label="Begin"><?php echo h(datumTijd($st['begin'])); ?></td>
    <td data-label="Einde"><?php echo $st['einde'] ? h(datumTijd($st['einde'])) : '<span class="rood"><strong>Nog bezig</strong></span>'; ?></td>
    <td data-label="Duur"><?php echo h(uptimeDuurTekst(($st['einde'] ? strtotime($st['einde']) : time()) - strtotime($st['begin']))); ?></td>
    <td data-label="Oorzaak"><?php echo h($st['oorzaak']); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php endif; ?>

<?php elseif ($detail !== null): ?>
<?php
$aan  = uptimeSiteStand($detail) === 'meet';
$id   = $detailId;
$gem  = $tot30[$id]['gem_ms'] ?? null;
?>
<div class="kaartjes">
    <div class="kaartje"><div class="label">Nu</div><div class="waarde" style="font-size: 16px;"><?php echo nuCel($detail, $verouderd); ?></div></div>
    <div class="kaartje"><div class="label">24 uur</div><div class="waarde"><?php echo pctCel($pct24, $detail['eerste_meting'], 1); ?></div></div>
    <div class="kaartje"><div class="label">7 dagen</div><div class="waarde"><?php echo pctCel($tot7[$id]['pct'] ?? null, $detail['eerste_meting'], 7); ?></div></div>
    <div class="kaartje"><div class="label">30 dagen</div><div class="waarde"><?php echo pctCel($tot30[$id]['pct'] ?? null, $detail['eerste_meting'], 30); ?></div></div>
    <div class="kaartje"><div class="label">1 jaar</div><div class="waarde"><?php echo pctCel($tot365[$id]['pct'] ?? null, $detail['eerste_meting'], 365); ?></div></div>
    <div class="kaartje"><div class="label">Gem. responstijd (30 d)</div><div class="waarde"><?php echo h(msTekst($gem)); ?></div></div>
</div>

<div class="paneel">
    <div class="regel">
        <label><strong>Meting:</strong></label>
        <?php echo actieKnoppen($detail, $id); ?>
        <span class="klein"><?php echo ['meet' => 'loopt', 'pauze' => 'gepauzeerd ' . h(uptimePauzeTotTekst((string) $detail['pauze_tot'])), 'stop' => 'gestopt'][uptimeSiteStand($detail)]; ?></span>
        <?php echo hulpIcoon('uptime-actie', 'Start, pauze, stop en reset, net als in de kolom Actie van het overzicht. Ga met de muis op een knop staan voor wat hij doet.'); ?>
    </div>
    <div class="regel">
        <label for="site-trefwoord"><strong>Trefwoord</strong> dat altijd op de homepage staat (leeg = niet controleren):</label>
        <input type="text" id="site-trefwoord" maxlength="255" value="<?php echo h($detail['trefwoord']); ?>">
        <button type="button" class="knop opslaan knop-klein" onclick="slaTrefwoordOp(<?php echo $id; ?>)">Opslaan</button>
        <?php echo hulpIcoon('uptime-trefwoord', 'Met een trefwoord telt een pagina pas als online als dat woord erop staat. Zo valt ook een foutpagina op die toch de code 200 (in orde) teruggeeft.'); ?>
    </div>
    <div class="klein">Gecontroleerd adres: <?php echo h(bepaalSiteUrl($detail)); ?></div>
</div>

<h2>Responstijd, laatste 24 uur</h2>
<div class="grafiek-kader"><?php echo responstijdGrafiek($metingen24); ?></div>

<h2>Laatste 90 dagen</h2>
<div class="dagbalk">
<?php for ($i = 89; $i >= 0; $i--):
    $datum = date('Y-m-d', time() - $i * 86400);
    $d = $dagen[$datum] ?? null;
    $pct = $d ? uptimePercentage((int) $d['metingen'], (int) $d['storing'], (int) $d['geblokkeerd'] + (int) $d['onbekend']) : null;
    $titel = date('d-m-Y', strtotime($datum)) . ': ' . ($pct === null ? 'geen metingen' : uptimeToonPercentage($pct) . ((int) $d['storing'] > 0 ? ', ' . (int) $d['storing'] . ' mislukte meting(en)' : ''));
?>
    <span class="<?php echo $pct === null ? '' : uptimePercentageKlasse($pct); ?>" title="<?php echo h($titel); ?>"></span>
<?php endfor; ?>
</div>
<div class="dagbalk-as"><span><?php echo date('d-m-Y', time() - 89 * 86400); ?></span><span>vandaag</span></div>

<h2>Storingen</h2>
<?php if (!$storingen): ?>
<div class="leeg">Er zijn nog geen storingen geweest bij deze site.</div>
<?php else: ?>
<table class="responsive-tabel">
<tr>
    <th>Begin</th>
    <th>Einde</th>
    <th>Duur</th>
    <th>Oorzaak</th>
</tr>
<?php foreach ($storingen as $st): ?>
<tr>
    <td data-label="Begin"><?php echo h(datumTijd($st['begin'])); ?></td>
    <td data-label="Einde"><?php echo $st['einde'] ? h(datumTijd($st['einde'])) : '<span class="rood"><strong>Nog bezig</strong></span>'; ?></td>
    <td data-label="Duur"><?php echo h(uptimeDuurTekst(($st['einde'] ? strtotime($st['einde']) : time()) - strtotime($st['begin']))); ?></td>
    <td data-label="Oorzaak"><?php echo h($st['oorzaak']); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php endif; ?>

<div id="dialoog" class="dialoog" hidden>
    <div class="dialoog-venster" role="dialog" aria-modal="true">
        <div id="dialoog-tekst" class="dialoog-tekst"></div>
        <div class="dialoog-knoppen">
            <button type="button" class="knop" id="dialoog-annuleer">Annuleren</button>
            <button type="button" class="knop knop-blauw" id="dialoog-ok">OK</button>
        </div>
    </div>
</div>

<div id="pauze-dialoog" class="dialoog" hidden>
    <div class="dialoog-venster" role="dialog" aria-modal="true">
        <div id="pauze-tekst" class="dialoog-tekst"></div>
        <div class="pauze-keuzes">
            <button type="button" class="knop knop-blauw" data-uren="1">1 uur</button>
            <button type="button" class="knop knop-blauw" data-uren="4">4 uur</button>
            <button type="button" class="knop knop-blauw" data-uren="24">24 uur</button>
            <button type="button" class="knop knop-blauw" data-uren="72">3 dagen</button>
        </div>
        <div class="dialoog-knoppen">
            <button type="button" class="knop" id="pauze-annuleer">Annuleren</button>
        </div>
    </div>
</div>

<script>
var CSRF = <?php echo json_encode(haalCsrfToken()); ?>;
var CATEGORIE = <?php echo json_encode($categorie); ?>;

// Pakt de velden in als één base64-veld "pb" (wordt in sessie_start.php
// weer uitgepakt), net als op de andere pagina's: zo weigert de firewall
// van de hostingpartij het verzoek niet om de inhoud.
function ingepakteBody(velden) {
    var bytes = new TextEncoder().encode(velden.toString());
    var binair = '';
    for (var i = 0; i < bytes.length; i++) {
        binair += String.fromCharCode(bytes[i]);
    }
    return 'pb=' + encodeURIComponent(btoa(binair));
}

function stuur(actie, gegevens) {
    var velden = new URLSearchParams();
    velden.append('actie', actie);
    velden.append('csrf_token', CSRF);
    Object.keys(gegevens || {}).forEach(function (k) { velden.append(k, gegevens[k]); });
    return fetch('uptime_actie.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: ingepakteBody(velden),
        cache: 'no-store',
        credentials: 'same-origin'
    })
        .then(function (r) { return r.text(); })
        .then(function (tekst) {
            try {
                return JSON.parse(tekst);
            } catch (e) {
                return { succes: false, foutmelding: 'Onverwacht antwoord van de monitor: ' + tekst.substring(0, 200) };
            }
        })
        .catch(function (e) { return { succes: false, foutmelding: 'Verbinding met de monitor mislukt: ' + e }; });
}

function escape(tekst) {
    var div = document.createElement('div');
    div.textContent = tekst == null ? '' : String(tekst);
    return div.innerHTML;
}

function toonInstellingen() {
    var paneel = document.getElementById('instellingen');
    paneel.style.display = paneel.style.display === 'block' ? 'none' : 'block';
    if (paneel.style.display === 'block') {
        paneel.scrollIntoView({ block: 'nearest' });
    }
}

// ------------------------------------------------------------------
// Instellingen
// ------------------------------------------------------------------

// Alle historie van één site wissen, na een duidelijke waarschuwing.
async function wisHistorie(knop, siteId, domein) {
    var tekst = '⚠️ Reset: alle uptime-historie van ' + domein + ' wissen?\n\n'
        + 'Hiermee worden ALLE metingen, de percentages (24 uur, 7 dagen, 30 dagen en 1 jaar), de grafiek en de lijst met storingen '
        + 'van deze site definitief verwijderd. Dit kan niet ongedaan worden gemaakt.\n\n'
        + 'Of de site gemeten, gepauzeerd of gestopt is, blijft zoals het is. Bij de volgende meting begint de telling opnieuw, alsof de site net is toegevoegd.';
    if (!await bevestigGevaarlijk(tekst, 'Ja, alle historie wissen')) {
        return;
    }
    knop.disabled = true;
    var r = await stuur('wis_historie', { site_id: siteId });
    if (!r.succes) {
        knop.disabled = false;
        await meld(r.foutmelding || 'Wissen mislukt.');
        return;
    }
    await meld('✅ De historie van ' + domein + ' is gewist.');
    location.reload();
}

// Kopieert een cronjob-opdracht; lukt dat niet, dan verschijnt hij om zelf te selecteren.
function kopieerOpdracht(knop) {
    var tekst = knop.dataset.opdracht;
    if (!navigator.clipboard) {
        prompt('Kopiëren via de knop is hier niet mogelijk. Selecteer en kopieer de opdracht hieronder:', tekst);
        return;
    }
    navigator.clipboard.writeText(tekst).then(function () {
        knop.textContent = '✅';
        knop.disabled = true;
        setTimeout(function () {
            knop.textContent = '📋';
            knop.disabled = false;
        }, 1500);
    }).catch(function () {
        prompt('Kopiëren is niet gelukt. Selecteer en kopieer de opdracht hieronder:', tekst);
    });
}

async function slaInstellingenOp() {
    var ua = document.querySelector('input[name="inst-useragent"]:checked');
    var r = await stuur('instellingen', {
        useragent: ua ? ua.value : 'eigen',
        traag_sec: document.getElementById('inst-traag').value,
        drempel: document.getElementById('inst-drempel').value,
        bewaar_dagen: document.getElementById('inst-bewaar').value,
        mail: document.getElementById('inst-mail').checked ? 1 : 0,
        mail_herstel: document.getElementById('inst-mail-herstel').checked ? 1 : 0,
        mail_anderen: document.getElementById('inst-mail-anderen').checked ? 1 : 0
    });
    await meld(r.succes ? '✅ Opgeslagen.' : (r.foutmelding || 'Opslaan mislukt.'));
    if (r.succes) {
        location.reload();
    }
}

// Vraagt hoe lang de pauze duurt; geeft het aantal uren, of null bij Annuleren.
function kiesPauze(domein) {
    return new Promise(function (klaar) {
        var blok = document.getElementById('pauze-dialoog');
        document.getElementById('pauze-tekst').textContent = 'Hoe lang de meting van ' + domein + ' pauzeren?\n\n'
            + 'Tijdens de pauze wordt de site niet gemeten en komen er geen e-mails. Daarna gaat de meting vanzelf verder. '
            + 'De historie blijft bewaard.';
        var knoppen = blok.querySelectorAll('[data-uren]');
        var annuleer = document.getElementById('pauze-annuleer');
        function sluit(waarde) {
            blok.hidden = true;
            knoppen.forEach(function (k) { k.onclick = null; });
            annuleer.onclick = null;
            document.removeEventListener('keydown', toets, true);
            klaar(waarde);
        }
        function toets(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                sluit(null);
            }
        }
        knoppen.forEach(function (k) { k.onclick = function () { sluit(parseInt(k.dataset.uren, 10)); }; });
        annuleer.onclick = function () { sluit(null); };
        document.addEventListener('keydown', toets, true);
        blok.hidden = false;
        annuleer.focus();
    });
}

// ▶ start (en meet meteen één keer), ⏸ pauze of ⏹ stop voor één site.
async function zetStand(knop, siteId, domein, stand) {
    var gegevens = { site_id: siteId, stand: stand };
    if (stand === 'pauze') {
        var uren = await kiesPauze(domein);
        if (!uren) {
            return;
        }
        gegevens.uren = uren;
    } else if (stand === 'stop') {
        if (!await bevestig('De meting van ' + domein + ' stoppen?\n\n'
            + 'De site wordt niet meer gemeten en er komen geen e-mails meer, tot je zelf weer op start (▶) drukt. '
            + 'Een lopende storing wordt afgesloten. De historie blijft bewaard.', 'Stoppen')) {
            return;
        }
    }
    knop.closest('.actie-knoppen').querySelectorAll('button').forEach(function (k) { k.disabled = true; });
    if (stand === 'meet') {
        knop.title = 'Bezig met meten…';
    }
    var r = await stuur('stand', gegevens);
    if (!r.succes) {
        knop.closest('.actie-knoppen').querySelectorAll('button').forEach(function (k) { k.disabled = false; });
        await meld(r.foutmelding || 'Opslaan mislukt.');
        return;
    }
    location.reload();
}

async function slaTrefwoordOp(siteId) {
    var r = await stuur('site', { site_id: siteId, trefwoord: document.getElementById('site-trefwoord').value });
    await meld(r.succes ? '✅ Opgeslagen. Het trefwoord telt mee vanaf de volgende controle.' : (r.foutmelding || 'Opslaan mislukt.'));
}

async function vergelijkUserAgents() {
    var knop = document.getElementById('knop-ua-test');
    var plek = document.getElementById('ua-uitkomst');
    knop.disabled = true;
    plek.innerHTML = '<p class="klein">⏳ Bezig: elke site wordt twee keer opgevraagd. Dat kan een minuut duren…</p>';
    var r = await stuur('useragent_test', {});
    knop.disabled = false;
    if (!r.succes) {
        plek.innerHTML = '<p class="rood">❌ ' + escape(r.foutmelding) + '</p>';
        return;
    }
    var verschil = 0;
    var html = '<table class="responsive-tabel"><tr><th>Website</th><th>Eigen naam</th><th>Als browser</th><th>Zelfde uitkomst</th></tr>';
    r.rijen.forEach(function (rij) {
        if (!rij.gelijk) {
            verschil++;
        }
        var cel = function (u) {
            return '<span class="' + escape(u.klasse) + '">' + escape(u.tekst) + '</span>' + (u.detail ? '<div class="klein">' + escape(u.detail) + '</div>' : '');
        };
        html += '<tr><td data-label="Website">' + escape(rij.domein) + '</td>'
            + '<td data-label="Eigen naam">' + cel(rij.eigen) + '</td>'
            + '<td data-label="Als browser">' + cel(rij.browser) + '</td>'
            + '<td data-label="Zelfde uitkomst">' + (rij.gelijk ? '<span class="groen">✅ Ja</span>' : '<span class="rood"><strong>❌ Nee</strong></span>') + '</td></tr>';
    });
    html += '</table>';
    var conclusie = verschil === 0
        ? '<p class="groen"><strong>✅ Op alle sites is de uitkomst met beide namen gelijk.</strong> De eigen naam kan dus veilig gebruikt worden.</p>'
        : '<p class="rood"><strong>Op ' + verschil + ' site(s) verschilt de uitkomst.</strong> Zet de monitor daar op de uitzonderingslijst, of kies (voorlopig) voor de browsernaam.</p>';
    plek.innerHTML = conclusie + html;
}

// ------------------------------------------------------------------
// Eigen vensters voor vragen en meldingen
// ------------------------------------------------------------------
// In plaats van confirm() en alert() van de browser: die kan een browser
// stilletjes blokkeren, waarna een knop niets lijkt te doen.
// Soort "gevaarlijk": een rode knop, en Annuleren heeft de focus, zodat
// een Enter per ongeluk niets wist.
function toonDialoog(tekst, soort, okTekst) {
    return new Promise(function (klaar) {
        var blok     = document.getElementById('dialoog');
        var ok       = document.getElementById('dialoog-ok');
        var annuleer = document.getElementById('dialoog-annuleer');
        document.getElementById('dialoog-tekst').textContent = tekst;
        ok.textContent = okTekst || 'OK';
        ok.className = 'knop ' + (soort === 'gevaarlijk' ? 'knop-rood' : 'knop-blauw');
        annuleer.hidden = soort === 'meld';
        blok.hidden = false;
        (soort === 'gevaarlijk' ? annuleer : ok).focus();

        function sluit(waarde) {
            blok.hidden = true;
            ok.onclick = annuleer.onclick = null;
            document.removeEventListener('keydown', toets, true);
            klaar(waarde);
        }
        function toets(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                sluit(soort === 'meld');
            } else if (e.key === 'Enter' && document.activeElement !== annuleer) {
                e.preventDefault();
                sluit(true);
            }
        }
        ok.onclick = function () { sluit(true); };
        annuleer.onclick = function () { sluit(false); };
        document.addEventListener('keydown', toets, true);
    });
}

function bevestig(tekst, okTekst) {
    return toonDialoog(tekst, 'bevestig', okTekst);
}

function bevestigGevaarlijk(tekst, okTekst) {
    return toonDialoog(tekst, 'gevaarlijk', okTekst);
}

function meld(tekst) {
    return toonDialoog(tekst, 'meld');
}

// ------------------------------------------------------------------
// Deze uitbreiding zelf bijwerken
// ------------------------------------------------------------------
// Rechtsboven staat de versie. Is er op GitHub een nieuwere, dan wordt
// dat een knop; die werkt de uitbreiding meteen bij.
var ZELF = null;

// Bij het openen gebruikt de pagina de laatst bekende uitkomst (hooguit 6
// uur oud); een klik op de versie kijkt meteen opnieuw op GitHub.
function zelfControle(opnieuw) {
    return stuur('zelf_controle', { opnieuw: opnieuw ? 1 : 0 }).then(function (r) {
        var plek = document.getElementById('zelf-versie');
        if (!plek || !r.succes) {
            return r;
        }
        ZELF = r;
        if (r.nieuwer) {
            var knop = document.createElement('button');
            knop.type = 'button';
            knop.id = 'zelf-versie';
            knop.className = 'knop zelf-nieuw';
            knop.title = 'Nu geïnstalleerd: versie ' + r.huidig + '. Klik om bij te werken.';
            knop.textContent = '⬆️ Nieuwe versie ' + r.nieuwste + ' beschikbaar (nu ' + r.huidig + ')';
            knop.onclick = function () { zelfBijwerken(knop); };
            plek.replaceWith(knop);
        } else {
            plek.title = 'Versie van de uitbreiding Uptime. ' + (r.ok
                ? 'Dit is de nieuwste versie.'
                : 'Kon niet nagaan of er een nieuwere versie is: ' + r.fout)
                + ' Klik om opnieuw te kijken.';
        }
        return r;
    });
}

// Klik op de versie: nu meteen op GitHub kijken of er een nieuwere is.
async function zelfControleNu(knop) {
    var tekst = knop.textContent;
    knop.disabled = true;
    knop.textContent = '⏳ Controleren…';
    var r = await zelfControle(true);
    if (!document.body.contains(knop)) {
        return; // vervangen door de knop "Nieuwe versie … beschikbaar"
    }
    knop.disabled = false;
    if (!r || !r.succes || !r.ok) {
        knop.textContent = tekst;
        await meld('Kon niet nagaan of er een nieuwere versie is: ' + ((r && (r.fout || r.foutmelding)) || 'onbekende fout'));
        return;
    }
    knop.textContent = '✅ Nieuwste versie';
    setTimeout(function () { knop.textContent = tekst; }, 2500);
}

async function zelfBijwerken(knop) {
    var r = ZELF || {};
    var tekst = 'De uitbreiding Uptime bijwerken van versie ' + r.huidig + ' naar ' + r.nieuwste + '?'
        + (r.wijzigingen && r.wijzigingen.length ? '\n\nWat er nieuw is:\n• ' + r.wijzigingen.join('\n• ') : '')
        + '\n\nDe huidige versie wordt eerst bewaard als uitbreidingen/uptime-vorige-versie.zip. Je instellingen, metingen en storingen blijven gewoon bestaan.';
    if (!await bevestig(tekst, 'Bijwerken naar ' + r.nieuwste)) {
        return;
    }
    knop.disabled = true;
    knop.textContent = '⏳ Bezig met bijwerken…';
    var uitkomst = await stuur('zelf_bijwerken', {});
    if (!uitkomst.succes) {
        await meld('Bijwerken mislukt: ' + (uitkomst.foutmelding || 'onbekende fout'));
        knop.disabled = false;
        knop.textContent = '⬆️ Nieuwe versie ' + r.nieuwste + ' beschikbaar (nu ' + r.huidig + ')';
        return;
    }
    await meld('✅ ' + uitkomst.bericht);
    location.reload();
}
zelfControle(false);
</script>

<?php include MONITOR_MAP . '/terug_naar_boven.php'; ?>
</body>
</html>
