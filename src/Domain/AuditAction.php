<?php

declare(strict_types=1);

namespace App\Domain;

enum AuditAction: string
{
    case LoginSuccess = 'login.success';
    case LoginFailed = 'login.failed';
    case LoginBlocked = 'login.blocked';
    case Logout = 'logout';
    case AccessDenied = 'access.denied';
    case CsrfFailed = 'csrf.failed';
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';
    case PasswordReset = 'user.password_reset';
    case PasswordChanged = 'user.password_changed';
    case LoginUnlocked = 'user.login_unlocked';
    case CompanyCreated = 'company.created';
    case CompanyUpdated = 'company.updated';
    case CompanyActivated = 'company.activated';
    case CompanyDeactivated = 'company.deactivated';

    public function label(): string
    {
        return match ($this) {
            self::LoginSuccess => 'Login',
            self::LoginFailed => 'Login recusado',
            self::LoginBlocked => 'Login bloqueado',
            self::Logout => 'Logout',
            self::AccessDenied => 'Acesso negado',
            self::CsrfFailed => 'Formulário expirado ou forjado',
            self::UserCreated => 'Usuário criado',
            self::UserUpdated => 'Usuário alterado',
            self::UserActivated => 'Usuário reativado',
            self::UserDeactivated => 'Usuário desativado',
            self::PasswordReset => 'Senha redefinida',
            self::PasswordChanged => 'Senha alterada',
            self::LoginUnlocked => 'Login desbloqueado',
            self::CompanyCreated => 'Empresa criada',
            self::CompanyUpdated => 'Empresa alterada',
            self::CompanyActivated => 'Empresa reativada',
            self::CompanyDeactivated => 'Empresa desativada',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::LoginFailed, self::LoginBlocked, self::AccessDenied, self::CsrfFailed,
            self::UserDeactivated, self::CompanyDeactivated => 'danger',
            self::LoginSuccess, self::Logout => 'info',
            default => 'neutral',
        };
    }
}
