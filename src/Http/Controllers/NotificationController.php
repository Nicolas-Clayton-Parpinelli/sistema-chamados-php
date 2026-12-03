<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Repository\NotificationRepository;
use App\Security\Auth;
use App\Security\DatabaseSessionHandler;
use App\Security\Session;
use App\Service\NotificationService;
use App\Support\Paginator;
use App\View\View;

final class NotificationController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly NotificationRepository $notifications,
        private readonly NotificationService $service,
        private readonly DatabaseSessionHandler $sessions,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $paginator = new Paginator($this->notifications->countForUser($user->id, Paginator::countLimit(self::PER_PAGE)), $request->queryInt('page', 1), self::PER_PAGE);

        return $this->render('pages/notifications/index', [
            'notifications' => $this->notifications->forUser($user->id, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
        ]);
    }

    /**
     * Usado pelo JavaScript para atualizar o contador sem recarregar a página. A consulta periódica
     * não conta como atividade: um computador esquecido com o sistema aberto ainda expira por inatividade.
     */
    public function summary(Request $request): Response
    {
        $this->sessions->skipActivityUpdate();

        return Response::json(['unread' => $this->notifications->countUnread($this->user()->id)]);
    }

    public function open(Request $request): Response
    {
        $notification = $this->service->open($this->user()->id, $request->paramInt('id'));

        return Response::redirect($notification->ticketId !== null ? "/tickets/{$notification->ticketId}" : '/notifications');
    }

    public function readAll(Request $request): Response
    {
        $count = $this->service->markAllRead($this->user()->id);

        return $this->redirect('/notifications', $count > 0 ? 'Todas as notificações foram marcadas como lidas.' : null);
    }
}
