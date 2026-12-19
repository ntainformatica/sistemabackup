<?php

declare(strict_types=1);

require_once __DIR__ . '/AlertEngine.php';
require_once __DIR__ . '/Notifier.php';
require_once __DIR__ . '/SecurityMonitor.php';

/**
 * NOC v2 - um ciclo do avaliador (rodar a cada ~5 minutos por tarefa agendada do Coolify):
 *   1) avalia cada job ativo (ERROR, MISSED, WARNING recorrente, RECOVERY, REMINDER);
 *   2) grava alerta + abre/fecha incidente em uma transacao por job;
 *   3) envia os alertas pendentes pelos canais configurados;
 *   4) manda o resumo diario (uma vez por dia, no horario configurado);
 *   5) grava o batimento (noc_runtime.last_tick_at) que o /health e o vigia externo conferem.
 */
final class NocTick
{
    private const JOBS_SQL = <<<'SQL'
SELECT
    c.id AS job_catalog_id, c.empresa, c.servidor, c.job, c.timezone, c.schedule_type, c.schedule_expr,
    c.expected_start_time, c.grace_minutes, c.early_tolerance_minutes, c.warning_policy, c.criticality, c.created_at,
    s.last_execution_id, s.last_seen_at, s.last_status_efetivo, s.consecutive_warning_count,
    s.consecutive_error_count, s.is_incident_open, s.incident_severity, s.missed_count,
    e.id AS execution_event_id, e.warning_signature, e.repository_locked, e.warnings_access_denied,
    e.warnings_file_in_use, e.warning_source_read, e.exit_code_backup, e.exit_code_forget,
    (SELECT max(a.created_at) FROM backup_alert_events a WHERE a.job_catalog_id = c.id) AS last_alert_at
FROM backup_job_catalog c
LEFT JOIN backup_job_state s ON s.job_catalog_id = c.id
LEFT JOIN backup_execution_events e ON e.id = s.last_execution_id
WHERE c.is_active = TRUE
ORDER BY c.empresa, c.servidor, c.job
SQL;

