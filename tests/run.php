<?php

declare(strict_types=1);

/**
 * NOC v2 - testes sem banco e sem rede (so PHP):  php tests/run.php
 * Cobrem: calendario, regras de alerta, validacao do ingest, formato da mensagem, canal WhatsApp (com HTTP falso).
 * A gravacao no Postgres (ingest/tick/notificador) e testada a parte, sobre o dump restaurado (ver docs/NOC-V2-ARQUITETURA.md).
 */

require_once dirname(__DIR__) . '/src/Noc/Schedule.php';
require_once dirname(__DIR__) . '/src/Noc/AlertEngine.php';
require_once dirname(__DIR__) . '/src/Noc/Ingest.php';
require_once dirname(__DIR__) . '/src/Noc/Notifier.php';
require_once dirname(__DIR__) . '/src/Noc/Tokens.php';
require_once dirname(__DIR__) . '/src/Noc/SecurityAlertEngine.php';

$pass = 0;
$fail = 0;

function t(string $name, mixed $expected, mixed $actual): void
{
    global $pass, $fail;
    if ($expected === $actual) {
        $pass++;
        return;
    }
    $fail++;
    echo "FALHOU: $name\n   esperado: " . var_export($expected, true) . "\n   obtido:   " . var_export($actual, true) . "\n";
}

function utc(string $s): DateTimeImmutable
{
    return new DateTimeImmutable($s, new DateTimeZone('UTC'));
}

function fmtUtc(?DateTimeImmutable $d): ?string
{
    return $d?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i');
}

// ------------------------------------------------------------------ Schedule
$sp = 'America/Sao_Paulo';
t('daily: depois do horario, mesmo dia', '2026-12-12 05:00', fmtUtc(NocSchedule::lastExpectedStart(utc('2026-12-12 15:00'), $sp, 'daily', null, '02:00:00')));
t('daily: antes do horario, dia anterior', '2026-12-11 05:00', fmtUtc(NocSchedule::lastExpectedStart(utc('2026-12-12 04:00'), $sp, 'daily', null, '02:00:00')));
t('weekly domingo 06:00 (sabado 12/12)', '2026-12-06 09:00', fmtUtc(NocSchedule::lastExpectedStart(utc('2026-12-12 15:00'), $sp, 'weekly', '7', '06:00:00')));
t('weekly domingo 06:00 (domingo 13/12 as 10:00 UTC)', '2026-12-13 09:00', fmtUtc(NocSchedule::lastExpectedStart(utc('2026-12-13 10:00'), $sp, 'weekly', '7', '06:00:00')));
t('tipo desconhecido', null, NocSchedule::lastExpectedStart(utc('2026-12-12 15:00'), $sp, 'cron', '* * * * *', '02:00:00'));
t('weekly com expr invalida', null, NocSchedule::lastExpectedStart(utc('2026-12-12 15:00'), $sp, 'weekly', '9', '06:00:00'));
t('fuso invalido', null, NocSchedule::lastExpectedStart(utc('2026-12-12 15:00'), 'Nao/Existe', 'daily', null, '02:00:00'));

// ------------------------------------------------------------------ AlertEngine
function job(array $o = []): array
{
    return $o + [
        'job_catalog_id' => 1, 'empresa' => 'EMP', 'servidor' => 'SRV', 'job' => 'job_x', 'timezone' => 'America/Sao_Paulo',
        'schedule_type' => 'daily', 'schedule_expr' => null, 'expected_start_time' => '02:00:00', 'grace_minutes' => 90,
        'early_tolerance_minutes' => 360, 'warning_policy' => 'track', 'criticality' => 'high', 'created_at' => '2026-01-01T00:00:00Z',
        'last_execution_id' => 10, 'execution_event_id' => 10, 'last_seen_at' => '2026-12-12T05:15:00Z', 'last_status_efetivo' => 'OK',
        'consecutive_warning_count' => 0, 'consecutive_error_count' => 0, 'is_incident_open' => false, 'incident_severity' => null,
        'repository_locked' => false, 'exit_code_backup' => null, 'exit_code_forget' => null, 'warnings_file_in_use' => 0,
        'warnings_access_denied' => 0, 'warning_source_read' => false, 'warning_signature' => null, 'last_alert_at' => null,
    ];
}

$now = utc('2026-12-12 15:00'); // 12:00 em Sao Paulo

