<?php
// mail_versturen.php
//
// Verstuurt de e-mails die nog openstaan (nieuwe storingen en herstel, zie
// uptimeMailWachtrij()), via de website in plaats van via de commandoregel.
//
// Waarom: draait de cronjob via PHP op de commandoregel (PHP-CLI), dan
// gebruikt PHP daar soms andere mailinstellingen dan de website. Een e-mail
// wordt dan wel door de server aangenomen, maar komt niet aan (bijvoorbeeld
// door een andere afzender op de envelop). De testmail en de e-mails van de
// monitor zelf gaan via de website en komen wel aan. Daarom roept
// cron_uptime.php, als hij via de commandoregel draait, dit bestand via
// het adres van de monitor aan; het mailen gebeurt dan precies zoals bij
// de testmail. Lukt die aanroep niet, dan mailt de cronjob zelf (zoals
// vroeger).
//
// Alleen met de geheime cron-code (of een ingelogde sessie), via
// endpoint_beveiliging.php van de monitor. Antwoord: JSON.

require_once __DIR__ . '/basis.php';
require_once MONITOR_MAP . '/config.php';
require_once MONITOR_MAP . '/versleuteling_functies.php';
require_once MONITOR_MAP . '/endpoint_beveiliging.php';
require_once MONITOR_MAP . '/instellingen_functies.php';
require_once __DIR__ . '/uptime_functies.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    zorgUptimeTabellen($pdo);
    $inst = uptimeInstellingen($pdo);
    [$storingen, $herstellingen] = uptimeMailWachtrij($pdo, $inst);
    $tekst = ($storingen || $herstellingen)
        ? uptimeVerstuurMail($pdo, $storingen, $herstellingen)
        : 'Er hoefde geen e-mail verstuurd te worden.';
    echo json_encode(['ok' => true, 'tekst' => $tekst], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'tekst' => 'Fout in de monitor: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
