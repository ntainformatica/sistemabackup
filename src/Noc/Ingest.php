<?php

declare(strict_types=1);

/**
 * NOC v2 - ingest dos agentes (substitui os webhooks do n8n).
 *
 * - validateBackup()/validateSecurity(): validacao pura (testavel sem banco).
 * - ingestBackup()/ingestSecurity(): gravacao com PDO, consultas preparadas e transacao.
 *
 * Diferencas em relacao ao fluxo do n8n:
 * - SQL parametrizado (o fluxo antigo interpolava texto no SQL);
 * - evento duplicado (mesmo event_uid) NAO volta a mexer nos contadores do estado;
 * - evento atrasado (timestamp_fim mais antigo que o ultimo visto) grava o historico, mas nao rebaixa o estado.
 */
final class NocIngest
{
    public const RAW_MAX_BYTES = 256000;
    private const BACKUP_STATUSES = ['OK', 'SUCCESS', 'WARNING', 'ERROR'];

    /**
     * @param array<string,mixed> $body
     * @return array{ok:bool,error?:string,data?:array<string,mixed>}
     */
    public static function validateBackup(array $body): array
    {
        foreach (['empresa', 'servidor', 'job'] as $k) {
            if (!isset($body[$k]) || !is_string($body[$k]) || trim($body[$k]) === '' || strlen($body[$k]) > 200) {
                return ['ok' => false, 'error' => 'missing_or_invalid_' . $k];
            }
        }

        $reported = strtoupper(trim((string) ($body['status'] ?? '')));
        if (!in_array($reported, self::BACKUP_STATUSES, true)) {
            return ['ok' => false, 'error' => 'invalid_status'];
        }
        $effective = $reported === 'ERROR' ? 'ERROR' : ($reported === 'WARNING' ? 'WARNING' : 'OK');

        $fim = self::ts($body['timestamp_fim'] ?? null);
        if ($fim === null) {
            return ['ok' => false, 'error' => 'invalid_timestamp_fim'];
        }
        $inicio = self::ts($body['timestamp_inicio'] ?? null) ?? $fim;

        $empresa = trim($body['empresa']);
        $servidor = trim($body['servidor']);
        $job = trim($body['job']);

        $uid = isset($body['event_uid']) && is_string($body['event_uid']) && trim($body['event_uid']) !== ''
            ? substr(trim($body['event_uid']), 0, 190)
            : 'auto-' . sha1($empresa . '|' . $servidor . '|' . $job . '|' . $fim);

        $raw = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($raw === false) {
            $raw = '{}';
        }
        if (strlen($raw) > self::RAW_MAX_BYTES) {
            $raw = json_encode(['_truncated' => true, '_bytes_original' => strlen($raw)]);
        }

        return [
            'ok' => true,
            'data' => [
                'empresa' => $empresa,
                'servidor' => $servidor,
                'job' => $job,
                'event_uid' => $uid,
                'schema_version' => self::s($body['schema_version'] ?? '1.0', 20) ?? '1.0',
                'timestamp_inicio' => $inicio,
                'timestamp_fim' => $fim,
                'duracao_segundos' => max(0, (int) ($body['duracao_segundos'] ?? 0)),
                'repositorio' => self::s($body['repositorio'] ?? '', 2000) ?? '',
                'status_reportado' => $reported,
                'status_efetivo' => $effective,
                'snapshot_id' => self::s($body['snapshot_id'] ?? null, 190),
                'exit_code_backup' => self::i($body['exit_code_backup'] ?? null),
                'exit_code_forget' => self::i($body['exit_code_forget'] ?? null),
                'warning_source_read' => self::b($body['warning_source_read'] ?? false),
                'warnings_access_denied' => max(0, (int) ($body['warnings_access_denied'] ?? 0)),
                'warnings_file_in_use' => max(0, (int) ($body['warnings_file_in_use'] ?? 0)),
                'repository_locked' => self::b($body['repository_locked'] ?? false),
                'files_new' => self::i($body['files_new'] ?? null),
                'files_changed' => self::i($body['files_changed'] ?? null),
                'files_unmodified' => self::i($body['files_unmodified'] ?? null),
                'dirs_new' => self::i($body['dirs_new'] ?? null),
                'dirs_changed' => self::i($body['dirs_changed'] ?? null),
                'dirs_unmodified' => self::i($body['dirs_unmodified'] ?? null),
                'processed_files' => self::i($body['processed_files'] ?? null),
                'processed_data' => self::s($body['processed_data'] ?? null, 100),
                'added_to_repo' => self::s($body['added_to_repo'] ?? null, 100),
                'stored_data' => self::s($body['stored_data'] ?? null, 100),
                'restic_duration' => self::s($body['restic_duration'] ?? null, 100),
                'logfile' => self::s($body['logfile'] ?? null, 2000),
                'warning_signature' => self::s($body['warning_signature'] ?? null, 500),
                'delivery_attempt' => max(1, (int) ($body['delivery_attempt'] ?? 1)),
                'generated_at' => self::ts($body['generated_at'] ?? null),
                'raw_payload_json' => $raw,
            ],
        ];
    }