t('OK dentro da janela: NOOP', 'NOOP', NocAlertEngine::decide(job(), $now)['decision']);

$r = NocAlertEngine::decide(job(['last_status_efetivo' => 'ERROR', 'exit_code_backup' => 1]), $now);
t('ERROR abre', 'OPEN', $r['decision']);
t('ERROR tipo', 'ERROR', $r['alert']['alert_type']);
t('ERROR chave inclui evento', true, str_contains($r['alert']['dedup_key'], '|ev10'));
t('ERROR assinatura', true, str_contains($r['alert']['message'], 'exit_code_backup:1'));

$r = NocAlertEngine::decide(job(['last_status_efetivo' => 'ERROR', 'repository_locked' => true]), $now);
t('repositorio travado = critical', 'critical', $r['alert']['severity']);

$r = NocAlertEngine::decide(job(['last_seen_at' => '2026-12-10T05:15:00Z']), $now);
t('MISSED: 2 dias sem rodar', 'MISSED', $r['alert']['alert_type']);
t('MISSED: overdue', true, $r['overdue']);
t('MISSED: chave por dia', 'MISSED|EMP|SRV|job_x|20261212', $r['alert']['dedup_key']);

// dentro da carencia (02:30 em SP, prazo ate 03:30)
t('dentro da carencia: NOOP', 'NOOP', NocAlertEngine::decide(job(['last_seen_at' => '2026-12-11T05:15:00Z']), utc('2026-12-12 05:30'))['decision']);
// carencia vencida (03:31 em SP)
t('carencia vencida: MISSED', 'MISSED', NocAlertEngine::decide(job(['last_seen_at' => '2026-12-11T05:15:00Z']), utc('2026-12-12 06:31'))['alert']['alert_type']);

// job que roda mais cedo que o cadastrado (00:20 em SP, cadastrado 02:00): nao pode dar falso MISSED
t('roda cedo (00:21 SP): sem falso MISSED', 'NOOP', NocAlertEngine::decide(job(['last_seen_at' => '2026-12-12T03:21:00Z']), $now)['decision']);
t('roda cedo, mas pulou o dia seguinte: MISSED', 'MISSED', NocAlertEngine::decide(job(['last_seen_at' => '2026-12-12T03:21:00Z']), utc('2026-12-13 06:31'))['alert']['alert_type']);

// nunca reportou
t('nunca reportou, job antigo: MISSED', 'MISSED', NocAlertEngine::decide(job(['last_seen_at' => null, 'last_execution_id' => null, 'last_status_efetivo' => null]), $now)['alert']['alert_type']);
t('nunca reportou, job criado depois do prazo: NOOP', 'NOOP', NocAlertEngine::decide(job(['last_seen_at' => null, 'last_execution_id' => null, 'last_status_efetivo' => null, 'created_at' => '2026-12-12T10:00:00Z']), $now)['decision']);

// tipo sem calendario
t('tipo desconhecido nao alerta por atraso', 'NOOP', NocAlertEngine::decide(job(['schedule_type' => 'cron', 'last_seen_at' => '2026-10-01T00:00:00Z']), $now)['decision']);

// WARNING recorrente
t('WARNING 1x: NOOP', 'NOOP', NocAlertEngine::decide(job(['last_status_efetivo' => 'WARNING', 'consecutive_warning_count' => 1]), $now)['decision']);
$r = NocAlertEngine::decide(job(['last_status_efetivo' => 'WARNING', 'consecutive_warning_count' => 2, 'warnings_file_in_use' => 3]), $now);
t('WARNING 2x: abre', 'WARNING', $r['alert']['alert_type']);
t('WARNING assinatura file_in_use', true, str_contains($r['alert']['message'], 'file_in_use'));
t('WARNING com politica ignore: NOOP', 'NOOP', NocAlertEngine::decide(job(['last_status_efetivo' => 'WARNING', 'consecutive_warning_count' => 5, 'warning_policy' => 'ignore']), $now)['decision']);

// recuperacao e lembrete
$r = NocAlertEngine::decide(job(['is_incident_open' => true, 'incident_severity' => 'high']), $now);
t('incidente aberto + OK: RESOLVE', 'RESOLVE', $r['decision']);
t('RESOLVE gera aviso RECOVERY', 'RECOVERY', $r['alert']['alert_type']);