    /**
     * @param list<NocChannel> $channels
     * @param array<string,mixed> $opts reminder_hours, summary_hour, summary_tz, base_url, max_attempts
     * @return array<string,mixed>
     */
    public static function run(PDO $pdo, array $channels, DateTimeImmutable $nowUtc, array $opts = []): array
    {
        $report = ['evaluated' => 0, 'opened' => 0, 'resolved' => 0, 'reminded' => 0, 'skipped' => 0, 'errors' => 0];

        $jobs = $pdo->query(self::JOBS_SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jobs as $row) {
            $report['evaluated']++;
            try {
                $r = NocAlertEngine::decide($row, $nowUtc, ['reminder_hours' => $opts['reminder_hours'] ?? NocAlertEngine::DEFAULT_REMINDER_HOURS]);
                if ($r['decision'] === 'NOOP' || $r['alert'] === null) {
                    continue;
                }
                self::apply($pdo, $row, $r);
                $report[$r['decision'] === 'OPEN' ? 'opened' : ($r['decision'] === 'RESOLVE' ? 'resolved' : 'reminded')]++;
            } catch (Throwable $e) {
                $report['errors']++;
                error_log('noc tick job ' . ($row['job'] ?? '?') . ': ' . $e->getMessage());
            }
        }

        // alertas de seguranca: passo isolado; uma falha aqui nunca impede backups, envio nem batimento
        $sec = isset($opts['security']) && is_array($opts['security']) ? $opts['security'] : null;
        if ($sec !== null && !empty($sec['enabled'])) {
            try {
                $report['security'] = NocSecurityMonitor::evaluate($pdo, $nowUtc, $sec);
            } catch (Throwable $e) {
                $report['security'] = ['error' => 'avaliacao_falhou'];
                error_log('noc tick security: ' . $e->getMessage());
            }
        }

        $report['dispatch'] = NocNotifier::dispatchPending(
            $pdo,
            $channels,
            isset($opts['base_url']) ? (string) $opts['base_url'] : null,
            (int) ($opts['max_attempts'] ?? 5)
        );

        if ($sec !== null && !empty($sec['enabled'])) {
            try {
                $report['dispatch_security'] = NocNotifier::dispatchPendingSecurity(
                    $pdo,
                    $channels,
                    isset($opts['base_url']) ? (string) $opts['base_url'] : null,
                    (int) ($opts['max_attempts'] ?? 5)
                );
            } catch (Throwable $e) {
                $report['dispatch_security'] = ['error' => 'envio_falhou'];
                error_log('noc tick security dispatch: ' . $e->getMessage());
            }
        }

        $report['summary'] = self::maybeSendSummary($pdo, $channels, $nowUtc, $jobs, $opts);

        self::setRuntime($pdo, 'last_tick_at', $nowUtc->format('c'));
        return $report;
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $r */
    private static function apply(PDO $pdo, array $row, array $r): void
    {
        $a = $r['alert'];
        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO backup_alert_events (job_catalog_id, execution_event_id, alert_type, severity, dedup_key, title, message)
                 VALUES (:job, :ev, :type, :sev, :dedup, :title, :msg)
                 ON CONFLICT (dedup_key) DO NOTHING RETURNING id'
            );
            $ins->execute([
                ':job' => $a['job_catalog_id'],
                ':ev' => $a['execution_event_id'],
                ':type' => $a['alert_type'],
                ':sev' => $a['severity'],
                ':dedup' => $a['dedup_key'],
                ':title' => $a['title'],
                ':msg' => $a['message'],
            ]);

            if ($r['decision'] === 'OPEN') {
                // job catalogado que nunca reportou pode nao ter linha de estado ainda
                $pdo->prepare(
                    'INSERT INTO backup_job_state (job_catalog_id, consecutive_warning_count, consecutive_error_count, missed_count, is_incident_open, updated_at)
                     SELECT :id, 0, 0, 0, FALSE, now()
                     WHERE NOT EXISTS (SELECT 1 FROM backup_job_state WHERE job_catalog_id = :id2)'
                )->execute([':id' => $a['job_catalog_id'], ':id2' => $a['job_catalog_id']]);
                $pdo->prepare(
                    'UPDATE backup_job_state SET is_incident_open = TRUE, incident_severity = :sev,
                        missed_count = CASE WHEN :type = \'MISSED\' THEN GREATEST(missed_count, 1) ELSE missed_count END,
                        last_warning_signature = CASE WHEN :type2 = \'WARNING\' THEN :sig ELSE last_warning_signature END,
                        updated_at = now()
                     WHERE job_catalog_id = :job'
                )->execute([
                    ':sev' => $r['incident_severity'],
                    ':type' => $a['alert_type'],
                    ':type2' => $a['alert_type'],
                    ':sig' => $a['alert_type'] === 'WARNING' ? NocAlertEngine::warningSignature($row) : null,
                    ':job' => $a['job_catalog_id'],
                ]);
            } elseif ($r['decision'] === 'RESOLVE') {
                $pdo->prepare(
                    'UPDATE backup_job_state SET is_incident_open = FALSE, incident_severity = NULL, missed_count = 0, updated_at = now()
                     WHERE job_catalog_id = :job'
                )->execute([':job' => $a['job_catalog_id']]);
                $pdo->prepare(
                    'UPDATE backup_alert_events SET resolved_at = now()
                     WHERE job_catalog_id = :job AND resolved_at IS NULL AND alert_type NOT IN (\'RECOVERY\')'
                )->execute([':job' => $a['job_catalog_id']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resumo diario: uma mensagem curta por dia com o estado de todos os jobs.
     *
     * @param list<NocChannel> $channels
     * @param array<int,array<string,mixed>> $jobs
     * @return string sent|skipped|failed
     */
    private static function maybeSendSummary(PDO $pdo, array $channels, DateTimeImmutable $nowUtc, array $jobs, array $opts): string
    {
        $hour = (int) ($opts['summary_hour'] ?? -1);
        if ($hour < 0 || $channels === []) {
            return 'skipped';
        }
        $tz = new DateTimeZone((string) ($opts['summary_tz'] ?? 'America/Sao_Paulo'));
        $local = $nowUtc->setTimezone($tz);
        if ((int) $local->format('G') < $hour) {
            return 'skipped';
        }
        $key = 'daily_summary_' . $local->format('Ymd');
        if (self::getRuntime($pdo, $key) !== null) {
            return 'skipped';
        }
        // reserva o dia antes de enviar: se o envio falhar, o proximo ciclo nao repete a mensagem
        self::setRuntime($pdo, $key, $nowUtc->format('c'));

        $lines = [];
        $bad = 0;
        foreach ($jobs as $j) {
            $r = NocAlertEngine::decide($j, $nowUtc, ['reminder_hours' => 0]);
            $eff = (string) ($j['last_status_efetivo'] ?? '');
            $ok = ($eff === 'OK' && !$r['overdue'] && !self::truthy($j['is_incident_open'] ?? false));
            if (!$ok) {
                $bad++;
            }
            $lines[] = ($ok ? "\u{2705} " : "\u{1F534} ") . $j['job'] . ' (' . $j['servidor'] . ')'
                . ($eff !== '' ? ': ' . $eff : ': sem execucao') . ($r['overdue'] ? ', atrasado' : '');
        }
        $head = $bad === 0
            ? "\u{2705} Resumo dos backups de " . $local->format('d/m') . ": tudo certo."
            : "\u{26A0}\u{FE0F} Resumo dos backups de " . $local->format('d/m') . ": " . $bad . ' com problema.';
        $text = $head . "\n" . implode("\n", $lines);

        // linha de seguranca por servidor (D-S3); falha aqui nao derruba o resumo de backups
        $secCfg = isset($opts['security']) && is_array($opts['security']) ? $opts['security'] : null;
        if ($secCfg !== null && !empty($secCfg['summary'])) {
            try {
                $secLines = NocSecurityMonitor::summaryLines($pdo, $nowUtc);
                if ($secLines !== []) {
                    $text .= "\n\n" . implode("\n", $secLines);
                }
            } catch (Throwable $e) {
                error_log('noc summary security: ' . $e->getMessage());
            }
        }

        foreach ($channels as $ch) {
            $r = $ch->send($text, ['title' => 'Resumo diario', 'severity' => 'info', 'alert_type' => 'SUMMARY']);
            if ($r['ok']) {
                return 'sent';
            }
        }
        return 'failed';
    }

    private static function truthy(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
    }

    public static function setRuntime(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare(
            'INSERT INTO noc_runtime (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute([':k' => $key, ':v' => $value]);
    }

    public static function getRuntime(PDO $pdo, string $key): ?string
    {
        $st = $pdo->prepare('SELECT value FROM noc_runtime WHERE key = :k');
        $st->execute([':k' => $key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }
}
