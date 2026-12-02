-- Reforço de integridade (apontado na avaliação do banco) e sessões mais seguras.

-- 1) Sessões: o banco guarda só o hash do id (um vazamento da tabela não permite sequestrar sessões)
--    e o dono da sessão, para encerrar as outras sessões quando a senha muda.
DROP TABLE IF EXISTS sessions;
CREATE TABLE sessions (
    id_hash        CHAR(64)    PRIMARY KEY,
    user_id        BIGINT      REFERENCES users (id) ON DELETE CASCADE,
    payload        TEXT        NOT NULL,
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    last_activity  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX sessions_user_idx ON sessions (user_id) WHERE user_id IS NOT NULL;
CREATE INDEX sessions_last_activity_idx ON sessions (last_activity);
ALTER TABLE sessions ENABLE ROW LEVEL SECURITY;

-- 2) Equipe da OS: quem sai continua registrado, com data e motivo (histórico e relatórios).
ALTER TABLE work_order_technicians DROP CONSTRAINT IF EXISTS work_order_technicians_status_check;
ALTER TABLE work_order_technicians
    ADD CONSTRAINT work_order_technicians_status_check CHECK (status IN ('working', 'completed', 'left')),
    ADD COLUMN left_at TIMESTAMPTZ,
    ADD COLUMN leave_reason TEXT;
DROP INDEX IF EXISTS work_order_one_primary;
CREATE UNIQUE INDEX work_order_one_primary ON work_order_technicians (work_order_id)
    WHERE role = 'primary' AND status <> 'left';

-- 3) Tipos de evento e de notificação no mesmo padrão (dominio.acao).
UPDATE ticket_events SET action = CASE action
    WHEN 'CREATED' THEN 'ticket.created'
    WHEN 'EDITED' THEN 'ticket.edited'
    WHEN 'PRIORITY_CHANGED' THEN 'ticket.priority_changed'
    WHEN 'ASSUMED' THEN 'ticket.assumed'
    WHEN 'RESOLVED' THEN 'ticket.resolved'
    WHEN 'CLOSED' THEN 'ticket.closed'
    WHEN 'CANCELLED' THEN 'ticket.cancelled'
    WHEN 'REOPENED' THEN 'ticket.reopened'
    WHEN 'ATTACHMENT_ADDED' THEN 'ticket.attachment_added'
    WHEN 'WO_CREATED' THEN 'work_order.created'
    WHEN 'WO_ACCEPTED' THEN 'work_order.accepted'
    WHEN 'WO_CANCELLED' THEN 'work_order.cancelled'
    WHEN 'WO_COMPLETED' THEN 'work_order.completed'
    WHEN 'WO_REOPENED' THEN 'work_order.released'
    WHEN 'WO_ESCALATED' THEN 'work_order.escalated'
    WHEN 'WO_OVERDUE' THEN 'work_order.overdue'
    WHEN 'TECHNICIAN_ADDED' THEN 'technician.added'
    WHEN 'TECHNICIAN_LEFT' THEN 'technician.left'
    WHEN 'TECHNICIAN_PROMOTED' THEN 'technician.promoted'
    WHEN 'TECHNICIAN_COMPLETED' THEN 'technician.completed'
    ELSE action END;
