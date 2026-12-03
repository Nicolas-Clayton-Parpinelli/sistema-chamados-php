<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Role;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkOrderController;

/**
 * Mapa de rotas. O perfil exigido fica declarado aqui e é conferido pelo Kernel;
 * as regras finas (ex.: "é a empresa dona do chamado?") ficam na Policy.
 */
final class Routes
{
    public static function register(Router $r): void
    {
        $staff = [Role::Admin, Role::Attendant];
        $internal = [Role::Admin, Role::Attendant, Role::Technician];
        $openers = [Role::Admin, Role::Attendant, Role::Client];
        $admin = [Role::Admin];

        // Autenticação
        $r->get('/login', [AuthController::class, 'showLogin'], auth: false);
        $r->post('/login', [AuthController::class, 'login'], auth: false);
        $r->post('/logout', [AuthController::class, 'logout']);

        // Painel
        $r->get('/', [DashboardController::class, 'index']);

        // Chamados
        $r->get('/tickets', [TicketController::class, 'index']);
        $r->get('/tickets/new', [TicketController::class, 'create'], roles: $openers);
        $r->post('/tickets', [TicketController::class, 'store'], roles: $openers);
        $r->get('/tickets/{id}', [TicketController::class, 'show']);
        $r->get('/tickets/{id}/edit', [TicketController::class, 'edit'], roles: $openers);
        $r->post('/tickets/{id}', [TicketController::class, 'update'], roles: $openers);
        $r->post('/tickets/{id}/assume', [TicketController::class, 'assume'], roles: $staff);
        $r->post('/tickets/{id}/transfer', [TicketController::class, 'transfer'], roles: $staff);
        $r->post('/tickets/{id}/resolve', [TicketController::class, 'resolve'], roles: $staff);
        $r->post('/tickets/{id}/cancel', [TicketController::class, 'cancel'], roles: $openers);
        $r->post('/tickets/{id}/close', [TicketController::class, 'close'], roles: $openers);
        $r->post('/tickets/{id}/reopen', [TicketController::class, 'reopen'], roles: [Role::Client]);
        $r->post('/tickets/{id}/comments', [TicketController::class, 'comment']);
        $r->post('/tickets/{id}/attachments', [AttachmentController::class, 'store']);
        $r->get('/attachments/{id}', [AttachmentController::class, 'download']);

        // Ordens de serviço
        $r->get('/work-orders', [WorkOrderController::class, 'index'], roles: $internal);
        $r->get('/work-orders/{id}', [WorkOrderController::class, 'show'], roles: $internal);
        $r->post('/tickets/{id}/work-orders', [WorkOrderController::class, 'store'], roles: $staff);
        $r->post('/work-orders/{id}/accept', [WorkOrderController::class, 'accept'], roles: [Role::Technician]);
        $r->post('/work-orders/{id}/technicians', [WorkOrderController::class, 'addTechnician'], roles: $internal);
        $r->post('/work-orders/{id}/technicians/{technician}/remove', [WorkOrderController::class, 'removeTechnician'], roles: $staff);
        $r->post('/work-orders/{id}/leave', [WorkOrderController::class, 'leave'], roles: [Role::Technician]);
        $r->post('/work-orders/{id}/complete', [WorkOrderController::class, 'complete'], roles: [Role::Technician]);
        $r->post('/work-orders/{id}/finish', [WorkOrderController::class, 'finish'], roles: $staff);
        $r->post('/work-orders/{id}/cancel', [WorkOrderController::class, 'cancel'], roles: $staff);

        // Notificações
        $r->get('/notifications', [NotificationController::class, 'index']);
        $r->get('/notifications/summary', [NotificationController::class, 'summary']);
        $r->post('/notifications/{id}/open', [NotificationController::class, 'open']);
        $r->post('/notifications/read-all', [NotificationController::class, 'readAll']);

        // Perfil
        $r->get('/profile', [ProfileController::class, 'show']);
        $r->post('/profile', [ProfileController::class, 'update']);
        $r->post('/profile/password', [ProfileController::class, 'password']);

        // Administração
        $r->get('/users', [UserController::class, 'index'], roles: $admin);
        $r->get('/users/new', [UserController::class, 'create'], roles: $admin);
        $r->post('/users', [UserController::class, 'store'], roles: $admin);
        $r->get('/users/{id}/edit', [UserController::class, 'edit'], roles: $admin);
        $r->post('/users/{id}', [UserController::class, 'update'], roles: $admin);
        $r->post('/users/{id}/toggle', [UserController::class, 'toggle'], roles: $admin);
        $r->post('/users/{id}/unlock', [UserController::class, 'unlock'], roles: $admin);

        $r->get('/companies', [CompanyController::class, 'index'], roles: $admin);
        $r->get('/companies/new', [CompanyController::class, 'create'], roles: $admin);
        $r->post('/companies', [CompanyController::class, 'store'], roles: $admin);
        $r->get('/companies/{id}/edit', [CompanyController::class, 'edit'], roles: $admin);
        $r->post('/companies/{id}', [CompanyController::class, 'update'], roles: $admin);
        $r->post('/companies/{id}/toggle', [CompanyController::class, 'toggle'], roles: $admin);

        $r->get('/reports', [ReportController::class, 'index'], roles: $staff);
        $r->get('/audit', [AuditController::class, 'index'], roles: $admin);
    }
}
