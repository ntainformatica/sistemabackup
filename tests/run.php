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

echo "\n$pass ok, $fail falharam\n";
exit($fail === 0 ? 0 : 1);