$bad = job(['is_incident_open' => true, 'incident_severity' => 'high', 'last_status_efetivo' => 'ERROR', 'last_alert_at' => '2026-12-12T01:00:00Z']);
t('lembrete apos 12h (14h depois)', 'REMIND', NocAlertEngine::decide($bad, $now)['decision']);
$bad['last_alert_at'] = '2026-12-12T10:00:00Z';
t('sem lembrete antes de 12h', 'NOOP', NocAlertEngine::decide($bad, $now)['decision']);
t('lembrete desligado (0h)', 'NOOP', NocAlertEngine::decide(job(['is_incident_open' => true, 'last_status_efetivo' => 'ERROR', 'last_alert_at' => '2026-12-01T00:00:00Z']), $now, ['reminder_hours' => 0])['decision']);

// ------------------------------------------------------------------ Ingest (validacao)
$ok = [
    'empresa' => 'EMP', 'servidor' => 'SRV', 'job' => 'job_x', 'status' => 'SUCCESS',
    'timestamp_inicio' => '2026-12-12T02:10:10-03:00', 'timestamp_fim' => '2026-12-12T03:21:35-03:00', 'duracao_segundos' => 4285,
    'event_uid' => 'abc-1', 'exit_code_backup' => 0, 'repository_locked' => false,
];
$v = NocIngest::validateBackup($ok);
t('ingest valido', true, $v['ok']);
t('SUCCESS vira OK efetivo', 'OK', $v['data']['status_efetivo']);
t('SUCCESS preservado como reportado', 'SUCCESS', $v['data']['status_reportado']);
t('ERROR efetivo', 'ERROR', NocIngest::validateBackup(['status' => 'error'] + $ok)['data']['status_efetivo']);
t('WARNING efetivo', 'WARNING', NocIngest::validateBackup(['status' => 'WARNING'] + $ok)['data']['status_efetivo']);
t('falta job', false, NocIngest::validateBackup(['job' => ''] + $ok)['ok']);
t('status invalido', 'invalid_status', NocIngest::validateBackup(['status' => 'TALVEZ'] + $ok)['error']);
t('timestamp_fim invalido', 'invalid_timestamp_fim', NocIngest::validateBackup(['timestamp_fim' => 'ontem'] + $ok)['error']);
$noUid = $ok;
unset($noUid['event_uid']);
t('uid automatico e estavel', NocIngest::validateBackup($noUid)['data']['event_uid'], NocIngest::validateBackup($noUid)['data']['event_uid']);
t('uid automatico tem prefixo', true, str_starts_with(NocIngest::validateBackup($noUid)['data']['event_uid'], 'auto-'));
t('assinatura de aviso do estado: so em WARNING', null, NocIngest::stateWarningSignature(NocIngest::validateBackup($ok)['data']));
t('assinatura de aviso do estado: file_in_use', 'file_in_use', NocIngest::stateWarningSignature(NocIngest::validateBackup(['status' => 'WARNING', 'warnings_file_in_use' => 2] + $ok)['data']));
t('assinatura de aviso do estado: exit code', 'exit_code_backup:3', NocIngest::stateWarningSignature(NocIngest::validateBackup(['status' => 'WARNING', 'exit_code_backup' => 3] + $ok)['data']));

$sec = ['event_source' => 'windows', 'event_type' => 'logon_failed', 'empresa' => 'EMP', 'server_name' => 'SRV', 'title' => 'Falha de logon', 'message' => 'x', 'source_ip' => '203.0.113.9', 'destination_port' => '3389'];
$sv = NocIngest::validateSecurity($sec);
t('seguranca valida', true, $sv['ok']);
t('porta numerica', 3389, $sv['data']['destination_port']);
t('severidade padrao', 'info', $sv['data']['severity']);
t('seguranca sem titulo', 'missing_required_fields', NocIngest::validateSecurity(['title' => ''] + $sec)['error']);
t('uid de seguranca estavel', true, NocIngest::validateSecurity($sec + ['event_timestamp' => '2026-12-12T10:00:00Z'])['data']['event_uid'] === NocIngest::validateSecurity($sec + ['event_timestamp' => '2026-12-12T10:00:00Z'])['data']['event_uid']);

