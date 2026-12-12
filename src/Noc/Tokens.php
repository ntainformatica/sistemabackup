<?php

declare(strict_types=1);

/**
 * NOC v2 - tokens de agente (um por servidor/agente), guardados so como hash SHA-256.
 *
 * O token em texto puro aparece UMA vez, na criacao (bin/create-token.php), e nunca e gravado no banco
 * nem no Git. Cada token tem um escopo: backup, security ou health.
 */
final class NocTokens
{
    public const SCOPES = ['backup', 'security', 'health'];

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Le o token do cabecalho X-NOC-Token (ou X-Webhook-Token, usado pelo agente de seguranca atual). */
    public static function fromServer(array $server): ?string
    {
        foreach (['HTTP_X_NOC_TOKEN', 'HTTP_X_WEBHOOK_TOKEN'] as $k) {
            if (isset($server[$k]) && is_string($server[$k]) && trim($server[$k]) !== '') {
                return trim($server[$k]);
            }
        }
        return null;
    }

    /**
     * @return array{id:int,name:string}|null
     */
    public static function verify(PDO $pdo, ?string $token, string $scope): ?array
    {
        if ($token === null || $token === '' || strlen($token) > 200) {
            return null;
        }
        $st = $pdo->prepare(
            'SELECT id, name FROM noc_agent_tokens WHERE token_hash = :h AND scope = :s AND is_active = TRUE LIMIT 1'
        );
        $st->execute([':h' => self::hash($token), ':s' => $scope]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $pdo->prepare('UPDATE noc_agent_tokens SET last_used_at = now() WHERE id = :id')->execute([':id' => $row['id']]);
        return ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }

    public static function create(PDO $pdo, string $name, string $scope): string
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('escopo invalido');
        }
        $token = bin2hex(random_bytes(24));
        $pdo->prepare('INSERT INTO noc_agent_tokens (name, scope, token_hash) VALUES (:n, :s, :h)')
            ->execute([':n' => $name, ':s' => $scope, ':h' => self::hash($token)]);
        return $token;
    }
}
