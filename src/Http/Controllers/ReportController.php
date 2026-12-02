<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Repository\ReportRepository;
use App\Security\Auth;
use App\Security\Session;
use App\Support\Clock;
use App\View\View;

final class ReportController extends Controller
{
    private const PERIODS = [7 => 'Últimos 7 dias', 30 => 'Últimos 30 dias', 90 => 'Últimos 90 dias'];

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly ReportRepository $reports,
        private readonly Clock $clock,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $days = $request->queryInt('days', 30);
        $days = array_key_exists($days, self::PERIODS) ? $days : 30;
        $since = $this->clock->sql($this->clock->now()->modify("-{$days} days"));

        return $this->render('pages/reports/index', [
            'days' => $days,
            'periods' => self::PERIODS,
            'summary' => $this->reports->summary($since),
            'byStatus' => $this->reports->countBy('status', $since),
            'byPriority' => $this->reports->countBy('priority', $since),
            'byCategory' => $this->reports->countBy('category', $since),
            'daily' => $this->reports->daily(min($days, 30), date_default_timezone_get()),
            'technicians' => $this->reports->technicianPerformance($since),
            'attendants' => $this->reports->attendantPerformance($since),
            'companies' => $this->reports->topCompanies($since),
        ]);
    }
}
