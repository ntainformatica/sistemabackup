<?php

declare(strict_types=1);

/**
 * NOC v2 - um ciclo do avaliador + notificador. Rodar a cada 5 minutos (tarefa agendada do Coolify):
 *   php bin/tick.php
 *
 * Variaveis de ambiente: DB_DSN, DB_USER, DB_PASS; NOC_EVOLUTION_URL, NOC_EVOLUTION_INSTANCE,
 * NOC_EVOLUTION_APIKEY, NOC_WA_TO (numeros separados por virgula); NOC_FALLBACK_WEBHOOK_URL (opcional);
 * NOC_BASE_URL, NOC_REMINDER_HOURS (12), NOC_SUMMARY_HOUR (8; -1 desliga), NOC_MAX_ATTEMPTS (5).
 * Seguranca (NOC_SEC_*): ver docs/NOC-V2-ARQUITETURA.md; NOC_SEC_ENABLED=1 liga os alertas S1/S2/S3.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/Env.php';
require_once dirname(__DIR__) . '/src/Noc/Channels.php';
require_once dirname(__DIR__) . '/src/Noc/Tick.php';
require_once dirname(__DIR__) . '/src/Noc/SecurityAlertEngine.php';

$lock = fopen(sys_get_temp_dir() . '/noc-tick.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "noc tick: outro ciclo em andamento, saindo\n");
    exit(0);
}

try {
    $report = NocTick::run(
        db(),
        NocChannels::fromEnv(),
        new DateTimeImmutable('now', new DateTimeZone('UTC')),
        [
            'reminder_hours' => (int) (noc_env('NOC_REMINDER_HOURS', '12') ?? '12'),
            'summary_hour' => (int) (noc_env('NOC_SUMMARY_HOUR', '8') ?? '8'),
            'base_url' => noc_env('NOC_BASE_URL'),
            'max_attempts' => (int) (noc_env('NOC_MAX_ATTEMPTS', '5') ?? '5'),
            'security' => NocSecurityAlertEngine::configFromEnv(), // alertas desligados ate NOC_SEC_ENABLED=1
        ]
    );
    echo json_encode(['ts' => gmdate('c')] + $report, JSON_UNESCAPED_UNICODE) . "\n";
    exit(($report['errors'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'noc tick falhou: ' . $e->getMessage() . "\n");
    exit(2);
}
