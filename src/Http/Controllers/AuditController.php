<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\AuditAction;
use App\Exception\AuthorizationException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\AuditLogRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Support\Paginator;
use App\View\View;

final class AuditController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly AuditLogRepository $logs,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        if (!$this->policy->viewAuditLog($this->user())) {
            throw new AuthorizationException();
        }
        $action = AuditAction::tryFrom($request->query('action'));
        $paginator = new Paginator($this->logs->count($action), $request->queryInt('page', 1), self::PER_PAGE);

        return $this->render('pages/audit/index', [
            'logs' => $this->logs->latest($paginator->perPage, $paginator->offset(), $action),
            'paginator' => $paginator,
            'actions' => $this->logs->actionsInUse(),
            'action' => $action,
            'query' => ['action' => $action?->value ?? ''],
        ]);
    }
}