UPDATE notifications SET type = CASE type
    WHEN 'ticket_created' THEN 'ticket.created'
    WHEN 'ticket_updated' THEN 'ticket.updated'
    WHEN 'ticket_assumed' THEN 'ticket.assumed'
    WHEN 'ticket_resolved' THEN 'ticket.resolved'
    WHEN 'ticket_cancelled' THEN 'ticket.cancelled'
    WHEN 'ticket_closed' THEN 'ticket.closed'
    WHEN 'ticket_reopened' THEN 'ticket.reopened'
    WHEN 'comment' THEN 'ticket.commented'
    WHEN 'work_order_available' THEN 'work_order.available'
    WHEN 'work_order_created' THEN 'work_order.created'
    WHEN 'work_order_accepted' THEN 'work_order.accepted'
    WHEN 'work_order_progress' THEN 'work_order.progress'
    WHEN 'work_order_completed' THEN 'work_order.completed'
    WHEN 'work_order_cancelled' THEN 'work_order.cancelled'
    WHEN 'work_order_escalated' THEN 'work_order.escalated'
    WHEN 'work_order_overdue' THEN 'work_order.overdue'
    WHEN 'technician_added' THEN 'technician.added'
    WHEN 'technician_removed' THEN 'technician.removed'
    WHEN 'technician_left' THEN 'technician.left'
    WHEN 'technician_promoted' THEN 'technician.promoted'
    ELSE type END;

-- 4) Coerência entre situação e datas, garantida pelo próprio banco.
ALTER TABLE tickets
    ADD CONSTRAINT tickets_cancelled_has_reason
        CHECK (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL)) NOT VALID,
    ADD CONSTRAINT tickets_resolved_has_date
        CHECK (status NOT IN ('resolved', 'closed') OR resolved_at IS NOT NULL) NOT VALID,
    ADD CONSTRAINT tickets_closed_has_date
        CHECK (status <> 'closed' OR closed_at IS NOT NULL) NOT VALID,
    ADD CONSTRAINT tickets_in_service_has_owner
        CHECK (status NOT IN ('assumed', 'awaiting_technician', 'in_progress') OR (assigned_to IS NOT NULL AND assumed_at IS NOT NULL)) NOT VALID,
    ADD CONSTRAINT tickets_reopen_count_positive CHECK (reopen_count >= 0) NOT VALID;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_cancelled_has_reason;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_resolved_has_date;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_closed_has_date;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_in_service_has_owner;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_reopen_count_positive;

ALTER TABLE work_orders
    ADD CONSTRAINT work_orders_accepted_has_date
        CHECK (status NOT IN ('in_progress', 'completed') OR accepted_at IS NOT NULL) NOT VALID,
    ADD CONSTRAINT work_orders_completed_has_date
        CHECK (status <> 'completed' OR completed_at IS NOT NULL) NOT VALID,
    ADD CONSTRAINT work_orders_cancelled_has_reason
        CHECK (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL)) NOT VALID,
    ADD CONSTRAINT work_orders_deadline_after_creation CHECK (deadline_at > created_at) NOT VALID;
ALTER TABLE work_orders VALIDATE CONSTRAINT work_orders_accepted_has_date;
ALTER TABLE work_orders VALIDATE CONSTRAINT work_orders_completed_has_date;
ALTER TABLE work_orders VALIDATE CONSTRAINT work_orders_cancelled_has_reason;
ALTER TABLE work_orders VALIDATE CONSTRAINT work_orders_deadline_after_creation;

ALTER TABLE work_order_technicians
    ADD CONSTRAINT work_order_technicians_completed_has_date
        CHECK (status <> 'completed' OR completed_at IS NOT NULL) NOT VALID,
    ADD CONSTRAINT work_order_technicians_left_has_date
        CHECK (status <> 'left' OR left_at IS NOT NULL) NOT VALID;
ALTER TABLE work_order_technicians VALIDATE CONSTRAINT work_order_technicians_completed_has_date;
ALTER TABLE work_order_technicians VALIDATE CONSTRAINT work_order_technicians_left_has_date;

-- 5) Perfis corretos nas referências: responsável do chamado é da equipe de atendimento e
--    membro de OS é técnico. CHECK não enxerga outra tabela, então usamos gatilhos.
CREATE OR REPLACE FUNCTION assert_user_role(user_id BIGINT, allowed TEXT[], label TEXT) RETURNS void
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM users WHERE id = user_id AND role = ANY (allowed)) THEN
        RAISE EXCEPTION '% precisa ter um destes perfis: %', label, allowed USING ERRCODE = 'check_violation';
    END IF;
