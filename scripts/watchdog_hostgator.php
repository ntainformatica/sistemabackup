<?php

declare(strict_types=1);

/**
 * Vigia externo do NOC. Roda FORA da VPS (cron do cPanel na HostGator, a cada 5 minutos):
 *   php /home/USUARIO/noc-watchdog/watchdog_hostgator.php
 *
 * Consulta /api/health.php do NOC. Se o NOC nao responder, responder 5xx, ou disser que o ciclo parou ou que
 * ha alerta nao entregue, manda e-mail. Manda de novo a cada 60 min enquanto durar e avisa quando voltar.
 * Nao usa banco, nao precisa de PostgreSQL, so PHP + curl + mail().
 *
 * Configuracao: arquivo watchdog.config.php ao lado deste script (NAO versionar), com:
 *   return ['url' => 'https://.../api/health.php', 'token' => '<token de escopo health>',
 *           'to' => 'alguem@exemplo.com', 'from' => 'noc@exemplo.com'];
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$cfgFile = __DIR__ . '/watchdog.config.php';
if (!is_file($cfgFile)) {
    fwrite(STDERR, "falta watchdog.config.php\n");
    exit(1);
}
/** @var array{url:string,token:string,to:string,from:string} $cfg */
$cfg = require $cfgFile;
$stateFile = __DIR__ . '/watchdog.state.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];

$ch = curl_init($cfg['url']);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => ['X-NOC-Token: ' . $cfg['token']],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
]);
$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

$problem = null;
if ($body === false || $status === 0) {
    $problem = 'NOC nao respondeu (' . $err . ')';
} elseif ($status !== 200) {
    $j = json_decode((string) $body, true);
    $p = is_array($j) && isset($j['problems']) && is_array($j['problems']) ? implode(', ', $j['problems']) : 'sem detalhe';
    $problem = 'NOC respondeu HTTP ' . $status . ' (' . $p . ')';
}

$now = time();
$wasDown = (bool) ($state['down'] ?? false);

if ($problem !== null) {
    $lastSent = (int) ($state['last_mail'] ?? 0);
    if (!$wasDown || $now - $lastSent >= 3600) {
        @mail($cfg['to'], '[NOC] ALERTA: o monitor de backups precisa de atencao', $problem . "\nHora: " . date('d/m H:i'), 'From: ' . $cfg['from']);
        $state['last_mail'] = $now;
    }
    $state['down'] = true;
} else {
    if ($wasDown) {
        @mail($cfg['to'], '[NOC] normalizado: o monitor de backups voltou', 'O NOC voltou a responder normalmente. ' . date('d/m H:i'), 'From: ' . $cfg['from']);
    }
    $state['down'] = false;
}

file_put_contents($stateFile, json_encode($state));
echo ($problem ?? 'ok') . "\n";
exit($problem === null ? 0 : 1);