    /** Assinatura de aviso gravada no estado (mesma regra do fluxo antigo). */
    public static function stateWarningSignature(array $d): ?string
    {
        if ($d['status_reportado'] !== 'WARNING') {
            return null;
        }
        if ($d['repository_locked']) {
            return 'repository_locked';
        }
        if ($d['warnings_file_in_use'] > 0) {
            return 'file_in_use';
        }
        if ($d['warnings_access_denied'] > 0) {
            return 'access_denied';
        }
        if ($d['warning_source_read']) {
            return 'source_read_warning';
        }
        if ($d['exit_code_backup'] !== null) {
            return 'exit_code_backup:' . $d['exit_code_backup'];
        }
        return 'generic_warning';
    }

    /**
     * @param array<string,mixed> $d dados validados
     * @return array{http:int,body:array<string,mixed>}
     */
    public static function ingestBackup(PDO $pdo, array $d): array
    {
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                'SELECT id FROM backup_job_catalog WHERE empresa = :e AND servidor = :s AND job = :j AND is_active = TRUE LIMIT 1'
            );
            $st->execute([':e' => $d['empresa'], ':s' => $d['servidor'], ':j' => $d['job']]);
            $jobId = $st->fetchColumn();
            if ($jobId === false) {
                $pdo->rollBack();
                return ['http' => 404, 'body' => ['ok' => false, 'error' => 'job_not_found']];
            }
            $jobId = (int) $jobId;

