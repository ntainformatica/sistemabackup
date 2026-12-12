<?php

declare(strict_types=1);

require_once __DIR__ . '/Schedule.php';

/**
 * NOC v2 - motor de decisao de alertas (funcao pura, sem banco, sem rede).
 *
 * Substitui o "CODE - Decidir acao do alerta" do workflow do n8n e acrescenta:
 * - MISSED: job que nao reportou dentro da janela esperada (antes nao existia);
 * - REMINDER: lembrete enquanto o incidente continua aberto;
 * - RECOVERY: aviso de volta ao normal (antes so fechava o registro, sem mensagem);
 * - chave de deduplicacao que inclui o evento/dia, para um erro igual voltar a alertar.
 *
 * Decisoes devolvidas: OPEN | RESOLVE | REMIND | NOOP.
 */
final class NocAlertEngine
{
    public const DEFAULT_EARLY_TOLERANCE_MINUTES = 360;
    public const DEFAULT_REMINDER_HOURS = 12;

    /**
     * @param array<string,mixed> $row linha do job (catalogo + estado + ultimo evento + last_alert_at)
     * @param array<string,mixed> $opts reminder_hours (int)
     * @return array{decision:string,alert:?array<string,mixed>,overdue:bool,expected_start:?string,incident_severity:?string}
     */
    public static function decide(array $row, DateTimeImmutable $nowUtc, array $opts = []): array
    {
        $reminderHours = (int) ($opts['reminder_hours'] ?? self::DEFAULT_REMINDER_HOURS);
        $status = self::str($row['last_status_efetivo'] ?? null);
        $incidentOpen = self::toBool($row['is_incident_open'] ?? false);
        $tz = self::str($row['timezone'] ?? null) ?: 'UTC';

        [$overdue, $expectedStart] = self::computeOverdue($row, $nowUtc);

        $base = [
            'decision' => 'NOOP',
            'alert' => null,
            'overdue' => $overdue,
            'expected_start' => $expectedStart?->format('Y-m-d\TH:i:s\Z'),
            'incident_severity' => null,
        ];

        if (!$incidentOpen) {
            // 1) ERROR no ultimo evento
            if ($status === 'ERROR') {
                $sig = self::errorSignature($row);
                $base['decision'] = 'OPEN';
                $base['incident_severity'] = self::severity($row, 'ERROR');
                $base['alert'] = self::alert(
                    $row,
                    'ERROR',
                    $base['incident_severity'],
                    'ERROR|' . self::id($row) . '|' . $sig . '|ev' . self::str($row['execution_event_id'] ?? null),
                    'Backup FALHOU: ' . self::str($row['empresa'] ?? null),
                    'Job ' . self::str($row['job'] ?? null) . ' em ' . self::str($row['servidor'] ?? null)
                        . '. Motivo: ' . $sig . '. Ultima execucao: ' . self::fmt($row['last_seen_at'] ?? null, $tz) . '.'
                );
                return $base;
            }

            // 2) MISSED: nao reportou na janela esperada
            if ($overdue && $expectedStart !== null) {
                $base['decision'] = 'OPEN';
                $base['incident_severity'] = self::severity($row, 'MISSED');
                $base['alert'] = self::alert(
                    $row,
                    'MISSED',
                    $base['incident_severity'],
                    'MISSED|' . self::id($row) . '|' . $expectedStart->setTimezone(new DateTimeZone($tz))->format('Ymd'),
                    'Backup NAO RODOU: ' . self::str($row['empresa'] ?? null),
                    'Job ' . self::str($row['job'] ?? null) . ' em ' . self::str($row['servidor'] ?? null)
                        . ' deveria ter rodado ' . self::fmt($expectedStart->format('c'), $tz)
                        . ' e nao reportou. Ultimo contato: ' . self::fmt($row['last_seen_at'] ?? null, $tz) . '.'
                );
                return $base;
            }

            // 3) WARNING recorrente
            if (
                $status === 'WARNING'
                && self::str($row['warning_policy'] ?? null) === 'track'
                && (int) ($row['consecutive_warning_count'] ?? 0) >= 2
            ) {
                $sig = self::warningSignature($row);
                $base['decision'] = 'OPEN';
                $base['incident_severity'] = self::severity($row, 'WARNING');
                $base['alert'] = self::alert(
                    $row,
                    'WARNING',
                    $base['incident_severity'],
                    'WARNING|' . self::id($row) . '|' . $sig . '|ev' . self::str($row['execution_event_id'] ?? null),
                    'Backup com AVISO repetido: ' . self::str($row['empresa'] ?? null),
                    'Job ' . self::str($row['job'] ?? null) . ' em ' . self::str($row['servidor'] ?? null)
                        . ': aviso "' . $sig . '" em ' . (int) ($row['consecutive_warning_count'] ?? 0)
                        . ' execucoes seguidas. Os dados foram copiados, mas vale conferir.'
                );
                return $base;
            }

            return $base;
        }

        // Incidente aberto: volta ao normal?
        if ($status === 'OK' && !$overdue) {
            $base['decision'] = 'RESOLVE';
            $base['alert'] = self::alert(
                $row,
                'RECOVERY',
                'info',
                'RECOVERY|' . self::id($row) . '|' . $nowUtc->format('YmdHi'),
                'Backup normalizado: ' . self::str($row['empresa'] ?? null),
                'Job ' . self::str($row['job'] ?? null) . ' em ' . self::str($row['servidor'] ?? null)
                    . ' voltou ao normal (execucao ' . self::fmt($row['last_seen_at'] ?? null, $tz) . ').'
            );
            return $base;
        }

        // Continua com problema: lembrete a cada N horas
        $lastAlertAt = self::parse($row['last_alert_at'] ?? null);
        if ($reminderHours > 0 && $lastAlertAt !== null) {
            $ageSeconds = $nowUtc->getTimestamp() - $lastAlertAt->getTimestamp();
            if ($ageSeconds >= $reminderHours * 3600) {
                $base['decision'] = 'REMIND';
                $base['incident_severity'] = self::str($row['incident_severity'] ?? null) ?: 'high';
                $base['alert'] = self::alert(
                    $row,
                    'REMINDER',
                    $base['incident_severity'],
                    'REMINDER|' . self::id($row) . '|' . $nowUtc->format('YmdH'),
                    'Backup continua com problema: ' . self::str($row['empresa'] ?? null),
                    'Job ' . self::str($row['job'] ?? null) . ' em ' . self::str($row['servidor'] ?? null)
                        . ' segue sem normalizar. Estado: ' . ($status !== '' ? $status : 'sem execucao')
                        . ($overdue ? ' (atrasado)' : '') . '. Ultimo contato: '
                        . self::fmt($row['last_seen_at'] ?? null, $tz) . '.'
                );
                return $base;
            }
        }

        return $base;
    }

