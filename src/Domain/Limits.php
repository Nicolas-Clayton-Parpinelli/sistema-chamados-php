<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Limites do sistema numa fonte só: tamanhos de texto (validação no servidor e atributos
 * minlength/maxlength dos formulários, que assim nunca divergem), prazos (reabertura, encerramento
 * automático, retenção de notificações e auditoria) e o tamanho máximo da equipe de uma OS.
 */
final class Limits
{
    /** Texto das buscas (chamados, OS, usuários e empresas). */
    public const SEARCH_MAX = 100;
    public const TITLE_MIN = 5;
    public const TITLE_MAX = 160;
    public const DESCRIPTION_MIN = 15;
    public const TEXT_MAX = 5000;
    public const ADDRESS_MAX = 255;
    public const REASON_MIN = 5;
    public const REASON_MAX = 1000;
    public const REOPEN_REASON_MIN = 10;
    public const RESOLUTION_MIN = 10;
    public const WORK_REPORT_MIN = 10;
    public const OVERDUE_JUSTIFICATION_MIN = 20;
    public const NOTES_MAX = 2000;
    public const NAME_MIN = 3;
    public const NAME_MAX = 120;
    public const COMPANY_NAME_MAX = 160;
    public const CITY_MAX = 100;
    public const EMAIL_MAX = 254;
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX_BYTES = 72;
    /** Tamanho máximo aceito no campo de senha do login (acima disso nem é processado). */
    public const PASSWORD_INPUT_MAX_BYTES = 256;
    public const COMMENT_MAX = 5000;
    /** Chamado encerrado pode ser reaberto pelo cliente até este número de dias depois. */
    public const REOPEN_WINDOW_DAYS = 30;
    /** Chamado resolvido sem resposta do cliente é encerrado automaticamente depois destes dias. */
    public const AUTO_CLOSE_DAYS = 7;
    public const MAX_TECHNICIANS_PER_WORK_ORDER = 5;
    /** Retenção: notificações lidas e registros de auditoria. */
    public const READ_NOTIFICATIONS_RETENTION_DAYS = 90;
    /** Notificação esquecida sem ler também some, depois de um ano. */
    public const NOTIFICATIONS_RETENTION_DAYS = 365;
    public const AUDIT_RETENTION_DAYS = 365;
}