// ------------------------------------------------------------------ Mensagem e canal
$msg = NocNotifier::formatText(['alert_type' => 'MISSED', 'title' => 'Backup NAO RODOU: EMP', 'message' => 'Job x', 'severity' => 'high'], 'https://noc.exemplo.com.br/');
t('mensagem comeca com o titulo', true, str_contains($msg, 'Backup NAO RODOU: EMP'));
t('mensagem traz a gravidade', true, str_contains($msg, 'Gravidade: high'));
t('mensagem traz o painel sem barra dupla', true, str_contains($msg, 'Painel: https://noc.exemplo.com.br') && !str_contains($msg, 'br//'));

$calls = [];
$fake = function (string $m, string $url, array $h, ?string $body, int $to) use (&$calls): array {
    $calls[] = ['url' => $url, 'h' => $h, 'body' => $body];
    return ['status' => 201, 'body' => '{}'];
};
$wa = new NocWhatsappChannel('https://zap.exemplo.com.br/', 'minha-instancia', 'CHAVE-FALSA', ['5511999990001', '5511999990002'], $fake);
$res = $wa->send('oi', ['title' => 'x']);
t('whatsapp: ok', true, $res['ok']);
t('whatsapp: 2 envios', 2, count($calls));
t('whatsapp: url sem barra dupla', 'https://zap.exemplo.com.br/message/sendText/minha-instancia', $calls[0]['url']);
t('whatsapp: chave no cabecalho apikey', true, in_array('apikey: CHAVE-FALSA', $calls[0]['h'], true));
t('whatsapp: numero mascarado no retorno', '***0001,***0002', $res['sent_to']);
t('whatsapp: nao devolve o numero inteiro', false, str_contains((string) $res['sent_to'], '5511999990001'));

$down = new NocWhatsappChannel('https://zap.exemplo.com.br', 'i', 'k', ['5511999990001'], fn() => ['status' => 500, 'body' => 'erro']);
$res = $down->send('oi', []);
t('whatsapp: falha reportada', false, $res['ok']);
$none = new NocWhatsappChannel('https://zap.exemplo.com.br', 'i', 'k', [], $fake);
t('whatsapp: sem destinatarios', 'sem_destinatarios', $none->send('oi', [])['error']);

$wh = new NocWebhookChannel('https://ponte.exemplo.com/x', 'fallback', fn() => ['status' => 200, 'body' => 'ok']);
t('webhook secundario ok', true, $wh->send('oi', ['title' => 't', 'severity' => 'high', 'alert_type' => 'ERROR'])['ok']);

// ------------------------------------------------------------------ Tokens
t('hash sha256 fixo', hash('sha256', 'abc'), NocTokens::hash('abc'));
t('cabecalho X-NOC-Token', 'tok', NocTokens::fromServer(['HTTP_X_NOC_TOKEN' => ' tok ']));
t('cabecalho legado X-Webhook-Token', 'leg', NocTokens::fromServer(['HTTP_X_WEBHOOK_TOKEN' => 'leg']));
t('sem cabecalho', null, NocTokens::fromServer([]));

// ------------------------------------------------------------------ Seguranca (S1/S2/S3)
$cls = fn (?string $ip) => NocSecurityAlertEngine::classifyIp($ip);
foreach (['192.0.2.10', '198.51.100.7', '203.0.113.5', '2001:db8::1', '172.32.0.1', '100.128.0.1', '::ffff:192.0.2.1', '[2001:db8::2]'] as $ip) {
    t("ip publico: $ip", 'public', $cls($ip));
}
foreach (['10.1.1.1', '172.16.0.1', '172.31.255.255', '192.168.1.1', '127.0.0.1', '::1', '169.254.1.1', 'fe80::1', 'fe80::1%eth0', 'fd00::1', 'fc00::5', '100.64.0.1', '100.127.255.255', '::ffff:10.0.0.1', '::ffff:192.168.0.9', '0.0.0.0'] as $ip) {
    t("ip privado: $ip", 'private', $cls($ip));
}
foreach ([null, '', '   ', '-', 'abc', '999.1.1.1', '1.2.3'] as $ip) {
    t('sem ip: ' . var_export($ip, true), 'none', $cls($ip));
}

