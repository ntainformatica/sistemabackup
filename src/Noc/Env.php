<?php

declare(strict_types=1);

/** NOC v2 - utilitarios minimos: variavel de ambiente e resposta JSON. */

function noc_env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    if ($v === false || $v === '') {
        return $default;
    }
    return $v;
}

/** @param array<string,mixed> $body */
function noc_json(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Le o corpo JSON de uma requisicao POST (limite de tamanho). @return array<string,mixed> */
function noc_read_json_body(int $maxBytes = 1048576): array
{
    $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > $maxBytes) {
        noc_json(413, ['ok' => false, 'error' => 'payload_too_large']);
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || $raw === '' || strlen($raw) > $maxBytes) {
        noc_json(400, ['ok' => false, 'error' => 'empty_or_too_large_body']);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        noc_json(400, ['ok' => false, 'error' => 'invalid_json']);
    }
    return $data;
}
