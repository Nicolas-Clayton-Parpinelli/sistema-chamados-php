-- 005: regras que passam a valer também no banco, histórico completo da equipe e índices das listagens.
-- Cada bloco recusa um estado que antes só a aplicação impedia.

-- 1. Equipe da OS: cada passagem de um técnico é uma linha (quem sai e volta gera uma linha nova).
ALTER TABLE work_order_technicians ADD COLUMN id BIGSERIAL;
ALTER TABLE work_order_technicians DROP CONSTRAINT work_order_technicians_pkey;
ALTER TABLE work_order_technicians ADD PRIMARY KEY (id);
CREATE UNIQUE INDEX work_order_technicians_current ON work_order_technicians (work_order_id, technician_id) WHERE status <> 'left';
DROP INDEX IF EXISTS work_order_technicians_tech_idx;
CREATE INDEX work_order_technicians_tech_joined_idx ON work_order_technicians (technician_id, joined_at);
ALTER TABLE work_order_technicians
    ADD CONSTRAINT work_order_technicians_dates_in_order
        CHECK ((completed_at IS NULL OR completed_at >= joined_at) AND (left_at IS NULL OR left_at >= joined_at));

-- 2. OS: desde quando está disponível (o escalonamento conta a partir daqui, não da criação).
ALTER TABLE work_orders ADD COLUMN available_since TIMESTAMPTZ;
UPDATE work_orders SET available_since = created_at WHERE status = 'available';
ALTER TABLE work_orders
    ADD CONSTRAINT work_orders_available_has_since CHECK (status <> 'available' OR available_since IS NOT NULL),
    ADD CONSTRAINT work_orders_dates_in_order CHECK (
        (accepted_at IS NULL OR accepted_at >= created_at)
        AND (completed_at IS NULL OR (accepted_at IS NOT NULL AND completed_at >= accepted_at))
        AND (cancelled_at IS NULL OR cancelled_at >= created_at)
    ),
    ADD CONSTRAINT work_orders_id_ticket_unique UNIQUE (id, ticket_id);
DROP INDEX IF EXISTS work_orders_escalation_idx;
CREATE INDEX work_orders_unclaimed_idx ON work_orders (available_since) WHERE status = 'available' AND escalated_at IS NULL;

-- Listagem das OS: ativas primeiro, depois por prazo, direto pelo índice.
ALTER TABLE work_orders ADD COLUMN is_active BOOLEAN GENERATED ALWAYS AS (status IN ('available', 'in_progress')) STORED;
CREATE INDEX work_orders_listing_idx ON work_orders (is_active DESC, deadline_at, id);

-- 3. Chamados: datas em ordem, solução registrada e título não vazio.
ALTER TABLE tickets
    ADD CONSTRAINT tickets_title_not_blank CHECK (length(btrim(title)) > 0),
    ADD CONSTRAINT tickets_finished_has_resolution CHECK (status NOT IN ('resolved', 'closed') OR resolution IS NOT NULL),
    ADD CONSTRAINT tickets_dates_in_order CHECK (
        (assumed_at IS NULL OR assumed_at >= created_at)
        AND (resolved_at IS NULL OR resolved_at >= created_at)
        AND (closed_at IS NULL OR (resolved_at IS NOT NULL AND closed_at >= resolved_at))
        AND (cancelled_at IS NULL OR cancelled_at >= created_at)
    );
-- Índice sem uso: é prefixo de tickets_opened_by_created_idx.
DROP INDEX IF EXISTS tickets_opened_by_idx;

-- 4. Linha do tempo e notificações só aceitam os tipos que a aplicação conhece.
ALTER TABLE ticket_events
    ADD CONSTRAINT ticket_events_action_known CHECK (action IN ('ticket.created', 'ticket.edited', 'ticket.priority_changed', 'ticket.assumed', 'ticket.resolved', 'ticket.closed', 'ticket.cancelled', 'ticket.reopened', 'ticket.attachment_added', 'ticket.transferred', 'ticket.auto_closed', 'work_order.created', 'work_order.accepted', 'work_order.cancelled', 'work_order.completed', 'work_order.released', 'work_order.escalated', 'work_order.overdue', 'work_order.awaiting_decision', 'technician.added', 'technician.left', 'technician.removed', 'technician.promoted', 'technician.completed')),
    ADD CONSTRAINT ticket_events_status_known CHECK (
        (old_status IS NULL OR old_status IN ('open', 'reopened', 'assumed', 'awaiting_technician', 'in_progress', 'resolved', 'closed', 'cancelled'))
        AND (new_status IS NULL OR new_status IN ('open', 'reopened', 'assumed', 'awaiting_technician', 'in_progress', 'resolved', 'closed', 'cancelled'))
    ),
    ADD CONSTRAINT ticket_events_work_order_same_ticket
        FOREIGN KEY (work_order_id, ticket_id) REFERENCES work_orders (id, ticket_id) ON DELETE CASCADE;
