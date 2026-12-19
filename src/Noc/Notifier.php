<?php

declare(strict_types=1);

/**
 * NOC v2 - notificador: envia os alertas pendentes (backup_alert_events.notified_at IS NULL).
 *
 * - Cada alerta e "reservado" no banco antes de enviar (send_attempts + last_attempt_at), entao duas
 *   execucoes ao mesmo tempo nao mandam a mesma mensagem duas vezes.
 * - Tenta os canais em ordem (WhatsApp primeiro, canal secundario depois). Falhou em todos: registra o
 *   erro, tenta de novo em alguns minutos e, depois de max_attempts, deixa o alerta pendente para o /health
 *   acusar (o vigia externo avisa por e-mail).
 * - Segredos (chave do Evolution) vem so de variavel de ambiente; nada e gravado no banco nem no Git.
 */
interface NocChannel
{
    public function name(): string;

    /** @return array{ok:bool,sent_to:?string,error:?string} */
    public function send(string $text, array $alert): array;
}

final class NocHttp
{
    /** @return array{status:int,body:string} status 0 = falha de rede */
    public static function request(string $method, string $url, array $headers, ?string $body, int $timeout = 15): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['status' => 0, 'body' => $err];
        }
        return ['status' => $status, 'body' => (string) $resp];
    }
}

final class NocWhatsappChannel implements NocChannel
{
    /** @var callable */
    private $http;

    /** @param list<string> $numbers numeros so com digitos, com DDI (ex.: 55 + DDD + numero) */
    public function __construct(
        private string $baseUrl,
        private string $instance,
        private string $apiKey,
        private array $numbers,
        ?callable $http = null
    ) {
        $this->http = $http ?? [NocHttp::class, 'request'];
    }

    public function name(): string
    {
        return 'whatsapp';
    }

    public function send(string $text, array $alert): array
    {
        if ($this->numbers === []) {
            return ['ok' => false, 'sent_to' => null, 'error' => 'sem_destinatarios'];
        }
        $url = rtrim($this->baseUrl, '/') . '/message/sendText/' . rawurlencode($this->instance);
        $okTo = [];
        $errs = [];
        foreach ($this->numbers as $n) {
            $payload = json_encode(['number' => $n, 'text' => $text], JSON_UNESCAPED_UNICODE);
            $r = ($this->http)('POST', $url, ['Content-Type: application/json', 'apikey: ' . $this->apiKey], $payload, 15);
            if ($r['status'] >= 200 && $r['status'] < 300) {
                $okTo[] = self::mask($n);
            } else {
                $errs[] = self::mask($n) . ':http' . $r['status'];
            }
        }
        if ($okTo === []) {
            return ['ok' => false, 'sent_to' => null, 'error' => implode(',', $errs)];
        }
        return ['ok' => true, 'sent_to' => implode(',', $okTo), 'error' => $errs === [] ? null : implode(',', $errs)];
    }

    /** Guarda so o final do numero (nao grava telefone completo no banco). */
    private static function mask(string $n): string
    {
        return '***' . substr($n, -4);
    }
}

/** Canal secundario generico: POST JSON {text,title,severity,type} para uma URL (ex.: ponte para e-mail/Telegram). */
final class NocWebhookChannel implements NocChannel
{
    /** @var callable */
    private $http;

