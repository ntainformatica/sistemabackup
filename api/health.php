<?php

declare(strict_types=1);

/**
 * NOC v2 - GET /api/health.php
 * Estado do proprio NOC, para o vigia externo (cron na HostGator) e para o Coolify.
 * Exige X-NOC-Token de escopo "health". Devolve 200 se tudo certo, 503 se algo precisa de atencao.
 * Nao expoe nomes de empresa, servidor nem conteudo de alerta.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/Env.php';
require_once dirname(__DIR__) . '/src/Noc/Tokens.php';
require_once dirname(__DIR__) . '/src/Noc/Tick.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    noc_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

try {
    $pdo = db();
    if (NocTokens::verify($pdo, NocTokens::fromServer($_SERVER), 'health') === null) {
        noc_json(401, ['ok' => false, 'error' => 'unauthorized']);
    }

    $maxTickAgeMin = (int) (noc_env('NOC_HEALTH_MAX_TICK_AGE_MIN', '15') ?? '15');
    $maxAttempts = (int) (noc_env('NOC_MAX_ATTEMPTS', '5') ?? '5');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $lastTick = NocTick::getRuntime($pdo, 'last_tick_at');
    $lastIngest = NocTick::getRuntime($pdo, 'last_ingest_at');
    $tickAge = $lastTick !== null ? (int) floor(($now->getTimestamp() - (new DateTimeImmutable($lastTick))->getTimestamp()) / 60) : null;

    $pending = (int) $pdo->query(
        'SELECT count(*) FROM backup_alert_events WHERE notified_at IS NULL AND COALESCE(send_attempts, 0) < ' . $maxAttempts
    )->fetchColumn();
    $failed = (int) $pdo->query(
        'SELECT count(*) FROM backup_alert_events WHERE notified_at IS NULL AND COALESCE(send_attempts, 0) >= ' . $maxAttempts
    )->fetchColumn();
    $incidents = (int) $pdo->query('SELECT count(*) FROM backup_job_state WHERE is_incident_open = TRUE')->fetchColumn();

    $problems = [];
    if ($tickAge === null) {
        $problems[] = 'tick_never_ran';
    } elseif ($tickAge > $maxTickAgeMin) {
        $problems[] = 'tick_stale';
    }
    if ($failed > 0) {
        $problems[] = 'alerts_not_delivered';
    }

    noc_json($problems === [] ? 200 : 503, [
        'ok' => $problems === [],
        'problems' => $problems,
        'last_tick_at' => $lastTick,
        'last_tick_age_minutes' => $tickAge,
        'last_ingest_at' => $lastIngest,
        'alerts_pending' => $pending,
        'alerts_failed' => $failed,
        'incidents_open' => $incidents,
        'now' => $now->format('c'),
    ]);
} catch (Throwable $e) {
    error_log('noc health: ' . $e->getMessage());
    noc_json(503, ['ok' => false, 'problems' => ['database_or_internal_error']]);
}
