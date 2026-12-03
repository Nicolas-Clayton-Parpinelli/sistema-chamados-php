<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exception\AuthorizationException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ReportRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Support\Config;
use App\View\View;

final class ReportController extends Controller
{
    private const PERIODS = [7 => 'Últimos 7 dias', 30 => 'Últimos 30 dias', 90 => 'Últimos 90 dias'];
    private const DEFAULT_DAYS = 30;
    private const MAX_CHART_DAYS = 30;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly ReportRepository $reports,
        private readonly Config $config,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        if (!$this->policy->viewReports($this->user())) {
            throw new AuthorizationException();
        }
        $days = $request->queryInt('days', self::DEFAULT_DAYS);
        $days = array_key_exists($days, self::PERIODS) ? $days : self::DEFAULT_DAYS;
        $since = $this->reports->periodStart($days, $this->config->timezone);

        return $this->render('pages/reports/index', [
            'days' => $days,
            'periods' => self::PERIODS,
            'summary' => $this->reports->summary($since),
            'byStatus' => $this->reports->countBy('status', $since),
            'byPriority' => $this->reports->countBy('priority', $since),
            'byCategory' => $this->reports->countBy('category', $since),
            'daily' => $this->reports->daily(min($days, self::MAX_CHART_DAYS), $this->config->timezone),
            'technicians' => $this->reports->technicianPerformance($since),
            'attendants' => $this->reports->attendantPerformance($since),
            'companies' => $this->reports->topCompanies($since),
            'delays' => $this->reports->delayReasons($since),
        ]);
    }
}