    /** @return array{0:bool,1:?DateTimeImmutable} */
    public static function computeOverdue(array $row, DateTimeImmutable $nowUtc): array
    {
        $expected = NocSchedule::lastExpectedStart(
            $nowUtc,
            self::str($row['timezone'] ?? null) ?: 'UTC',
            self::str($row['schedule_type'] ?? null),
            isset($row['schedule_expr']) ? (string) $row['schedule_expr'] : null,
            self::str($row['expected_start_time'] ?? null) ?: '00:00:00'
        );
        if ($expected === null) {
            return [false, null];
        }

        $grace = (int) ($row['grace_minutes'] ?? 0);
        $deadline = $expected->modify('+' . $grace . ' minutes');
        if ($nowUtc <= $deadline) {
            return [false, $expected];
        }

        $early = (int) ($row['early_tolerance_minutes'] ?? self::DEFAULT_EARLY_TOLERANCE_MINUTES);
        $lastSeen = self::parse($row['last_seen_at'] ?? null);

        if ($lastSeen === null) {
            // nunca reportou: so conta como atraso se o job ja existia antes da janela vencer
            $created = self::parse($row['created_at'] ?? null);
            if ($created !== null && $created > $deadline) {
                return [false, $expected];
            }
            return [true, $expected];
        }

        $threshold = $expected->modify('-' . $early . ' minutes');
        return [$lastSeen < $threshold, $expected];
    }

    public static function warningSignature(array $r): string
    {
        $given = trim(self::str($r['warning_signature'] ?? null));
        if ($given !== '') {
            return $given;
        }
        if (self::toBool($r['repository_locked'] ?? false)) {
            return 'repository_locked';
        }
        if ((int) ($r['warnings_file_in_use'] ?? 0) > 0) {
            return 'file_in_use';
        }
        if ((int) ($r['warnings_access_denied'] ?? 0) > 0) {
            return 'access_denied';
        }
        if (self::toBool($r['warning_source_read'] ?? false)) {
            return 'source_read_warning';
        }
        if (isset($r['exit_code_backup']) && $r['exit_code_backup'] !== '') {
            return 'exit_code_backup:' . $r['exit_code_backup'];
        }
        return 'generic_warning';
    }

    public static function errorSignature(array $r): string
    {
        if (self::toBool($r['repository_locked'] ?? false)) {
            return 'repository_locked';
        }
        if (isset($r['exit_code_backup']) && $r['exit_code_backup'] !== '') {
            return 'exit_code_backup:' . $r['exit_code_backup'];
        }
        if (isset($r['exit_code_forget']) && $r['exit_code_forget'] !== '') {
            return 'exit_code_forget:' . $r['exit_code_forget'];
        }
        return 'generic_error';
    }

    private static function severity(array $r, string $type): string
    {
        if (($type === 'ERROR' || $type === 'WARNING') && self::toBool($r['repository_locked'] ?? false)) {
            return 'critical';
        }
        $c = self::str($r['criticality'] ?? null);
        return $c !== '' ? $c : 'high';
    }

    /** @return array<string,mixed> */
    private static function alert(array $row, string $type, string $severity, string $dedup, string $title, string $message): array
    {
        return [
            'job_catalog_id' => (int) ($row['job_catalog_id'] ?? 0),
            'execution_event_id' => isset($row['execution_event_id']) && $row['execution_event_id'] !== ''
                ? (int) $row['execution_event_id'] : null,
            'alert_type' => $type,
            'severity' => $severity,
            'dedup_key' => $dedup,
            'title' => $title,
            'message' => $message,
        ];
    }

    private static function id(array $row): string
    {
        return self::str($row['empresa'] ?? null) . '|' . self::str($row['servidor'] ?? null) . '|' . self::str($row['job'] ?? null);
    }

    private static function fmt(mixed $ts, string $tz): string
    {
        $dt = self::parse($ts);
        if ($dt === null) {
            return 'nunca';
        }
        try {
            return $dt->setTimezone(new DateTimeZone($tz))->format('d/m H:i');
        } catch (Exception $e) {
            return $dt->format('d/m H:i') . ' UTC';
        }
    }

    private static function parse(mixed $ts): ?DateTimeImmutable
    {
        if ($ts === null || $ts === '') {
            return null;
        }
        try {
            return new DateTimeImmutable((string) $ts);
        } catch (Exception $e) {
            return null;
        }
    }

    private static function str(mixed $v): string
    {
        return $v === null ? '' : trim((string) $v);
    }

    private static function toBool(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
    }
}
