<?php
// cron_uptime.php
//
// De uptime-controle, bedoeld voor een cronjob die elke 5 minuten draait.
// Controleert alle sites waar de controle aan staat, houdt storingen bij
// en stuurt (als dat aan staat) een e-mail bij een storing en bij herstel.
// Doet verder niets anders: de gewone scan van de monitor blijft gewoon
// via zijn eigen cronjob lopen.
//
// Aanroepen met de geheime cron-code (zie Configuratie van de monitor),
// bij voorkeur via PHP op de commandoregel:
//
//   php /pad/naar/monitor/uitbreidingen/uptime/cron_uptime.php --cron_code=JOUWCODE
//
// of via een URL:  https://monitor.example/uitbreidingen/uptime/cron_uptime.php?cron_code=JOUWCODE
//
// Schema voor elke 5 minuten:  */5 * * * *
//
// Een controle duurt meestal een paar seconden; als een site niet goed
// antwoordt, komt daar een herhaling na 20 seconden bij. Er lopen nooit
// twee controles tegelijk: draait er nog een, dan doet deze niets.
//
// E-mail: via de commandoregel laat dit script het versturen over aan de
// website (mail_versturen.php), zodat de e-mail net zo verstuurd wordt als
// de testmail. Daarvoor moet bij Configuratie het pad naar de monitorsite
// ingevuld zijn.

@set_time_limit(240);
@ini_set('memory_limit', '256M');
@ignore_user_abort(true);

require_once __DIR__ . '/basis.php';
require_once MONITOR_MAP . '/config.php';
require_once MONITOR_MAP . '/versleuteling_functies.php';
require_once MONITOR_MAP . '/endpoint_beveiliging.php';
require_once MONITOR_MAP . '/instellingen_functies.php';
require_once __DIR__ . '/uptime_functies.php';

header('Content-Type: text/plain; charset=utf-8');

$uitkomst = uptimeVoerControleUit($pdo);

echo date('Y-m-d H:i:s') . ' - ' . $uitkomst['bericht'] . "\n";
