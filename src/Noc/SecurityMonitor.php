<?php

declare(strict_types=1);

require_once __DIR__ . '/SecurityAlertEngine.php';

/**
 * NOC v2 - camada de banco dos alertas de seguranca. A logica (limiares, cooldown, IP) fica em
 * NocSecurityAlertEngine; aqui so ha leitura de security_events e gravacao em security_alert_events.
 * Colunas de security_events conferidas em src/Noc/Ingest.php (INSERT de ingestSecurity).
 */
final class NocSecurityMonitor
{
    /** @return list<array<string,mixed>> */
    public static function fetchEvents(PDO $pdo, DateTimeImmutable $sinceUtc, DateTimeImmutable $untilUtc): array
    {
        $st = $pdo->prepare(
            "SELECT empresa, server_name, event_type, CAST(source_ip AS text) AS source_ip, username,
                    to_char(event_timestamp AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS event_timestamp,
                    to_char(received_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS received_at
             FROM security_events
             WHERE event_type IN ('4625', '4740')
               AND event_timestamp >= :since AND event_timestamp <= :until"
        );
        $st->execute([':since' => $sinceUtc->format('c'), ':until' => $untilUtc->format('c')]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Avalia e grava os alertas novos (dedup_key UNIQUE: repetir o ciclo nao duplica).
     *
     * @param array<string,mixed> $cfg
     * @return array{evaluated:int,created:int,skipped:int}
     */
    public static function evaluate(PDO $pdo, DateTimeImmutable $nowUtc, array $cfg): array
    {
        $out = ['evaluated' => 0, 'created' => 0, 'skipped' => 0];
        $look = max((int) $cfg['max_late_min'], (int) $cfg['s2_window_min'], (int) $cfg['s3_window_min']);
        $events = self::fetchEvents($pdo, $nowUtc->modify('-' . $look . ' minutes'), $nowUtc->modify('+5 minutes'));
        $out['evaluated'] = count($events);

        $ins = $pdo->prepare(
            'INSERT INTO security_alert_events (rule, empresa, server_name, severity, title, message, dedup_key, window_start, window_end, stats_json)
             VALUES (:rule, :emp, :srv, :sev, :title, :msg, :key, CAST(:ws AS timestamptz), CAST(:we AS timestamptz), CAST(:stats AS jsonb))
             ON CONFLICT (dedup_key) DO NOTHING RETURNING id'
        );
        foreach (NocSecurityAlertEngine::decide($events, $nowUtc, $cfg) as $a) {
            $ins->execute([
                ':rule' => $a['rule'], ':emp' => $a['empresa'], ':srv' => $a['server_name'], ':sev' => $a['severity'],
                ':title' => mb_substr($a['title'], 0, 500), ':msg' => $a['message'], ':key' => $a['dedup_key'],
                ':ws' => $a['window_start'], ':we' => $a['window_end'],
                ':stats' => json_encode($a['stats'], JSON_UNESCAPED_UNICODE) ?: '{}',
            ]);
            $out[$ins->fetchColumn() === false ? 'skipped' : 'created']++;
        }
        // marca d'agua informativa (so observabilidade; a consulta ja e limitada pela janela)
        NocTick::setRuntime($pdo, 'security_last_eval_at', $nowUtc->format('c'));
        return $out;
    }

    /** Linhas de seguranca do resumo diario (ultimas 24 h, por servidor). @return list<string> */
    public static function summaryLines(PDO $pdo, DateTimeImmutable $nowUtc): array
    {
        $st = $pdo->prepare(
            "SELECT empresa, server_name, event_type, CAST(source_ip AS text) AS source_ip, count(*) AS n
             FROM security_events
             WHERE event_type IN ('4625', '4740') AND event_timestamp >= :since AND event_timestamp <= :until
             GROUP BY empresa, server_name, event_type, source_ip"
        );
        $st->execute([':since' => $nowUtc->modify('-24 hours')->format('c'), ':until' => $nowUtc->modify('+5 minutes')->format('c')]);
        $grouped = $st->fetchAll(PDO::FETCH_ASSOC);
        $last = $pdo->query(
            "SELECT empresa, server_name, to_char(max(received_at) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_received_at
             FROM security_events GROUP BY empresa, server_name"
        )->fetchAll(PDO::FETCH_ASSOC);
        return NocSecurityAlertEngine::summaryLines($grouped, $last, $nowUtc);
    }
}
