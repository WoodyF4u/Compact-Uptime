<?php
// uptime_actie.php
//
// Acties van de uptime-pagina (uptime.php), elk als los verzoek met een
// JSON-antwoord.
//
//   instellingen     useragent, traag_sec, bewaar_dagen, drempel, mail, mail_herstel, mail_anderen
//   site             site_id, trefwoord        - het trefwoord van een site
//   stand            site_id, stand, uren      - ▶ meten (en meteen één meting), ⏸ pauze (1/4/24/72 uur) of ⏹ stop
//   wis_historie     site_id                   - alle metingen en storingen van één site wissen (opnieuw beginnen)
//   testmail         -                         - een testmail versturen naar het adres bij Configuratie > E-mail
//   useragent_test   -                         - alle sites met beide user-agents opvragen en vergelijken
//   zelf_controle    opnieuw                   - is er een nieuwere versie van deze uitbreiding?
//   zelf_bijwerken   -                         - deze uitbreiding bijwerken vanaf GitHub

require_once __DIR__ . '/basis.php';
require_once MONITOR_MAP . '/sessie_start.php';
if (!isset($_SESSION['ingelogd'])) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['succes' => false, 'foutmelding' => 'Niet ingelogd.']);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['succes' => false, 'foutmelding' => 'Alleen POST.']);
    exit;
}

require_once MONITOR_MAP . '/config.php';
require_once MONITOR_MAP . '/csrf_functies.php';
require_once MONITOR_MAP . '/instellingen_functies.php';
require_once __DIR__ . '/uptime_functies.php';
require_once __DIR__ . '/zelf_bijwerken_functies.php';

if (!csrfTokenGeldig()) {
    echo json_encode(['succes' => false, 'foutmelding' => 'Ongeldige aanvraag (CSRF-token verlopen). Ververs de pagina.']);
    exit;
}

// De sessie is nu niet meer nodig; vrijgeven, zodat andere pagina's van de
// monitor niet hoeven te wachten zolang een controle loopt.
session_write_close();

// De user-agenttest kan bij trage sites een paar minuten duren.
@set_time_limit(300);
@ini_set('memory_limit', '256M');

zorgUptimeTabellen($pdo);

$actie  = (string) ($_POST['actie'] ?? '');
$siteId = (int) ($_POST['site_id'] ?? 0);

function antwoord(array $gegevens): void
{
    echo json_encode($gegevens);
    exit;
}

