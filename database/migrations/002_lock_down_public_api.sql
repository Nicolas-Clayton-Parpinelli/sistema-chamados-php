-- Defesa em profundidade para bancos hospedados no Supabase.
--
-- O Supabase publica o schema "public" numa API REST (PostgREST) acessível com a chave anônima do projeto.
-- O sistema não usa essa API: ele conecta direto no PostgreSQL com o usuário dono das tabelas.
-- Por isso:
--   1. Ativamos Row Level Security em todas as tabelas sem criar políticas: pela API, nenhuma linha
--      fica visível nem gravável. O dono das tabelas (a aplicação) não é afetado pelo RLS.
--   2. Retiramos os privilégios dos papéis "anon" e "authenticated", quando existem.
-- Em um PostgreSQL comum (local, CI, Docker) os papéis do Supabase não existem e só o passo 1 é aplicado.

DO $$
DECLARE
    table_name text;
BEGIN
    FOREACH table_name IN ARRAY ARRAY[
        'companies', 'users', 'tickets', 'work_orders', 'work_order_technicians', 'ticket_comments',
        'attachments', 'ticket_events', 'notifications', 'audit_logs', 'login_throttle', 'sessions',
        'app_meta', 'schema_migrations'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', table_name);
    END LOOP;

    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon')
       AND EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
        EXECUTE 'REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon, authenticated';
        EXECUTE 'REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM anon, authenticated';
        EXECUTE 'ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM anon, authenticated';
        EXECUTE 'ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM anon, authenticated';
    END IF;
END
$$;
