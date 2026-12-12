<?php

declare(strict_types=1);

/**
 * NOC v2 - POST /api/ingest-backup.php
 * Recebe o resultado de um backup (mesmo JSON que os agentes ja mandavam ao n8n).
 * Autenticacao: cabecalho X-NOC-Token (token de escopo "backup"). Sem sessao, sem cookie.
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/Env.php';
require_once dirname(__DIR__) . '/src/Noc/Tokens.php';
require_once dirname(__DIR__) . '/src/Noc/Ingest.php';
require_once dirname(__DIR__) . '/src/Noc/Tick.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    noc_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

try {
    $pdo = db();
    $agent = NocTokens::verify($pdo, NocTokens::fromServer($_SERVER), 'backup');
    if ($agent === null) {
        noc_json(401, ['ok' => false, 'error' => 'unauthorized']);
    }

    $v = NocIngest::validateBackup(noc_read_json_body());
    if (!$v['ok']) {
        noc_json(400, ['ok' => false, 'error' => $v['error'] ?? 'invalid_payload']);
    }

    $r = NocIngest::ingestBackup($pdo, $v['data']);
    if ($r['http'] === 200) {
        NocTick::setRuntime($pdo, 'last_ingest_at', gmdate('c'));
    }
    noc_json($r['http'], $r['body']);
} catch (Throwable $e) {
    error_log('noc ingest-backup: ' . $e->getMessage());
    noc_json(500, ['ok' => false, 'error' => 'internal_error']);
}