try {
    switch ($actie) {
        case 'instellingen':
            $getal = function (string $veld, int $min, int $max, int $standaard): string {
                $w = (int) ($_POST[$veld] ?? $standaard);

                return (string) max($min, min($max, $w));
            };
            slaInstellingOp($pdo, 'uptime_useragent', ($_POST['useragent'] ?? '') === 'browser' ? 'browser' : 'eigen');
            slaInstellingOp($pdo, 'uptime_traag_sec', $getal('traag_sec', 1, 30, 5));
            slaInstellingOp($pdo, 'uptime_bewaar_dagen', $getal('bewaar_dagen', 30, 730, 365));
            slaInstellingOp($pdo, 'uptime_drempel', $getal('drempel', 1, 3, 1));
            foreach (['mail', 'mail_herstel', 'mail_anderen'] as $veld) {
                slaInstellingOp($pdo, 'uptime_' . $veld, !empty($_POST[$veld]) && $_POST[$veld] !== '0' ? '1' : '0');
            }
            antwoord(['succes' => true, 'bericht' => 'Opgeslagen.']);

        case 'site':
            $stmt = $pdo->prepare("SELECT id FROM sites WHERE id = ?");
            $stmt->execute([$siteId]);
            if (!$stmt->fetchColumn()) {
                antwoord(['succes' => false, 'foutmelding' => 'Onbekende site.']);
            }
            $actief    = isset($_POST['actief']) ? ($_POST['actief'] === '1') : null;
            $trefwoord = isset($_POST['trefwoord']) ? (string) $_POST['trefwoord'] : null;
            uptimeZetSite($pdo, $siteId, $actief, $trefwoord);
            antwoord(['succes' => true, 'bericht' => 'Opgeslagen.']);

        case 'stand':
            $stmt = $pdo->prepare("SELECT id FROM sites WHERE id = ?");
            $stmt->execute([$siteId]);
            if (!$stmt->fetchColumn()) {
                antwoord(['succes' => false, 'foutmelding' => 'Onbekende site.']);
            }
            $stand = (string) ($_POST['stand'] ?? '');
            if (!in_array($stand, ['meet', 'pauze', 'stop'], true)) {
                antwoord(['succes' => false, 'foutmelding' => 'Onbekende keuze.']);
            }
            $uren = (int) ($_POST['uren'] ?? 0);
            if ($stand === 'pauze' && !in_array($uren, [1, 4, 24, 72], true)) {
                antwoord(['succes' => false, 'foutmelding' => 'Kies hoe lang de pauze duurt.']);
            }
            uptimeZetStand($pdo, $siteId, $stand, $uren);
            if ($stand !== 'meet') {
                antwoord(['succes' => true, 'bericht' => $stand === 'pauze' ? 'Gepauzeerd.' : 'Gestopt.']);
            }
            // ▶: meteen één meting van deze site, zodat je ziet dat hij loopt.
            $r = uptimeVoerControleUit($pdo, null, $siteId);
            antwoord(['succes' => true, 'bericht' => $r['ok'] ? 'De meting loopt weer.' : 'De meting loopt weer; de eerste meting volgt binnen 5 minuten.']);

        case 'wis_historie':
            $stmt = $pdo->prepare("SELECT id FROM sites WHERE id = ?");
            $stmt->execute([$siteId]);
            if (!$stmt->fetchColumn()) {
                antwoord(['succes' => false, 'foutmelding' => 'Onbekende site.']);
            }
            // Niet tijdens een lopende controle, anders schrijft die oude
            // stand terug na het wissen.
            $slot = uptimeSlotNaam($pdo);
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $stmt->execute([$slot]);
            if ((int) $stmt->fetchColumn() !== 1) {
                antwoord(['succes' => false, 'foutmelding' => 'Er loopt net een controle. Probeer het over een minuut opnieuw.']);
            }
            try {
                uptimeWisHistorie($pdo, $siteId);
            } finally {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$slot]);
            }
            antwoord(['succes' => true, 'bericht' => 'De historie is gewist.']);

        case 'testmail':
            $r = uptimeVerstuurTestmail($pdo);
            antwoord(['succes' => $r['ok'], 'bericht' => $r['tekst'], 'foutmelding' => $r['ok'] ? '' : $r['tekst']]);

        case 'useragent_test':
            antwoord(['succes' => true, 'rijen' => array_map(function ($r) {
                $vertaal = function (array $u): array {
                    $info = uptimeStatusInfo($u['status']);

                    return [
                        'tekst'  => $info['icoon'] . ' ' . $info['tekst'],
                        'klasse' => $info['klasse'],
                        'detail' => trim(($u['http'] > 0 ? 'HTTP ' . $u['http'] : '')
                            . ($u['ms'] !== null ? ', ' . number_format($u['ms'], 0, ',', '.') . ' ms' : '')
                            . ($u['fouttype'] !== UPTIME_FOUT_GEEN ? ' - ' . uptimeFoutTekst($u['fouttype'], $u['http']) : ''), ', '),
                    ];
                };

                return ['domein' => $r['domein'], 'eigen' => $vertaal($r['eigen']), 'browser' => $vertaal($r['browser']), 'gelijk' => $r['gelijk']];
            }, uptimeVergelijkUserAgents($pdo))]);

        case 'zelf_controle':
            $r = uptimeZelfControle($pdo, !empty($_POST['opnieuw']));
            antwoord(['succes' => true] + $r);

        case 'zelf_bijwerken':
            $r = uptimeZelfBijwerken($pdo);
            antwoord(['succes' => $r['ok'], 'bericht' => $r['bericht'], 'foutmelding' => $r['ok'] ? '' : $r['bericht']]);

        default:
            antwoord(['succes' => false, 'foutmelding' => 'Onbekende actie.']);
    }
} catch (Throwable $e) {
    antwoord(['succes' => false, 'foutmelding' => 'Fout in de monitor: ' . $e->getMessage()]);
}