            $ins = $pdo->prepare(
                'INSERT INTO backup_execution_events (
                    job_catalog_id, event_uid, schema_version, empresa, servidor, job,
                    timestamp_inicio, timestamp_fim, duracao_segundos, repositorio, status_reportado,
                    snapshot_id, exit_code_backup, exit_code_forget, warning_source_read, warnings_access_denied,
                    warnings_file_in_use, repository_locked, files_new, files_changed, files_unmodified,
                    dirs_new, dirs_changed, dirs_unmodified, processed_files, processed_data, added_to_repo,
                    stored_data, restic_duration, logfile, warning_signature, delivery_attempt, generated_at,
                    raw_payload_json
                ) VALUES (
                    :job_catalog_id, :event_uid, :schema_version, :empresa, :servidor, :job,
                    :timestamp_inicio, :timestamp_fim, :duracao_segundos, :repositorio, :status_reportado,
                    :snapshot_id, :exit_code_backup, :exit_code_forget, :warning_source_read, :warnings_access_denied,
                    :warnings_file_in_use, :repository_locked, :files_new, :files_changed, :files_unmodified,
                    :dirs_new, :dirs_changed, :dirs_unmodified, :processed_files, :processed_data, :added_to_repo,
                    :stored_data, :restic_duration, :logfile, :warning_signature, :delivery_attempt, :generated_at,
                    CAST(:raw_payload_json AS jsonb)
                ) ON CONFLICT (event_uid) DO NOTHING RETURNING id'
            );
            $params = [
                ':job_catalog_id' => $jobId,
                ':event_uid' => $d['event_uid'],
                ':schema_version' => $d['schema_version'],
                ':empresa' => $d['empresa'],
                ':servidor' => $d['servidor'],
                ':job' => $d['job'],
                ':timestamp_inicio' => $d['timestamp_inicio'],
                ':timestamp_fim' => $d['timestamp_fim'],
                ':duracao_segundos' => $d['duracao_segundos'],
                ':repositorio' => $d['repositorio'],
                ':status_reportado' => $d['status_reportado'],
                ':snapshot_id' => $d['snapshot_id'],
                ':exit_code_backup' => $d['exit_code_backup'],
                ':exit_code_forget' => $d['exit_code_forget'],
                ':warning_source_read' => $d['warning_source_read'] ? 'true' : 'false',
                ':warnings_access_denied' => $d['warnings_access_denied'],
                ':warnings_file_in_use' => $d['warnings_file_in_use'],
                ':repository_locked' => $d['repository_locked'] ? 'true' : 'false',
                ':files_new' => $d['files_new'],
                ':files_changed' => $d['files_changed'],
                ':files_unmodified' => $d['files_unmodified'],
                ':dirs_new' => $d['dirs_new'],
                ':dirs_changed' => $d['dirs_changed'],
                ':dirs_unmodified' => $d['dirs_unmodified'],
                ':processed_files' => $d['processed_files'],
                ':processed_data' => $d['processed_data'],
                ':added_to_repo' => $d['added_to_repo'],
                ':stored_data' => $d['stored_data'],
                ':restic_duration' => $d['restic_duration'],
                ':logfile' => $d['logfile'],
                ':warning_signature' => $d['warning_signature'],
                ':delivery_attempt' => $d['delivery_attempt'],
                ':generated_at' => $d['generated_at'],
                ':raw_payload_json' => $d['raw_payload_json'],
            ];
            $ins->execute($params);
            $eventId = $ins->fetchColumn();

            if ($eventId === false) {
                $pdo->commit();
                return ['http' => 200, 'body' => ['ok' => true, 'duplicate' => true]];
            }
            $eventId = (int) $eventId;

            // garante a linha de estado
            $pdo->prepare(
                'INSERT INTO backup_job_state (job_catalog_id, consecutive_warning_count, consecutive_error_count, missed_count, is_incident_open, updated_at)
                 SELECT :id, 0, 0, 0, FALSE, now()
                 WHERE NOT EXISTS (SELECT 1 FROM backup_job_state WHERE job_catalog_id = :id2)'
            )->execute([':id' => $jobId, ':id2' => $jobId]);

            $upd = $pdo->prepare(
                'UPDATE backup_job_state SET
                    last_execution_id = :eid,
                    last_seen_at = :fim,
                    last_status_reportado = :rep,
                    last_status_efetivo = :eff,
                    last_snapshot_id = :snap,
                    last_duration_seconds = :dur,
                    consecutive_warning_count = CASE WHEN :rep2 = \'WARNING\' THEN consecutive_warning_count + 1 ELSE 0 END,
                    consecutive_error_count = CASE WHEN :rep3 = \'ERROR\' THEN consecutive_error_count + 1 ELSE 0 END,
                    last_warning_signature = :sig,
                    missed_count = 0,
                    updated_at = now()
                 WHERE job_catalog_id = :id AND (last_seen_at IS NULL OR last_seen_at <= CAST(:fim2 AS timestamptz))'
            );
            $upd->execute([
                ':eid' => $eventId,
                ':fim' => $d['timestamp_fim'],
                ':fim2' => $d['timestamp_fim'],
                ':rep' => $d['status_reportado'],
                ':rep2' => $d['status_reportado'],
                ':rep3' => $d['status_reportado'],
                ':eff' => $d['status_efetivo'],
                ':snap' => $d['snapshot_id'],
                ':dur' => $d['duracao_segundos'],
                ':sig' => self::stateWarningSignature($d),
                ':id' => $jobId,
            ]);
            $stateUpdated = $upd->rowCount() > 0;

            $pdo->commit();
            return ['http' => 200, 'body' => ['ok' => true, 'duplicate' => false, 'event_id' => $eventId, 'state_updated' => $stateUpdated]];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('noc ingest backup: ' . $e->getMessage());
            return ['http' => 500, 'body' => ['ok' => false, 'error' => 'internal_error']];
        }
    }

    /**
     * @param array<string,mixed> $body
     * @return array{ok:bool,error?:string,data?:array<string,mixed>}
     */
    public static function validateSecurity(array $body): array
    {
        foreach (['event_source', 'event_type', 'empresa', 'server_name', 'title', 'message'] as $k) {
            if (!isset($body[$k]) || !is_scalar($body[$k]) || trim((string) $body[$k]) === '') {
                return ['ok' => false, 'error' => 'missing_required_fields'];
            }
        }

        $ts = self::ts($body['event_timestamp'] ?? null) ?? gmdate('c');
        $uid = isset($body['event_uid']) && trim((string) $body['event_uid']) !== ''
            ? substr(trim((string) $body['event_uid']), 0, 190)
            : self::stableSecurityUid($body, $ts);

        $port = null;
        if (isset($body['destination_port']) && $body['destination_port'] !== '' && is_numeric($body['destination_port'])) {
            $port = (int) $body['destination_port'];
        }

        $rawSrc = array_key_exists('raw_payload_json', $body) ? $body['raw_payload_json'] : $body;
        if (is_string($rawSrc)) {
            $decoded = json_decode($rawSrc, true);
            $rawSrc = is_array($decoded) ? $decoded : ['_parse_error' => true, 'raw' => $rawSrc];
        }
        $raw = json_encode($rawSrc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($raw === false) {
            $raw = '{}';
        }
        if (strlen($raw) > self::RAW_MAX_BYTES) {
            $raw = json_encode([
                '_truncated' => true,
                '_policy' => 'max_256kb',
                '_bytes_original' => strlen($raw),
                'preview' => substr($raw, 0, 120000),
            ], JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        }

        $sev = isset($body['severity']) && trim((string) $body['severity']) !== ''
            ? strtolower(trim((string) $body['severity'])) : 'info';

        return [
            'ok' => true,
            'data' => [
                'event_uid' => $uid,
                'event_source' => self::s($body['event_source'], 100),
                'event_type' => self::s($body['event_type'], 100),
                'severity' => substr($sev, 0, 30),
                'empresa' => self::s($body['empresa'], 200),
                'server_name' => self::s($body['server_name'], 200),
                'source_ip' => self::s($body['source_ip'] ?? null, 100),
                'destination_port' => $port,
                'username' => self::s($body['username'] ?? null, 200),
                'title' => self::s($body['title'], 500),
                'message' => self::s($body['message'], 20000),
                'event_timestamp' => $ts,
                'raw_payload_json' => $raw,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $d
     * @return array{http:int,body:array<string,mixed>}
     */
    public static function ingestSecurity(PDO $pdo, array $d): array
    {
        try {
            $st = $pdo->prepare(
                'INSERT INTO security_events (
                    event_uid, event_source, event_type, severity, empresa, server_name,
                    source_ip, destination_port, username, title, message,
                    event_timestamp, received_at, raw_payload_json, created_at
                 ) VALUES (
                    :uid, :src, :type, :sev, :emp, :srv, :ip, :port, :usr, :title, :msg,
                    CAST(:ts AS timestamptz), now(), CAST(:raw AS jsonb), now()
                 ) ON CONFLICT (event_uid) DO NOTHING RETURNING id'
            );
            $st->execute([
                ':uid' => $d['event_uid'],
                ':src' => $d['event_source'],
                ':type' => $d['event_type'],
                ':sev' => $d['severity'],
                ':emp' => $d['empresa'],
                ':srv' => $d['server_name'],
                ':ip' => $d['source_ip'],
                ':port' => $d['destination_port'],
                ':usr' => $d['username'],
                ':title' => $d['title'],
                ':msg' => $d['message'],
                ':ts' => $d['event_timestamp'],
                ':raw' => $d['raw_payload_json'],
            ]);
            $id = $st->fetchColumn();
            return ['http' => 200, 'body' => ['ok' => true, 'duplicate' => $id === false]];
        } catch (Throwable $e) {
            error_log('noc ingest security: ' . $e->getMessage());
            return ['http' => 500, 'body' => ['ok' => false, 'error' => 'internal_error']];
        }
    }

    /** Identificador estavel de evento de seguranca quando o agente nao manda event_uid. */
    private static function stableSecurityUid(array $b, string $ts): string
    {
        $parts = [];
        foreach (['event_source', 'event_type', 'empresa', 'server_name', 'source_ip', 'username'] as $k) {
            $parts[] = trim((string) ($b[$k] ?? ''));
        }
        $parts[] = $ts;
        $s = implode('|', $parts);
        return strlen($s) <= 190 ? $s : 'sec-' . sha1($s);
    }

    private static function ts(mixed $v): ?string
    {
        if ($v === null || $v === '' || !is_string($v)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($v))->format('c');
        } catch (Exception $e) {
            return null;
        }
    }

    private static function s(mixed $v, int $max): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim((string) $v);
        return $t === '' ? null : mb_substr($t, 0, $max);
    }

    private static function i(mixed $v): ?int
    {
        return ($v === null || $v === '' || !is_numeric($v)) ? null : (int) $v;
    }

    private static function b(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 't';
    }
}
