-- NOC v2, fase 1: ingest autenticado, avaliador (MISSED), notificador e batimento.
-- Idempotente: pode rodar mais de uma vez. Nao apaga nem altera dados existentes.
-- Aplicar sobre o banco restaurado do NOC (monitoramento_bkps), com psql:
--   psql -v ON_ERROR_STOP=1 -d monitoramento_bkps -f sql/noc_v2_phase1.sql

BEGIN;

-- 1) Tokens de agente (so o hash SHA-256 fica no banco; o token aparece uma vez em bin/create-token.php)
CREATE TABLE IF NOT EXISTS noc_agent_tokens (
    id           bigserial PRIMARY KEY,
    name         varchar(120) NOT NULL,
    scope        varchar(20)  NOT NULL CHECK (scope IN ('backup', 'security', 'health')),
    token_hash   char(64)     NOT NULL UNIQUE,
    is_active    boolean      NOT NULL DEFAULT TRUE,
    created_at   timestamptz  NOT NULL DEFAULT now(),
    last_used_at timestamptz
);

-- 2) Batimento e marcadores simples (last_tick_at, daily_summary_AAAAMMDD)
CREATE TABLE IF NOT EXISTS noc_runtime (
    key        varchar(80) PRIMARY KEY,
    value      text        NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);

-- 3) Controle de envio dos alertas.
--    ATENCAO: no banco antigo, backup_alert_events.sent_at e NOT NULL DEFAULT now(): e a data de CRIACAO do alerta,
--    nao de envio (o fluxo do n8n nunca enviou mensagem). Por isso o envio usa colunas novas e sent_at fica como esta.
ALTER TABLE backup_alert_events ADD COLUMN IF NOT EXISTS created_at      timestamptz;
ALTER TABLE backup_alert_events ADD COLUMN IF NOT EXISTS notified_at     timestamptz;
ALTER TABLE backup_alert_events ADD COLUMN IF NOT EXISTS send_attempts   integer     NOT NULL DEFAULT 0;
ALTER TABLE backup_alert_events ADD COLUMN IF NOT EXISTS last_attempt_at timestamptz;
ALTER TABLE backup_alert_events ADD COLUMN IF NOT EXISTS last_send_error text;

-- created_at das linhas antigas = sent_at (que era a criacao); linhas novas passam a ter default now()
UPDATE backup_alert_events SET created_at = sent_at WHERE created_at IS NULL;
ALTER TABLE backup_alert_events ALTER COLUMN created_at SET DEFAULT now();
ALTER TABLE backup_alert_events ALTER COLUMN created_at SET NOT NULL;

-- 4) Alertas antigos nunca foram enviados: marcados como "legado" para nao sairem todos no primeiro ciclo.
UPDATE backup_alert_events
   SET notified_at = now(), sent_via = 'legacy-not-sent'
 WHERE notified_at IS NULL AND created_at < now() - interval '1 hour';

-- 5) Tolerancia para execucao antes do horario cadastrado (minutos). Evita falso "nao rodou" quando o
--    job roda mais cedo que expected_start_time. Padrao: 6 horas.
ALTER TABLE backup_job_catalog ADD COLUMN IF NOT EXISTS early_tolerance_minutes integer NOT NULL DEFAULT 360;

-- 6) Indices de apoio ao avaliador
CREATE INDEX IF NOT EXISTS idx_backup_alert_events_pending
    ON backup_alert_events (id) WHERE notified_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_backup_alert_events_job_created
    ON backup_alert_events (job_catalog_id, created_at DESC);

COMMIT;
