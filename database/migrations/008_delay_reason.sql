-- 008: o motivo do atraso deixa de ir misturado no relatório do técnico.
--
-- Compatível com a versão anterior do código (expandir antes de contrair): só uma coluna nova,
-- opcional. Partes concluídas antes desta migration ficam sem motivo separado (o texto antigo
-- continua no relatório).
ALTER TABLE work_order_technicians
    ADD COLUMN delay_reason TEXT,
    ADD CONSTRAINT work_order_technicians_delay_reason_when_completed
        CHECK (delay_reason IS NULL OR completed_at IS NOT NULL);
