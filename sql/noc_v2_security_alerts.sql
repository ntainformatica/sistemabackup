-- NOC v2: alertas de seguranca (regras S1/S2/S3). Idempotente: pode rodar mais de uma vez.
-- Nao altera backup_alert_events nem security_events. So cria a tabela nova e seus indices.
-- Aplicar com psql:
--   psql -v ON_ERROR_STOP=1 -d <banco> -f sql/noc_v2_security_alerts.sql
-- Reversao (so apaga os alertas de seguranca; nada mais depende da tabela):
--   DROP TABLE IF EXISTS security_alert_events;

BEGIN;

CREATE TABLE IF NOT EXISTS security_alert_events (
    id              bigserial PRIMARY KEY,
    rule            varchar(4)   NOT NULL CHECK (rule IN ('S1', 'S2', 'S3')),
    empresa         varchar(200) NOT NULL,
    server_name     varchar(200) NOT NULL,
    severity        varchar(10)  NOT NULL CHECK (severity IN ('low', 'medium', 'high', 'critical', 'info')),
    title           varchar(500) NOT NULL,
    message         text         NOT NULL,
    dedup_key       varchar(400) NOT NULL,
    window_start    timestamptz,
    window_end      timestamptz,
    stats_json      jsonb,
    created_at      timestamptz  NOT NULL DEFAULT now(),
    notified_at     timestamptz,
    send_attempts   integer      NOT NULL DEFAULT 0,
    last_attempt_at timestamptz,
    last_send_error text,
    sent_via        varchar(60),
    sent_to         text,
    CONSTRAINT security_alert_events_dedup_key_unique UNIQUE (dedup_key)
);

-- fila de envio (pendentes) e consulta por servidor/data
CREATE INDEX IF NOT EXISTS idx_security_alert_events_pending
    ON security_alert_events (id) WHERE notified_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_security_alert_events_server_created
    ON security_alert_events (empresa, server_name, created_at DESC);

COMMIT;
