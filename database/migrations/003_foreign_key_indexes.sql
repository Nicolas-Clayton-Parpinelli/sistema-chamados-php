-- Índices nas chaves estrangeiras que ainda não tinham índice próprio
-- (apontados pelo analisador de desempenho do Supabase). Aceleram os JOINs e
-- evitam varredura completa ao apagar/atualizar o registro referenciado.

CREATE INDEX IF NOT EXISTS work_orders_ticket_idx ON work_orders (ticket_id, created_at DESC);
CREATE INDEX IF NOT EXISTS work_orders_created_by_idx ON work_orders (created_by);
CREATE INDEX IF NOT EXISTS tickets_opened_by_idx ON tickets (opened_by);
CREATE INDEX IF NOT EXISTS attachments_uploaded_by_idx ON attachments (uploaded_by);
CREATE INDEX IF NOT EXISTS audit_logs_user_idx ON audit_logs (user_id);
CREATE INDEX IF NOT EXISTS notifications_ticket_idx ON notifications (ticket_id);
CREATE INDEX IF NOT EXISTS ticket_comments_user_idx ON ticket_comments (user_id);
CREATE INDEX IF NOT EXISTS ticket_events_user_idx ON ticket_events (user_id);
CREATE INDEX IF NOT EXISTS ticket_events_work_order_idx ON ticket_events (work_order_id);
