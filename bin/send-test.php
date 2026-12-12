<?php

declare(strict_types=1);

/**
 * NOC v2 - manda uma mensagem de teste pelos canais configurados (valida numero, instancia e chave).
 *   php bin/send-test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/Noc/Env.php';
require_once dirname(__DIR__) . '/src/Noc/Channels.php';

$channels = NocChannels::fromEnv();
if ($channels === []) {
    fwrite(STDERR, "nenhum canal configurado (NOC_EVOLUTION_URL/INSTANCE/APIKEY e NOC_WA_TO)\n");
    exit(1);
}

$text = "\u{2705} Teste do NOC: se voce leu isto, o envio por WhatsApp esta funcionando. " . gmdate('d/m H:i') . ' UTC';
$any = false;
foreach ($channels as $ch) {
    $r = $ch->send($text, ['title' => 'Teste', 'severity' => 'info', 'alert_type' => 'TEST']);
    echo $ch->name() . ': ' . ($r['ok'] ? 'OK para ' . $r['sent_to'] : 'FALHOU ' . ($r['error'] ?? '')) . "\n";
    $any = $any || $r['ok'];
}
exit($any ? 0 : 2);