ALTER TABLE notifications ADD CONSTRAINT notifications_type_known CHECK (type IN ('ticket.created', 'ticket.updated', 'ticket.assumed', 'ticket.resolved', 'ticket.cancelled', 'ticket.closed', 'ticket.reopened', 'ticket.commented', 'ticket.transferred', 'ticket.auto_closed', 'work_order.available', 'work_order.created', 'work_order.accepted', 'work_order.progress', 'work_order.completed', 'work_order.cancelled', 'work_order.escalated', 'work_order.overdue', 'work_order.awaiting_decision', 'technician.added', 'technician.removed', 'technician.left', 'technician.promoted'));
-- Limpeza diária das notificações lidas antigas.
CREATE INDEX notifications_read_created_idx ON notifications (created_at) WHERE read_at IS NOT NULL;

-- Auditoria: conferência de "já registrado por este IP há pouco" (CSRF inválido, acesso negado).
CREATE INDEX audit_logs_action_ip_idx ON audit_logs (action, ip_address, created_at);

-- 5. Anexos: tamanho e hash coerentes com o conteúdo.
ALTER TABLE attachments
    ADD CONSTRAINT attachments_size_matches CHECK (octet_length(content) = size_bytes),
    ADD CONSTRAINT attachments_sha256_format CHECK (sha256 ~ '^[0-9a-f]{64}$');

-- 6. Empresas: UF válida.
ALTER TABLE companies ADD CONSTRAINT companies_state_valid CHECK (state IS NULL OR state IN (
    'AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'));

-- 7. Perfis coerentes dos dois lados.
-- 7a. Quem cria OS é da equipe de atendimento; o cliente só abre chamado da própria empresa.
CREATE OR REPLACE FUNCTION work_orders_check_roles() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM assert_user_role(NEW.created_by, ARRAY['admin', 'attendant'], 'Quem cria a OS');
    RETURN NEW;
END $$;
CREATE TRIGGER work_orders_check_roles BEFORE INSERT OR UPDATE OF created_by ON work_orders
    FOR EACH ROW EXECUTE FUNCTION work_orders_check_roles();

CREATE OR REPLACE FUNCTION tickets_check_opener() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    opener RECORD;
BEGIN
    SELECT role, company_id INTO opener FROM users WHERE id = NEW.opened_by FOR SHARE;
    IF opener.role = 'client' AND opener.company_id IS DISTINCT FROM NEW.company_id THEN
        RAISE EXCEPTION 'Cliente só pode abrir chamado para a própria empresa' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER tickets_check_opener BEFORE INSERT OR UPDATE OF opened_by, company_id ON tickets
    FOR EACH ROW EXECUTE FUNCTION tickets_check_opener();

-- 7b. Do lado do usuário: não dá para trocar o perfil (ou desativar) de quem ainda tem
-- chamado em atendimento ou parte pendente em OS. A aplicação transfere antes de mudar.
CREATE OR REPLACE FUNCTION users_check_responsibilities() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF (NEW.role NOT IN ('admin', 'attendant') OR NOT NEW.is_active) AND EXISTS (
        SELECT 1 FROM tickets
        WHERE assigned_to = NEW.id AND status IN ('assumed', 'awaiting_technician', 'in_progress')
    ) THEN
        RAISE EXCEPTION 'Usuário ainda é responsável por chamados em atendimento' USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.role <> 'technician' OR NOT NEW.is_active) AND EXISTS (
        SELECT 1 FROM work_order_technicians m JOIN work_orders w ON w.id = m.work_order_id
        WHERE m.technician_id = NEW.id AND m.status = 'working' AND w.status = 'in_progress'
    ) THEN
        RAISE EXCEPTION 'Técnico ainda tem parte pendente em OS em andamento' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER users_check_responsibilities BEFORE UPDATE OF role, is_active ON users
    FOR EACH ROW EXECUTE FUNCTION users_check_responsibilities();

-- 7c. A conferência de perfil trava a linha do usuário, para a troca de perfil não passar no meio.
CREATE OR REPLACE FUNCTION assert_user_role(user_id BIGINT, allowed TEXT[], label TEXT) RETURNS void
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    actual TEXT;
BEGIN
    IF user_id IS NULL THEN
        RETURN;
    END IF;
    SELECT u.role INTO actual FROM users u WHERE u.id = assert_user_role.user_id FOR SHARE;
    IF actual IS NULL OR NOT (actual = ANY (allowed)) THEN
        RAISE EXCEPTION '% precisa ter um destes perfis: %', label, allowed USING ERRCODE = 'check_violation';
    END IF;
END $$;

-- 8. Funções do schema public fora da API do Supabase (a aplicação conecta como dona e não depende disso).
REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
DO $$
DECLARE
    r TEXT;
BEGIN
    FOREACH r IN ARRAY ARRAY['anon', 'authenticated'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN
            EXECUTE format('REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA public FROM %I', r);
            EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE EXECUTE ON FUNCTIONS FROM %I', r);
        END IF;
    END LOOP;
END $$;
