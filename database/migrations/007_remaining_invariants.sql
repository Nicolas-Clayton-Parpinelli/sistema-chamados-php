-- 007: regras que o banco ainda aceitava quebrar.
--
-- Compatível com a versão anterior do código (expandir antes de contrair, ver README): nenhuma
-- coluna nova ou removida, e o código anterior não grava nenhum dos estados recusados abaixo.
-- Fica para uma migration seguinte (contrair) o CHECK "reaberto não tem responsável": a versão
-- anterior ainda mantinha o responsável ao reabrir, e quebraria durante a janela do deploy.

-- 1. Chamado aberto ainda não foi assumido: não tem responsável nem data de triagem.
ALTER TABLE tickets
    ADD CONSTRAINT tickets_open_has_no_owner
        CHECK (status <> 'open' OR (assigned_to IS NULL AND assumed_at IS NULL)) NOT VALID;
ALTER TABLE tickets VALIDATE CONSTRAINT tickets_open_has_no_owner;

-- 2. OS em andamento tem pelo menos um técnico na equipe (quem saiu não conta). Conferido no fim
-- da transação (DEFERRABLE INITIALLY DEFERRED): quando o último técnico sai, a OS volta para a
-- fila na mesma transação, e só o estado final importa.
CREATE OR REPLACE FUNCTION work_orders_check_team() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    target BIGINT;
BEGIN
    IF TG_TABLE_NAME = 'work_orders' THEN
        target := NEW.id;
    ELSIF TG_OP = 'DELETE' THEN
        target := OLD.work_order_id;
    ELSE
        target := NEW.work_order_id;
    END IF;
    IF EXISTS (SELECT 1 FROM work_orders w WHERE w.id = target AND w.status = 'in_progress')
       AND NOT EXISTS (SELECT 1 FROM work_order_technicians m WHERE m.work_order_id = target AND m.status <> 'left') THEN
        RAISE EXCEPTION 'Uma OS em andamento precisa ter pelo menos um técnico na equipe. Atualize a página e confira'
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER work_orders_team_present
    AFTER INSERT OR UPDATE OF status ON work_orders
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION work_orders_check_team();
CREATE CONSTRAINT TRIGGER work_order_technicians_team_present
    AFTER UPDATE OF status OR DELETE ON work_order_technicians
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION work_orders_check_team();

-- 3. Cliente com chamado em andamento não troca de empresa: o chamado ficaria aberto por alguém
-- que não é mais da empresa (o gatilho de quem abre só olha o lado do chamado).
CREATE OR REPLACE FUNCTION users_check_company_change() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF OLD.role = 'client' AND NEW.company_id IS DISTINCT FROM OLD.company_id AND EXISTS (
        SELECT 1 FROM tickets t WHERE t.opened_by = NEW.id AND t.company_id = OLD.company_id AND NOT t.is_finished
    ) THEN
        RAISE EXCEPTION 'Este cliente tem chamados em andamento na empresa atual. Encerre ou cancele esses chamados antes de mudar a empresa'
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER users_check_company_change BEFORE UPDATE OF company_id ON users
    FOR EACH ROW EXECUTE FUNCTION users_check_company_change();

-- Funções novas fora da API pública do Supabase.
REVOKE EXECUTE ON FUNCTION work_orders_check_team() FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION users_check_company_change() FROM PUBLIC;