$NOW = utc('2026-12-18 12:00');
$mk = function (string $ip, string $minAgo, array $o = []) use ($NOW): array {
    $ts = $NOW->modify("-$minAgo minutes")->format('c');
    return $o + ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => $ip, 'username' => 'usuario1',
        'event_timestamp' => $ts, 'received_at' => $ts];
};
$burst = function (int $n, string $ipBase = '203.0.113.', int $spreadMin = 50, array $o = []) use ($mk): array {
    $ev = [];
    for ($i = 0; $i < $n; $i++) {
        $ev[] = $mk($ipBase . (1 + $i % 7), (string) (1 + intdiv($i * $spreadMin, max(1, $n))), $o);
    }
    return $ev;
};
$rules = fn (array $alerts, string $r) => array_values(array_filter($alerts, fn ($a) => $a['rule'] === $r));

// S2 nos limites
t('S2: 9 falhas publicas = nada', 0, count($rules(NocSecurityAlertEngine::decide($burst(9), $NOW), 'S2')));
$a10 = $rules(NocSecurityAlertEngine::decide($burst(10), $NOW), 'S2');
t('S2: 10 falhas = 1 alerta', 1, count($a10));
t('S2: 10 falhas = medium', 'medium', $a10[0]['severity']);
t('S2: 29 falhas = medium', 'medium', $rules(NocSecurityAlertEngine::decide($burst(29), $NOW), 'S2')[0]['severity']);
t('S2: 30 falhas = high', 'high', $rules(NocSecurityAlertEngine::decide($burst(30), $NOW), 'S2')[0]['severity']);
t('S2: stats com falhas e IPs', [10, 7], [$a10[0]['stats']['failures'], $a10[0]['stats']['distinct_ips']]);
t('S2: no maximo 3 IPs na lista', 3, count($a10[0]['stats']['top_ips']));
t('S2: janela deslizante, evento fora (61 min) nao conta', 0, count($rules(NocSecurityAlertEngine::decide(
    array_merge($burst(9, '203.0.113.', 50), [$mk('198.51.100.1', '61')]), $NOW), 'S2')));
t('S2: janela deslizante, evento dentro (59 min) conta', 1, count($rules(NocSecurityAlertEngine::decide(
    array_merge($burst(9, '203.0.113.', 50), [$mk('198.51.100.1', '59')]), $NOW), 'S2')));
// janela cruzando a hora cheia: 5 falhas as 11:50..11:59 e 5 as 12:00..12:09, avaliando 12:10
$cross = [];
foreach (['11:52', '11:55', '11:57', '11:58', '11:59', '12:01', '12:03', '12:05', '12:07', '12:09'] as $hm) {
    $x = utc("2026-12-18 $hm")->format('c');
    $cross[] = ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '203.0.113.9', 'username' => 'usuario1', 'event_timestamp' => $x, 'received_at' => $x];
}
t('S2: janela cruza a hora cheia = 1 alerta', 1, count($rules(NocSecurityAlertEngine::decide($cross, utc('2026-12-18 12:10')), 'S2')));
// internas e sem IP nao contam
$noise = array_merge($burst(100, '10.0.0.'), $burst(100, '192.168.5.'), $burst(100, '100.64.0.'), $burst(100, 'fd00::'), array_map(fn ($i) => $mk('', (string) ($i % 50)), range(1, 100)), array_map(fn ($i) => $mk('-', (string) ($i % 50)), range(1, 100)));
t('S2: internas, CGNAT, loopback e sem IP nao contam', [], NocSecurityAlertEngine::decide($noise, $NOW));
t('S2: 9 publicas + 500 internas = nada', 0, count(NocSecurityAlertEngine::decide(array_merge($burst(9), $noise), $NOW)));
// 4624/outros tipos ignorados
t('S2: tipo 4624 ignorado', [], NocSecurityAlertEngine::decide($burst(40, '203.0.113.', 50, ['event_type' => '4624']), $NOW));
// dois servidores independentes
$two = array_merge($burst(10), $burst(10, '198.51.100.', 50, ['server_name' => 'SRV2']), $burst(9, '192.0.2.', 50, ['empresa' => 'OUTRA', 'server_name' => 'SRV3']));
$ta = $rules(NocSecurityAlertEngine::decide($two, $NOW), 'S2');
t('S2: dois servidores = dois alertas, o terceiro (9) nao', ['SRV1', 'SRV2'], array_map(fn ($a) => $a['server_name'], $ta));
t('S2: chaves distintas por servidor', true, $ta[0]['dedup_key'] !== $ta[1]['dedup_key']);
// config por parametro
t('S2: limiar configuravel', 1, count($rules(NocSecurityAlertEngine::decide($burst(5), $NOW, ['s2_medium' => 5]), 'S2')));

