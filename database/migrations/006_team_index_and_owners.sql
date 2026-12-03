-- 006: índice da equipe por OS, responsáveis sempre da equipe ativa e mensagens de regra legíveis.
--
-- Compatível com a versão anterior do código (regra "expandir antes de contrair", ver README):
-- só cria índice, troca funções por versões com a mesma assinatura e apaga uma chave estrangeira
-- repetida. Nenhuma coluna some e nenhum INSERT ou UPDATE da versão anterior passa a falhar,
-- exceto desativar alguém que ainda responde por chamado resolvido (ação rara e de administrador).

-- 1. Equipe por OS. A 005 trocou a chave primária (work_order_id, technician_id) por "id" e os
-- índices que sobraram com work_order_id na frente são parciais (só quem não saiu). A tela do
-- chamado e as listas carregam a equipe inteira (com o histórico) por work_order_id, e a chave
-- estrangeira com ON DELETE CASCADE também precisa deste índice.
CREATE INDEX IF NOT EXISTS work_order_technicians_wo_idx ON work_order_technicians (work_order_id, joined_at);

-- 2. A chave estrangeira composta (work_order_id, ticket_id) da 005 já garante que a OS existe:
-- a simples, de antes, só repetia a conferência e o CASCADE a cada INSERT na linha do tempo.
ALTER TABLE ticket_events DROP CONSTRAINT IF EXISTS ticket_events_work_order_id_fkey;

-- 3. Chamado reaberto volta para a triagem sem responsável (a aplicação passa a limpar o campo).
UPDATE tickets SET assigned_to = NULL, assumed_at = NULL WHERE status = 'reopened' AND assigned_to IS NOT NULL;

-- 4. O responsável responde pelo chamado também enquanto ele está resolvido esperando o cliente:
-- quem sai da equipe (ou é desativado) precisa passá-lo adiante antes. Mensagens em frase completa,
-- porque a aplicação mostra o texto destes gatilhos ao usuário quando eles recusam uma mudança.
CREATE OR REPLACE FUNCTION users_check_responsibilities() RETURNS trigger
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
BEGIN
    IF (NEW.role NOT IN ('admin', 'attendant') OR NOT NEW.is_active) AND EXISTS (
        SELECT 1 FROM tickets
        WHERE assigned_to = NEW.id AND status IN ('assumed', 'awaiting_technician', 'in_progress', 'resolved')
    ) THEN
        RAISE EXCEPTION 'Esta pessoa ainda responde por chamados em andamento. Transfira os chamados antes de mudar o perfil ou desativar'
            USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.role <> 'technician' OR NOT NEW.is_active) AND EXISTS (
        SELECT 1 FROM work_order_technicians m JOIN work_orders w ON w.id = m.work_order_id
        WHERE m.technician_id = NEW.id AND m.status = 'working' AND w.status = 'in_progress'
    ) THEN
        RAISE EXCEPTION 'Este técnico ainda tem parte pendente em uma OS em andamento. Tire-o da equipe da OS antes'
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;

-- 5. Conferência de perfil: além do perfil, a pessoa precisa estar ativa (um responsável, membro de
-- OS ou autor desativado no meio da ação é recusado), com a mensagem em português.
CREATE OR REPLACE FUNCTION assert_user_role(user_id BIGINT, allowed TEXT[], label TEXT) RETURNS void
    LANGUAGE plpgsql SET search_path = public, pg_temp AS $$
DECLARE
    actual TEXT;
    active BOOLEAN;
BEGIN
    IF user_id IS NULL THEN
        RETURN;
    END IF;
    SELECT u.role, u.is_active INTO actual, active FROM users u WHERE u.id = assert_user_role.user_id FOR SHARE;
    IF actual IS NULL OR NOT active OR NOT (actual = ANY (allowed)) THEN
        RAISE EXCEPTION '% precisa ser uma pessoa ativa com perfil de %. Atualize a página e confira', label,
            array_to_string(ARRAY(
                SELECT CASE r WHEN 'admin' THEN 'administrador' WHEN 'attendant' THEN 'atendente'
                              WHEN 'technician' THEN 'técnico' ELSE 'cliente' END
                FROM unnest(allowed) AS r
            ), ' ou ')
            USING ERRCODE = 'check_violation';
    END IF;
END $$;

-- Funções recriadas continuam fora da API pública do Supabase (a 005 já revoga por padrão; reforço).
REVOKE EXECUTE ON FUNCTION users_check_responsibilities() FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION assert_user_role(BIGINT, TEXT[], TEXT) FROM PUBLIC;
