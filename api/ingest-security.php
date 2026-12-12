<?php

declare(strict_types=1);

/**
 * NOC v2 - POST /api/ingest-security.php
 * Recebe eventos de seguranca (login, falha de logon etc.).
 * Autenticacao: X-NOC-Token ou X-Webhook-Token (token de escopo "security").
 */

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/Env.php';
require_once dirname(__DIR__) . '/src/Noc/Tokens.php';
require_once dirname(__DIR__) . '/src/Noc/Ingest.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    noc_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

try {
    $pdo = db();
    if (NocTokens::verify($pdo, NocTokens::fromServer($_SERVER), 'security') === null) {
        noc_json(401, ['ok' => false, 'error' => 'unauthorized']);
    }

    $v = NocIngest::validateSecurity(noc_read_json_body());
    if (!$v['ok']) {
        noc_json(400, ['ok' => false, 'error' => $v['error'] ?? 'invalid_payload']);
    }

    $r = NocIngest::ingestSecurity($pdo, $v['data']);
    noc_json($r['http'], $r['body']);
} catch (Throwable $e) {
    error_log('noc ingest-security: ' . $e->getMessage());
    noc_json(500, ['ok' => false, 'error' => 'internal_error']);
}