// cooldown / dedup_key
$k1 = $rules(NocSecurityAlertEngine::decide($burst(12), utc('2026-12-18 12:00')), 'S2')[0]['dedup_key'];
$k2 = $rules(NocSecurityAlertEngine::decide($burst(12), utc('2026-12-18 12:00')), 'S2')[0]['dedup_key'];
t('dedup_key estavel entre ciclos', $k1, $k2);
t('dedup_key formato', 'SEC|S2|EMP|SRV1|medium|20261218|b1', $k1);
$nextBucket = [];
foreach ($burst(12) as $i => $e) {
    $x = utc('2026-12-18 18:30')->modify('-' . (1 + $i) . ' minutes')->format('c');
    $nextBucket[] = ['event_timestamp' => $x, 'received_at' => $x] + $e;
}
$sameBucket = [];
foreach ($burst(12) as $i => $e) {
    $x = utc('2026-12-18 08:30')->modify('-' . (1 + $i) . ' minutes')->format('c');
    $sameBucket[] = ['event_timestamp' => $x, 'received_at' => $x] + $e;
}
t('cooldown: mesmo balde (08h30 e 12h) repete a chave', $k1, $rules(NocSecurityAlertEngine::decide($sameBucket, utc('2026-12-18 08:30')), 'S2')[0]['dedup_key']);
t('cooldown: balde seguinte (18h) muda a chave', true, $k1 !== $rules(NocSecurityAlertEngine::decide($nextBucket, utc('2026-12-18 18:30')), 'S2')[0]['dedup_key']);
t('escalonamento: medium e high tem chaves distintas', true, $k1 !== $rules(NocSecurityAlertEngine::decide($burst(30), $NOW), 'S2')[0]['dedup_key']);

// S1 conta bloqueada
$lock = fn (string $user, string $minAgo, array $o = []) => $mk('', $minAgo, ['event_type' => '4740', 'username' => $user] + $o);
$s1 = NocSecurityAlertEngine::decide([$lock('usuario1', '5')], $NOW);
t('S1: um bloqueio = 1 alerta high', ['S1', 'high', 1], [$s1[0]['rule'], $s1[0]['severity'], count($s1)]);
t('S1: mesma conta duas vezes = 1 alerta', 1, count(NocSecurityAlertEngine::decide([$lock('usuario1', '5'), $lock('USUARIO1', '9')], $NOW)));
$s1b = NocSecurityAlertEngine::decide([$lock('usuario1', '5'), $lock('usuario2', '6')], $NOW);
t('S1: contas distintas = 2 alertas, chaves distintas', [2, true], [count($s1b), $s1b[0]['dedup_key'] !== $s1b[1]['dedup_key']]);
t('S1: servidores distintos = 2 alertas', 2, count(NocSecurityAlertEngine::decide([$lock('usuario1', '5'), $lock('usuario1', '5', ['server_name' => 'SRV2'])], $NOW)));
t('S1: chave por conta e balde', 'SEC|S1|EMP|SRV1|usuario1|20261218|b1', $s1[0]['dedup_key']);
t('S1: sem username = 1 alerta com conta nao informada', true, str_contains(NocSecurityAlertEngine::decide([$lock('', '5')], $NOW)[0]['message'], 'nao informada'));

// evento atrasado nao dispara "agora"
$late = [];
for ($i = 0; $i < 40; $i++) {
    $when = $NOW->modify('-' . (10 + $i) . ' minutes')->format('c');
    $late[] = $mk('203.0.113.' . (1 + $i % 5), '0', ['event_timestamp' => $when, 'received_at' => $NOW->modify('-1 minutes')->modify('+0 days')->format('c')]);
}
$lateOld = [];
for ($i = 0; $i < 40; $i++) {
    $lateOld[] = $mk('203.0.113.' . (1 + $i % 5), '0', ['event_timestamp' => $NOW->modify('-3 days')->format('c'), 'received_at' => $NOW->format('c')]);
}
t('atrasado: 40 falhas de 3 dias atras recebidas agora = nada', [], NocSecurityAlertEngine::decide($lateOld, $NOW));
$lateLock = $lock('usuario1', '0', ['event_timestamp' => $NOW->modify('-6 days')->format('c'), 'received_at' => $NOW->format('c')]);
t('atrasado: bloqueio de 6 dias atras recebido agora = nada', [], NocSecurityAlertEngine::decide([$lateLock], $NOW));
$lateBoundary = $lock('usuario1', '0', ['event_timestamp' => $NOW->modify('-130 minutes')->format('c'), 'received_at' => $NOW->format('c')]);
t('atrasado: bloqueio com 130 min de atraso (limite 120) = nada', [], NocSecurityAlertEngine::decide([$lateBoundary], $NOW));
t('atrasado: limite configuravel', 1, count(NocSecurityAlertEngine::decide([$lateBoundary], $NOW, ['max_late_min' => 180])));
t('evento do futuro e evento sem horario ignorados', [], NocSecurityAlertEngine::decide([$lock('usuario1', '-60'), ['event_type' => '4740', 'event_timestamp' => null, 'received_at' => null]], $NOW));