END;
$$;

CREATE OR REPLACE FUNCTION tickets_check_roles() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM assert_user_role(NEW.assigned_to, ARRAY['admin', 'attendant'], 'O responsável do chamado');
    RETURN NEW;
END;
$$;
CREATE TRIGGER tickets_check_roles BEFORE INSERT OR UPDATE OF assigned_to ON tickets
    FOR EACH ROW EXECUTE FUNCTION tickets_check_roles();

CREATE OR REPLACE FUNCTION work_order_technicians_check_roles() RETURNS trigger LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM assert_user_role(NEW.technician_id, ARRAY['technician'], 'O membro da OS');
    RETURN NEW;
END;
$$;
CREATE TRIGGER work_order_technicians_check_roles BEFORE INSERT OR UPDATE OF technician_id ON work_order_technicians
    FOR EACH ROW EXECUTE FUNCTION work_order_technicians_check_roles();

-- 6) Tipos e índices.
ALTER TABLE audit_logs ALTER COLUMN ip_address TYPE INET USING NULLIF(ip_address, '')::inet;
CREATE INDEX IF NOT EXISTS tickets_created_idx ON tickets (created_at);
CREATE INDEX IF NOT EXISTS tickets_resolved_idx ON tickets (resolved_at) WHERE resolved_at IS NOT NULL;
CREATE INDEX IF NOT EXISTS work_orders_completed_idx ON work_orders (completed_at) WHERE status = 'completed';
CREATE INDEX IF NOT EXISTS tickets_opened_by_created_idx ON tickets (opened_by, created_at);

-- 7) Ordenação das listas por colunas indexáveis (antes era um CASE calculado a cada consulta).
ALTER TABLE tickets
    ADD COLUMN priority_rank SMALLINT GENERATED ALWAYS AS (
        CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END
    ) STORED,
    ADD COLUMN is_finished BOOLEAN GENERATED ALWAYS AS (status IN ('resolved', 'closed', 'cancelled')) STORED;
CREATE INDEX tickets_listing_idx ON tickets (is_finished, priority_rank, created_at DESC);

ALTER TABLE work_orders
    ADD COLUMN priority_rank SMALLINT GENERATED ALWAYS AS (
        CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END
    ) STORED;
CREATE INDEX work_orders_queue_idx ON work_orders (priority_rank, deadline_at) WHERE status = 'available';

-- 8) Busca por trecho de texto (ILIKE '%termo%') com índice de trigramas.
--    No Supabase as extensões ficam no schema "extensions"; num PostgreSQL comum, no padrão.
DO $$
DECLARE
    ext_schema text;
BEGIN
    IF EXISTS (SELECT 1 FROM pg_namespace WHERE nspname = 'extensions') THEN
        CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA extensions;
    ELSE
        CREATE EXTENSION IF NOT EXISTS pg_trgm;
    END IF;
    SELECT n.nspname INTO ext_schema
      FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace
     WHERE e.extname = 'pg_trgm';
    EXECUTE format('CREATE INDEX IF NOT EXISTS tickets_title_trgm_idx ON tickets USING gin (title %I.gin_trgm_ops)', ext_schema);
    EXECUTE format('CREATE INDEX IF NOT EXISTS tickets_description_trgm_idx ON tickets USING gin (description %I.gin_trgm_ops)', ext_schema);
END
$$;

-- 9) Controle interno passa a usar a coluna de data (sem converter texto para data).
UPDATE app_meta SET updated_at = value::timestamptz WHERE key IN ('maintenance.last_run', 'demo.last_reset');

-- E-mail com o tamanho máximo do padrão (254), igual ao validado na aplicação.
ALTER TABLE users ALTER COLUMN email TYPE VARCHAR(254);
ALTER TABLE companies ALTER COLUMN email TYPE VARCHAR(254);
