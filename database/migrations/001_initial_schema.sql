-- Estrutura inicial do Sistema de Chamados e Ordens de Serviço (PostgreSQL 15+)

CREATE TABLE companies (
    id          BIGSERIAL PRIMARY KEY,
    name        VARCHAR(160) NOT NULL,
    cnpj        CHAR(14)     NOT NULL UNIQUE CHECK (cnpj ~ '^[0-9]{14}$'),
    email       VARCHAR(160) NOT NULL,
    phone       VARCHAR(20),
    address     VARCHAR(255),
    city        VARCHAR(100),
    state       CHAR(2),
    is_active   BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE users (
    id             BIGSERIAL PRIMARY KEY,
    company_id     BIGINT       REFERENCES companies (id) ON DELETE RESTRICT,
    name           VARCHAR(120) NOT NULL,
    email          VARCHAR(160) NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    role           VARCHAR(20)  NOT NULL CHECK (role IN ('admin', 'attendant', 'technician', 'client')),
    phone          VARCHAR(20),
    is_active      BOOLEAN      NOT NULL DEFAULT TRUE,
    last_login_at  TIMESTAMPTZ,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    -- Usuário de empresa cliente sempre pertence a uma empresa; equipe interna nunca pertence.
    CONSTRAINT users_company_matches_role CHECK ((role = 'client') = (company_id IS NOT NULL))
);
CREATE UNIQUE INDEX users_email_unique ON users (lower(email));
CREATE INDEX users_company_idx ON users (company_id);
CREATE INDEX users_role_active_idx ON users (role) WHERE is_active;

CREATE TABLE tickets (
    id             BIGSERIAL PRIMARY KEY,
    company_id     BIGINT       NOT NULL REFERENCES companies (id) ON DELETE RESTRICT,
    opened_by      BIGINT       NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    assigned_to    BIGINT       REFERENCES users (id) ON DELETE SET NULL,
    title          VARCHAR(160) NOT NULL,
    description    TEXT         NOT NULL,
    category       VARCHAR(20)  NOT NULL CHECK (category IN ('computer', 'mobile', 'server', 'printer', 'tv', 'network', 'other')),
    priority       VARCHAR(10)  NOT NULL CHECK (priority IN ('low', 'medium', 'high')),
    status         VARCHAR(30)  NOT NULL DEFAULT 'open'
                   CHECK (status IN ('open', 'reopened', 'assumed', 'awaiting_technician', 'in_progress', 'resolved', 'closed', 'cancelled')),
    address        VARCHAR(255),
    resolution     TEXT,
    cancel_reason  TEXT,
    reopen_count   INTEGER      NOT NULL DEFAULT 0,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    assumed_at     TIMESTAMPTZ,
    resolved_at    TIMESTAMPTZ,
    closed_at      TIMESTAMPTZ,
    cancelled_at   TIMESTAMPTZ
);
CREATE INDEX tickets_company_idx ON tickets (company_id, created_at DESC);
CREATE INDEX tickets_status_idx ON tickets (status, priority, created_at);
CREATE INDEX tickets_assigned_idx ON tickets (assigned_to) WHERE assigned_to IS NOT NULL;

CREATE TABLE work_orders (
    id                   BIGSERIAL PRIMARY KEY,
    ticket_id            BIGINT      NOT NULL REFERENCES tickets (id) ON DELETE CASCADE,
    created_by           BIGINT      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    status               VARCHAR(20) NOT NULL DEFAULT 'available'
                         CHECK (status IN ('available', 'in_progress', 'completed', 'cancelled')),
    priority             VARCHAR(10) NOT NULL CHECK (priority IN ('low', 'medium', 'high')),
    deadline_at          TIMESTAMPTZ NOT NULL,
    notes                TEXT,
    cancel_reason        TEXT,
    created_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
    accepted_at          TIMESTAMPTZ,
    completed_at         TIMESTAMPTZ,
    cancelled_at         TIMESTAMPTZ,
    escalated_at         TIMESTAMPTZ,
    overdue_notified_at  TIMESTAMPTZ
);
-- Um chamado só pode ter uma OS ativa por vez (as canceladas/concluídas ficam no histórico).
CREATE UNIQUE INDEX work_orders_one_active_per_ticket
    ON work_orders (ticket_id) WHERE status IN ('available', 'in_progress');
CREATE INDEX work_orders_status_idx ON work_orders (status, deadline_at);

CREATE TABLE work_order_technicians (
    work_order_id  BIGINT      NOT NULL REFERENCES work_orders (id) ON DELETE CASCADE,
    technician_id  BIGINT      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    role           VARCHAR(10) NOT NULL CHECK (role IN ('primary', 'support')),
    status         VARCHAR(10) NOT NULL DEFAULT 'working' CHECK (status IN ('working', 'completed')),
    notes          TEXT,
    joined_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    completed_at   TIMESTAMPTZ,
    PRIMARY KEY (work_order_id, technician_id)
);
-- No máximo um técnico principal por OS.
CREATE UNIQUE INDEX work_order_one_primary ON work_order_technicians (work_order_id) WHERE role = 'primary';
CREATE INDEX work_order_technicians_tech_idx ON work_order_technicians (technician_id);

CREATE TABLE ticket_comments (
    id           BIGSERIAL PRIMARY KEY,
    ticket_id    BIGINT      NOT NULL REFERENCES tickets (id) ON DELETE CASCADE,
    user_id      BIGINT      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    body         TEXT        NOT NULL,
    is_internal  BOOLEAN     NOT NULL DEFAULT FALSE,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ticket_comments_ticket_idx ON ticket_comments (ticket_id, created_at);

CREATE TABLE attachments (
    id             BIGSERIAL PRIMARY KEY,
    ticket_id      BIGINT       NOT NULL REFERENCES tickets (id) ON DELETE CASCADE,
    uploaded_by    BIGINT       NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    original_name  VARCHAR(255) NOT NULL,
    mime_type      VARCHAR(100) NOT NULL,
    size_bytes     INTEGER      NOT NULL CHECK (size_bytes > 0),
    sha256         CHAR(64)     NOT NULL,
    content        BYTEA        NOT NULL,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX attachments_ticket_idx ON attachments (ticket_id);

-- Linha do tempo única do chamado (inclui eventos das OS).
CREATE TABLE ticket_events (
    id             BIGSERIAL PRIMARY KEY,
    ticket_id      BIGINT      NOT NULL REFERENCES tickets (id) ON DELETE CASCADE,
    work_order_id  BIGINT      REFERENCES work_orders (id) ON DELETE CASCADE,
    user_id        BIGINT      REFERENCES users (id) ON DELETE SET NULL,
    action         VARCHAR(40) NOT NULL,
    description    TEXT        NOT NULL,
    old_status     VARCHAR(30),
    new_status     VARCHAR(30),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ticket_events_ticket_idx ON ticket_events (ticket_id, created_at);

CREATE TABLE notifications (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    ticket_id   BIGINT      REFERENCES tickets (id) ON DELETE CASCADE,
    type        VARCHAR(40) NOT NULL,
    message     TEXT        NOT NULL,
    read_at     TIMESTAMPTZ,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX notifications_user_unread_idx ON notifications (user_id, created_at DESC) WHERE read_at IS NULL;
CREATE INDEX notifications_user_idx ON notifications (user_id, created_at DESC);

-- Auditoria de segurança e de ações administrativas.
CREATE TABLE audit_logs (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT      REFERENCES users (id) ON DELETE SET NULL,
    action      VARCHAR(60) NOT NULL,
    details     TEXT,
    ip_address  VARCHAR(45),
    user_agent  VARCHAR(255),
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX audit_logs_created_idx ON audit_logs (created_at DESC);

-- Limitação de tentativas de login (por e-mail e por IP).
CREATE TABLE login_throttle (
    throttle_key  VARCHAR(200) PRIMARY KEY,
    attempts      INTEGER      NOT NULL DEFAULT 0,
    window_start  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    locked_until  TIMESTAMPTZ
);

-- Sessões guardadas no banco: sobrevivem a reinícios e a múltiplas instâncias.
CREATE TABLE sessions (
    id             VARCHAR(128) PRIMARY KEY,
    payload        TEXT         NOT NULL,
    last_activity  TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX sessions_last_activity_idx ON sessions (last_activity);

-- Chave/valor para controle interno (última manutenção, último reset da demo etc.).
CREATE TABLE app_meta (
    key         VARCHAR(60) PRIMARY KEY,
    value       TEXT        NOT NULL,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
