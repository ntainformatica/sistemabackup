<?php

declare(strict_types=1);

/**
 * NOC v2 - aplica a migracao SQL da fase 1 (idempotente) usando a mesma conexao do app:
 *   php bin/migrate.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';

$file = dirname(__DIR__) . '/sql/noc_v2_phase1.sql';
$sql = file_get_contents($file);
if ($sql === false) {
    fwrite(STDERR, "nao achei $file\n");
    exit(1);
}

try {
    db()->exec($sql);
    echo "migracao noc_v2_phase1 aplicada\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'migracao falhou (nada foi gravado): ' . $e->getMessage() . "\n");
    exit(2);
}
