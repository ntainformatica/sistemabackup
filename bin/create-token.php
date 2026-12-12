<?php

declare(strict_types=1);

/**
 * NOC v2 - cria um token de agente. O token aparece UMA vez, aqui; no banco fica so o hash.
 *   php bin/create-token.php "piloto-matriz" backup
 *   escopos: backup | security | health
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/src/Noc/Tokens.php';

$name = $argv[1] ?? '';
$scope = $argv[2] ?? '';
if ($name === '' || !in_array($scope, NocTokens::SCOPES, true)) {
    fwrite(STDERR, "uso: php bin/create-token.php \"<nome do agente>\" <backup|security|health>\n");
    exit(1);
}

$token = NocTokens::create(db(), $name, $scope);
echo "Token criado para '$name' (escopo $scope). Guarde agora; ele nao sera mostrado de novo:\n$token\n";