    public function __construct(private string $url, private string $name = 'webhook', ?callable $http = null)
    {
        $this->http = $http ?? [NocHttp::class, 'request'];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function send(string $text, array $alert): array
    {
        $payload = json_encode([
            'text' => $text,
            'title' => (string) ($alert['title'] ?? ''),
            'severity' => (string) ($alert['severity'] ?? ''),
            'type' => (string) ($alert['alert_type'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);
        $r = ($this->http)('POST', $this->url, ['Content-Type: application/json'], $payload, 15);
        if ($r['status'] >= 200 && $r['status'] < 300) {
            return ['ok' => true, 'sent_to' => $this->name, 'error' => null];
        }
        return ['ok' => false, 'sent_to' => null, 'error' => 'http' . $r['status']];
    }
}

final class NocNotifier
{
    public static function formatText(array $alert, ?string $baseUrl): string
    {
        $prefix = match ((string) ($alert['alert_type'] ?? '')) {
            'ERROR', 'MISSED' => "\u{1F534}",
            'WARNING' => "\u{1F7E1}",
            'RECOVERY' => "\u{2705}",
            'REMINDER' => "\u{1F501}",
            default => "\u{2139}\u{FE0F}",
        };
        $text = $prefix . ' ' . trim((string) ($alert['title'] ?? '')) . "\n"
            . trim((string) ($alert['message'] ?? ''));
        $sev = trim((string) ($alert['severity'] ?? ''));
        if ($sev !== '' && $sev !== 'info') {
            $text .= "\nGravidade: " . $sev;
        }
        if ($baseUrl !== null && $baseUrl !== '') {
            $text .= "\nPainel: " . rtrim($baseUrl, '/');
        }
        return $text;
    }

    /** Limite de tamanho da mensagem de seguranca (WhatsApp aceita mais; mantemos curta). */
    public const SECURITY_MAX_CHARS = 1500;

    /**
     * Mensagem de alerta de seguranca. Usa so title/message/severity (nunca raw_payload_json, token ou telefone).
     * Corte seguro em UTF-8 (mb_*).
     */
    public static function formatSecurityText(array $alert, ?string $baseUrl): string
    {
        $prefix = match (strtolower((string) ($alert['severity'] ?? ''))) {
            'critical', 'high' => "\u{1F6A8}",
            'medium' => "\u{26A0}\u{FE0F}",
            default => "\u{2139}\u{FE0F}",
        };
        $text = $prefix . ' ' . trim((string) ($alert['title'] ?? '')) . "\n" . trim((string) ($alert['message'] ?? ''));
        $sev = trim((string) ($alert['severity'] ?? ''));
        if ($sev !== '') {
            $text .= "\nGravidade: " . $sev;
        }
        if ($baseUrl !== null && $baseUrl !== '') {
            $text .= "\nPainel: " . rtrim($baseUrl, '/');
        }
        if (mb_strlen($text) > self::SECURITY_MAX_CHARS) {
            $text = mb_substr($text, 0, self::SECURITY_MAX_CHARS - 1) . "\u{2026}";
        }
        return $text;
    }

    /**
     * Envia os alertas de seguranca pendentes (security_alert_events). Mesmo padrao de reserva atomica do
     * dispatchPending (UPDATE ... RETURNING); o caminho de backup nao e alterado.
     *
     * @param list<NocChannel> $channels
     * @return array{tried:int,sent:int,failed:int}
     */
    public static function dispatchPendingSecurity(
        PDO $pdo,
        array $channels,
        ?string $baseUrl,
        int $maxAttempts = 5,
        int $retryMinutes = 2,
        int $limit = 20
    ): array {
        $out = ['tried' => 0, 'sent' => 0, 'failed' => 0];
        if ($channels === []) {
            return $out;
        }
        $sel = $pdo->prepare(
            'SELECT id, rule, severity, title, message FROM security_alert_events
             WHERE notified_at IS NULL AND COALESCE(send_attempts, 0) < :max
               AND (last_attempt_at IS NULL OR last_attempt_at < now() - make_interval(mins => :retry))
             ORDER BY id LIMIT :lim'
        );
        $sel->bindValue(':max', $maxAttempts, PDO::PARAM_INT);
        $sel->bindValue(':retry', $retryMinutes, PDO::PARAM_INT);
        $sel->bindValue(':lim', $limit, PDO::PARAM_INT);
        $sel->execute();
        $pending = $sel->fetchAll(PDO::FETCH_ASSOC);

        $claim = $pdo->prepare(
            'UPDATE security_alert_events SET send_attempts = COALESCE(send_attempts, 0) + 1, last_attempt_at = now()
             WHERE id = :id AND notified_at IS NULL
               AND (last_attempt_at IS NULL OR last_attempt_at < now() - make_interval(mins => :retry))
             RETURNING id'
        );
        $done = $pdo->prepare(
            'UPDATE security_alert_events SET notified_at = now(), sent_via = :via, sent_to = :to, last_send_error = :err WHERE id = :id'
        );
        $fail = $pdo->prepare('UPDATE security_alert_events SET last_send_error = :err WHERE id = :id');

        foreach ($pending as $alert) {
            $claim->bindValue(':id', (int) $alert['id'], PDO::PARAM_INT);
            $claim->bindValue(':retry', $retryMinutes, PDO::PARAM_INT);
            $claim->execute();
            if ($claim->fetchColumn() === false) {
                continue; // outra execucao reservou
            }
            $out['tried']++;
            $text = self::formatSecurityText($alert, $baseUrl);
            $meta = ['title' => $alert['title'], 'severity' => $alert['severity'], 'alert_type' => 'SECURITY_' . $alert['rule']];
            $errors = [];
            $sent = false;
            foreach ($channels as $ch) {
                $r = $ch->send($text, $meta);
                if ($r['ok']) {
                    $done->execute([
                        ':via' => $ch->name(), ':to' => $r['sent_to'],
                        ':err' => $errors === [] ? null : implode(' | ', $errors), ':id' => $alert['id'],
                    ]);
                    $sent = true;
                    break;
                }
                $errors[] = $ch->name() . ':' . ($r['error'] ?? 'falha');
            }
            if ($sent) {
                $out['sent']++;
            } else {
                $out['failed']++;
                $fail->execute([':err' => mb_substr(implode(' | ', $errors), 0, 1000), ':id' => $alert['id']]);
            }
        }
        return $out;
    }

    /**
     * Envia os alertas pendentes. Devolve contadores para o log.
     *
     * @param list<NocChannel> $channels
     * @return array{tried:int,sent:int,failed:int}
     */
    public static function dispatchPending(
        PDO $pdo,
        array $channels,
        ?string $baseUrl,
        int $maxAttempts = 5,
        int $retryMinutes = 2,
        int $limit = 20
    ): array {
        $out = ['tried' => 0, 'sent' => 0, 'failed' => 0];
        if ($channels === []) {
            return $out;
        }

        $sel = $pdo->prepare(
            'SELECT id, alert_type, severity, title, message FROM backup_alert_events
             WHERE notified_at IS NULL AND COALESCE(send_attempts, 0) < :max
               AND (last_attempt_at IS NULL OR last_attempt_at < now() - make_interval(mins => :retry))
             ORDER BY id LIMIT :lim'
        );
        $sel->bindValue(':max', $maxAttempts, PDO::PARAM_INT);
        $sel->bindValue(':retry', $retryMinutes, PDO::PARAM_INT);
        $sel->bindValue(':lim', $limit, PDO::PARAM_INT);
        $sel->execute();
        $pending = $sel->fetchAll(PDO::FETCH_ASSOC);

        $claim = $pdo->prepare(
            'UPDATE backup_alert_events SET send_attempts = COALESCE(send_attempts, 0) + 1, last_attempt_at = now()
             WHERE id = :id AND notified_at IS NULL
               AND (last_attempt_at IS NULL OR last_attempt_at < now() - make_interval(mins => :retry))
             RETURNING id'
        );
        $done = $pdo->prepare(
            'UPDATE backup_alert_events SET notified_at = now(), sent_via = :via, sent_to = :to, last_send_error = :err WHERE id = :id'
        );
        $fail = $pdo->prepare('UPDATE backup_alert_events SET last_send_error = :err WHERE id = :id');

        foreach ($pending as $alert) {
            $claim->bindValue(':id', (int) $alert['id'], PDO::PARAM_INT);
            $claim->bindValue(':retry', $retryMinutes, PDO::PARAM_INT);
            $claim->execute();
            if ($claim->fetchColumn() === false) {
                continue; // outra execucao reservou
            }
            $out['tried']++;

            $text = self::formatText($alert, $baseUrl);
            $errors = [];
            $sent = false;
            foreach ($channels as $ch) {
                $r = $ch->send($text, $alert);
                if ($r['ok']) {
                    $done->execute([
                        ':via' => $ch->name(),
                        ':to' => $r['sent_to'],
                        ':err' => $errors === [] ? null : implode(' | ', $errors),
                        ':id' => $alert['id'],
                    ]);
                    $sent = true;
                    break;
                }
                $errors[] = $ch->name() . ':' . ($r['error'] ?? 'falha');
            }
            if ($sent) {
                $out['sent']++;
            } else {
                $out['failed']++;
                $fail->execute([':err' => mb_substr(implode(' | ', $errors), 0, 1000), ':id' => $alert['id']]);
            }
        }
        return $out;
    }
}