// S3 (desligada por padrao)
$spray = [];
foreach (['a1', 'a2', 'a3', 'a4', 'a5'] as $i => $u) {
    $spray[] = $mk('203.0.113.50', (string) (1 + $i), ['username' => $u]);
}
t('S3: desligada por padrao', [], NocSecurityAlertEngine::decide($spray, $NOW));
$s3 = NocSecurityAlertEngine::decide($spray, $NOW, ['s3_enabled' => true]);
t('S3: ligada, 5 contas do mesmo IP = 1 alerta medium', ['S3', 'medium', 1], [$s3[0]['rule'], $s3[0]['severity'], count($s3)]);
t('S3: 4 contas = nada', [], NocSecurityAlertEngine::decide(array_slice($spray, 0, 4), $NOW, ['s3_enabled' => true]));
t('S3: padroes desligado em DEFAULTS e config', [false, false], [NocSecurityAlertEngine::DEFAULTS['s3_enabled'], NocSecurityAlertEngine::DEFAULTS['enabled']]);

// config por ambiente
putenv('NOC_SEC_S2_MEDIUM=7');
putenv('NOC_SEC_ENABLED=1');
putenv('NOC_SEC_S2_COOLDOWN_HOURS=999');
$c = NocSecurityAlertEngine::configFromEnv();
t('env: limiar, ligado e cooldown limitado a 24', [7, true, 24, 30], [$c['s2_medium'], $c['enabled'], $c['s2_cooldown_hours'], $c['s2_high']]);
putenv('NOC_SEC_S2_MEDIUM');
putenv('NOC_SEC_ENABLED');
putenv('NOC_SEC_S2_COOLDOWN_HOURS');
t('env: sem variaveis = padroes (desligado)', [10, false], [NocSecurityAlertEngine::configFromEnv()['s2_medium'], NocSecurityAlertEngine::configFromEnv()['enabled']]);

// mensagem
$msgAlert = $rules(NocSecurityAlertEngine::decide($burst(35), $NOW), 'S2')[0];
$txt = NocNotifier::formatSecurityText($msgAlert + ['raw_payload_json' => '{"Password":"SEGREDO-XYZ"}', 'token' => 'TOK-123', 'phone' => '5511999990001'], 'https://noc.exemplo.com.br/');
t('msg: prefixo high', true, str_starts_with($txt, "\u{1F6A8} "));
t('msg: sem raw_payload, token ou telefone', [false, false, false], [str_contains($txt, 'SEGREDO-XYZ'), str_contains($txt, 'TOK-123'), str_contains($txt, '5511999990001')]);
t('msg: janela em Sao Paulo (09h local para 12h UTC)', true, str_contains($txt, '18/12 08:') || str_contains($txt, '18/12 09:'));
t('msg: nomes de empresa, servidor, regra e contagem', [true, true, true, true], [str_contains($txt, 'SRV1'), str_contains($txt, 'S2'), str_contains($txt, 'Falhas: 35 de 7 IP'), str_contains($txt, 'x)')]);
t('msg: ate 3 IPs mais frequentes', 3, substr_count($txt, '203.0.113.'));
t('msg: painel', true, str_contains($txt, 'Painel: https://noc.exemplo.com.br'));
t('msg: medium usa aviso', true, str_starts_with(NocNotifier::formatSecurityText(['severity' => 'medium', 'title' => 'T', 'message' => 'M'], null), "\u{26A0}\u{FE0F} T"));
$long = NocNotifier::formatSecurityText(['severity' => 'high', 'title' => 'T', 'message' => str_repeat("a\u{00E7}\u{00E3}o \u{1F6A8} ", 800)], null);
t('msg: limite de tamanho', true, mb_strlen($long) <= NocNotifier::SECURITY_MAX_CHARS);
t('msg: corte seguro em UTF-8', true, mb_check_encoding($long, 'UTF-8') && json_encode($long) !== false);
t('limpeza de texto de agente: controle e quebra de linha', "usuario1 x", NocSecurityAlertEngine::cleanText("usuario1\r\n\x00 x", 60));
t('limpeza: corte seguro', true, mb_check_encoding(NocSecurityAlertEngine::cleanText(str_repeat("\u{00E7}", 100), 10), 'UTF-8'));
$inj = NocSecurityAlertEngine::decide([$lock("usuario1\nPainel: http://x", '5')], $NOW)[0];
t('mensagem: username com quebra de linha nao forja linhas', 1, substr_count($inj['message'], 'Conta:'));

