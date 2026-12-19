<?php

declare(strict_types=1);

/**
 * NOC v2 - backtest dos alertas de seguranca (SOMENTE LEITURA: nao envia nada e nao grava alerta).
 * Aplica S1/S2/S3 sobre o historico de security_events, simulando um ciclo a cada N minutos, e imprime
 * quantos alertas teriam saido por regra, por servidor e por dia.
 *
 *   php bin/security-backtest.php [--days=30] [--step=5] [--names] [--s3] [--s2-medium=10] [--s2-high=30]
 *                                 [--s2-window=60] [--cooldown=6] [--max-late=120]
 *
 * Por padrao os servidores saem como srv1, srv2... (a saida pode ser anexada a documentos publicos).
 * --names mostra empresa/servidor reais (nao publicar). Contas e IPs nunca sao impressos.
 * Usa DB_DSN/DB_USER/DB_PASS (config/database.php). Defaults = NocSecurityAlertEngine::DEFAULTS.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/SecurityAlertEngine.php';

$o = getopt('', ['days::', 'step::', 'names', 's3', 's2-medium::', 's2-high::', 's2-window::', 'cooldown::', 'max-late::']);
$days = max(1, min(180, (int) ($o['days'] ?? 30)));
$step = max(1, min(60, (int) ($o['step'] ?? 5)));

$cfg = ['enabled' => true] + NocSecurityAlertEngine::DEFAULTS;
if (isset($o['s2-medium'])) {
    $cfg['s2_medium'] = (int) $o['s2-medium'];
}
if (isset($o['s2-high'])) {
    $cfg['s2_high'] = (int) $o['s2-high'];
}
if (isset($o['s2-window'])) {
    $cfg['s2_window_min'] = (int) $o['s2-window'];
}
if (isset($o['cooldown'])) {
    $cfg['s2_cooldown_hours'] = $cfg['s1_cooldown_hours'] = (int) $o['cooldown'];
}
if (isset($o['max-late'])) {
    $cfg['max_late_min'] = (int) $o['max-late'];
}
$cfg['s3_enabled'] = isset($o['s3']);

$utc = new DateTimeZone('UTC');
$to = new DateTimeImmutable('now', $utc);
$from = $to->modify("-{$days} days");

try {
    $pdo = db();
    $pdo->exec('SET default_transaction_read_only = on'); // garantia extra: esta sessao nao escreve
    $st = $pdo->prepare(
        "SELECT empresa, server_name, event_type, CAST(source_ip AS text) AS source_ip, username,
                to_char(event_timestamp AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS event_timestamp,
                to_char(received_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS received_at
         FROM security_events
         WHERE event_type IN ('4625', '4740') AND event_timestamp >= :since AND event_timestamp <= :until"
    );
    $st->execute([':since' => $from->modify('-1 day')->format('c'), ':until' => $to->format('c')]);
    $events = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    fwrite(STDERR, 'backtest: falha ao ler o banco: ' . $e->getMessage() . "\n");
    exit(2);
}

// pseudonimos estaveis por servidor
$names = [];
foreach ($events as $e) {
    $names[$e['empresa'] . "\0" . $e['server_name']] = true;
}
ksort($names);
$alias = [];
$i = 0;
foreach (array_keys($names) as $k) {
    $i++;
    $alias[$k] = isset($o['names']) ? str_replace("\0", '/', $k) : 'srv' . $i;
}

// perfil dos dados (so contagens)
echo "Backtest NOC seguranca: {$days} dias ate " . $to->format('Y-m-d H:i') . " UTC, ciclo a cada {$step} min\n";
echo 'Parametros: S2 medium>=' . $cfg['s2_medium'] . ' high>=' . $cfg['s2_high'] . ' janela=' . $cfg['s2_window_min'] . 'min cooldown='
    . $cfg['s2_cooldown_hours'] . 'h max_atraso=' . $cfg['max_late_min'] . 'min S3=' . ($cfg['s3_enabled'] ? 'ligada' : 'desligada') . "\n\n";
$prof = [];
foreach ($events as $e) {
    $k = $alias[$e['empresa'] . "\0" . $e['server_name']];
    $c = $e['event_type'] === '4740' ? 'bloqueio' : 'falha_' . NocSecurityAlertEngine::classifyIp($e['source_ip']);
    $prof[$k][$c] = ($prof[$k][$c] ?? 0) + 1;
}
echo "Eventos lidos (inclui 1 dia de folga antes da janela):\n";
foreach ($prof as $k => $c) {
    ksort($c);
    echo "  $k: " . implode(', ', array_map(fn ($n, $v) => "$n=$v", array_keys($c), $c)) . "\n";
}

$alerts = NocSecurityAlertEngine::backtest($events, $from, $to, $step, $cfg);

$tot = [];
$perDay = [];
foreach ($alerts as $a) {
    $srv = $alias[$a['empresa'] . "\0" . $a['server_name']] ?? '?';
    $key = $a['rule'] . ' ' . $a['severity'];
    $tot[$srv][$key] = ($tot[$srv][$key] ?? 0) + 1;
    $perDay[substr($a['fired_at'], 0, 10)][$srv . ' ' . $a['rule']] = ($perDay[substr($a['fired_at'], 0, 10)][$srv . ' ' . $a['rule']] ?? 0) + 1;
}
echo "\nAlertas que teriam saido, por servidor e regra/gravidade:\n";
if ($tot === []) {
    echo "  (nenhum)\n";
}
ksort($tot);
foreach ($tot as $srv => $c) {
    ksort($c);
    echo "  $srv: " . implode(', ', array_map(fn ($n, $v) => "$n=$v", array_keys($c), $c)) . "\n";
}
echo "\nPor dia (UTC):\n";
ksort($perDay);
foreach ($perDay as $d => $c) {
    ksort($c);
    echo "  $d: " . implode(', ', array_map(fn ($n, $v) => "$n x$v", array_keys($c), $c)) . "\n";
}
$s2 = count(array_filter($alerts, fn ($a) => $a['rule'] === 'S2'));
$perWeek = round($s2 / ($days / 7), 2);
echo "\nTotal S2: $s2 em $days dias ($perWeek/semana). Criterio de aceite: ordem de ~4 em 30 dias; mais de ~1/semana pede ajuste de limiar.\n";
exit(0);
