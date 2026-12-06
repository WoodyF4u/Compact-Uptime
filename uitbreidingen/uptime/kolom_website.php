<?php
// kolom_website.php
//
// Aanvulling op de kolom "Website" van de monitorpagina (index.php van de
// monitor). index.php laadt dit bestand alleen als het bestaat, en roept
// dan één keer uptimeKolomWebsite($pdo) aan voor alle sites samen. Die
// geeft per site-id een stukje HTML dat onder "Online/Offline" van de
// dagelijkse controle komt te staan:
//
//     ● 99,98% · 5 d
//
// Het bolletje is de laatste meting; het percentage is de status: de
// uptime over de hele opnameperiode (sinds de eerste meting of de laatste
// reset), met die periode erachter in uren of dagen. Het linkt naar de
// pagina van die site. In het eerste uur staat er "net begonnen". Is er al een
// kwartier geen meting meer geweest (de cronjob draait niet), dan staat er
// in grijs "geen recente meting", zodat je nooit een verouderd groen
// bolletje ziet.
//
// Let op: dit bestand draait vanuit de hoofdmap van de monitor. Links
// beginnen daarom met "uitbreidingen/uptime/", en basis.php (met
// MONITOR_URL = '../../') wordt hier bewust niet geladen.

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit('Niet toegestaan.');
}

require_once __DIR__ . '/uptime_functies.php';

/**
 * Per site-id de HTML voor onder de kolom Website. Een gestopte site krijgt
 * niets; een gepauzeerde site "gepauzeerd tot …" in grijs.
 */
function uptimeKolomWebsite(PDO $pdo): array
{
    zorgUptimeTabellen($pdo);

    $sites    = uptimeHaalSites($pdo, null, true);
    $totalen  = uptimeTotalenOpname($pdo);
    $grens    = time() - UPTIME_VEROUDERD_MINUTEN * 60;
    $h = function ($tekst): string {
        return htmlspecialchars((string) $tekst, ENT_QUOTES, 'UTF-8');
    };

    $html = [];
    foreach ($sites as $id => $site) {
        $link = 'uitbreidingen/uptime/uptime.php?site_id=' . $id;
        $stijl = 'display: block; margin-top: 3px; font-size: 12px; font-weight: normal; white-space: nowrap; text-decoration: none;';

        $stand = uptimeSiteStand($site);
        if ($stand === 'stop') {
            continue;
        }
        if ($stand === 'pauze') {
            $html[$id] = '<a href="' . $h($link) . '" style="' . $stijl . ' color: var(--thema-uitleg-tekst);"'
                . ' title="Uptime: de meting van deze site is gepauzeerd; daarna gaat hij vanzelf verder.">'
                . '❚❚ gepauzeerd ' . $h(uptimePauzeTotTekst($site['pauze_tot'])) . '</a>';
            continue;
        }

        if (empty($site['laatste_meting'])) {
            $html[$id] = '<a href="' . $h($link) . '" style="' . $stijl . ' color: var(--thema-uitleg-tekst);" title="Uptime: deze site is nog niet gemeten.">⏱️ nog geen meting</a>';
            continue;
        }

        $laatste = strtotime($site['laatste_meting']);

        // De status over de hele opnameperiode; in het eerste uur nog niet.
        $pct      = $totalen[$id]['pct'] ?? null;
        $opname   = !empty($site['eerste_meting']) ? max(0, time() - strtotime($site['eerste_meting'])) : 0;
        $genoeg   = $pct !== null && $opname >= 3600;
        $tekst    = $genoeg ? uptimeToonPercentage($pct) . ' · ' . uptimeOpnameTekst($site['eerste_meting'], true) : 'net begonnen';

        if ($laatste < $grens) {
            $html[$id] = '<a href="' . $h($link) . '" style="' . $stijl . ' color: var(--thema-uitleg-tekst);"'
                . ' title="Uptime: de laatste meting was op ' . $h(date('d-m-Y H:i', $laatste)) . '. Draait de cronjob van de uptime-controle nog?">'
                . '⚪ geen recente meting</a>';
            continue;
        }

        $status = (int) $site['status'];
        $info   = uptimeStatusInfo($status);
        $kleur  = [
            'groen' => 'var(--thema-groen)',
            'geel'  => 'var(--thema-geel)',
            'rood'  => 'var(--thema-rood)',
        ][$info['klasse']] ?? 'var(--thema-uitleg-tekst)';

        $titel = 'Uptime nu: ' . $info['tekst']
            . ($site['laatste_ms'] !== null && uptimeIsGoed($status) ? ' (' . number_format((int) $site['laatste_ms'], 0, ',', '.') . ' ms)' : '')
            . ($status === UPTIME_STORING || $status === UPTIME_GEBLOKKEERD ? ' - ' . uptimeFoutTekst((int) $site['laatste_fouttype'], (int) $site['laatste_http']) : '')
            . ', gemeten om ' . date('H:i', $laatste) . '.'
            . ($genoeg
                ? ' Status over de opnameperiode van ' . uptimeOpnameTekst($site['eerste_meting']) . ': ' . uptimeToonPercentage($pct)
                    . (!empty($totalen[$id]['storingen']) ? ', ' . $totalen[$id]['storingen'] . ' storing(en)' : '') . '.'
                : ' Een percentage volgt na het eerste uur.')
            . ' Klik voor de details.';

        $html[$id] = '<a href="' . $h($link) . '" style="' . $stijl . ' color: var(--thema-tekst);" title="' . $h($titel) . '">'
            . '<span style="color: ' . $kleur . '; font-size: 14px; line-height: 1;">●</span> ' . $h($tekst) . '</a>';
    }

    return $html;
}
