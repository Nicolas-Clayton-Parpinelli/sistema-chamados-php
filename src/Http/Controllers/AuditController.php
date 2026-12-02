<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Repository\AuditLogRepository;
use App\Security\Auth;
use App\Security\Session;
use App\Support\Paginator;
use App\View\View;

final class AuditController extends Controller
{
    public function __construct(View $view, Session $session, Auth $auth, private readonly AuditLogRepository $logs)
    {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $actions = $this->logs->actions();
        $action = in_array($request->query('action'), $actions, true) ? $request->query('action') : '';
        $paginator = new Paginator($this->logs->count($action), $request->queryInt('page', 1), 30);

        return $this->render('pages/audit/index', [
            'logs' => $this->logs->latest($paginator->perPage, $paginator->offset(), $action),
            'paginator' => $paginator,
            'actions' => $actions,
            'action' => $action,
            'query' => ['action' => $action],
        ]);
    }
}