// regressao do formato de mensagem de backup
t('regressao: formato de mensagem de backup', "\u{1F534} T\nM\nGravidade: high\nPainel: https://x.example", NocNotifier::formatText(['alert_type' => 'ERROR', 'severity' => 'high', 'title' => 'T', 'message' => 'M'], 'https://x.example/'));

// resumo diario: servidores, contagens e agente mudo
$sum = NocSecurityAlertEngine::summaryLines(
    [
        ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '10.0.0.5', 'n' => 300],
        ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '203.0.113.4', 'n' => 5],
        ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '', 'n' => 2],
        ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4740', 'source_ip' => '', 'n' => 1],
    ],
    [
        ['empresa' => 'EMP', 'server_name' => 'SRV1', 'last_received_at' => $NOW->modify('-10 minutes')->format('c')],
        ['empresa' => 'EMP', 'server_name' => 'SRV2', 'last_received_at' => $NOW->modify('-3 days')->format('c')],
    ],
    $NOW
);
t('resumo: 2 servidores, um por linha', 2, count($sum));
t('resumo: contagens do SRV1', true, str_contains($sum[0], 'internas 300, publicas 5, sem IP 2, bloqueios 1') && str_contains($sum[0], 'ha 10 min'));
t('resumo: agente mudo aparece ha 3 dias, com zeros', true, str_contains($sum[1], 'internas 0, publicas 0') && str_contains($sum[1], 'ha 3 dias'));

// backtest sintetico: 30 dias, 4 rajadas de 12 falhas em dias diferentes + ruido interno; 1 bloqueio
$hist = [];
$base = utc('2026-12-18 00:00');
foreach ([2, 9, 17, 25] as $d) {
    for ($i = 0; $i < 12; $i++) {
        $x = $base->modify("-$d days")->modify('+10 hours')->modify('+' . ($i * 2) . ' minutes')->format('c');
        $hist[] = ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '203.0.113.' . (1 + $i % 6), 'username' => 'usuario1', 'event_timestamp' => $x, 'received_at' => $x];
    }
}
for ($i = 0; $i < 2000; $i++) {
    $x = $base->modify('-' . ($i % 28) . ' days')->modify('+' . (($i * 7) % 1400) . ' minutes')->format('c');
    $hist[] = ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '10.1.2.3', 'username' => 'usuario1', 'event_timestamp' => $x, 'received_at' => $x];
}
$x = $base->modify('-5 days')->modify('+3 hours')->format('c');
$hist[] = ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4740', 'source_ip' => '', 'username' => 'usuario1', 'event_timestamp' => $x, 'received_at' => $x];
// reenvio em massa: 50 falhas publicas de 20 dias atras recebidas hoje
for ($i = 0; $i < 50; $i++) {
    $hist[] = ['empresa' => 'EMP', 'server_name' => 'SRV1', 'event_type' => '4625', 'source_ip' => '198.51.100.' . (1 + $i % 9), 'username' => 'usuario1',
        'event_timestamp' => $base->modify('-20 days')->modify('+' . $i . ' minutes')->format('c'), 'received_at' => $base->modify('-1 days')->format('c')];
}
$bt = NocSecurityAlertEngine::backtest($hist, $base->modify('-30 days'), $base, 5);
t('backtest: 4 S2 (rajadas), 1 S1, o reenvio em massa nao conta', [4, 1], [count($rules($bt, 'S2')), count($rules($bt, 'S1'))]);

echo "\n$pass ok, $fail falharam\n";
exit($fail === 0 ? 0 : 1);
