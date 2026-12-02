<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exception\NotFoundException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\NotificationRepository;
use App\Security\Auth;
use App\Security\Session;
use App\Support\Paginator;
use App\View\View;

final class NotificationController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(View $view, Session $session, Auth $auth, private readonly NotificationRepository $notifications)
    {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $paginator = new Paginator($this->notifications->countForUser($user->id), $request->queryInt('page', 1), self::PER_PAGE);

        return $this->render('pages/notifications/index', [
            'notifications' => $this->notifications->forUser($user->id, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
        ]);
    }

    /** Usado pelo JavaScript para atualizar o contador sem recarregar a página. */
    public function summary(Request $request): Response
    {
        return Response::json(['unread' => $this->notifications->countUnread($this->user()->id)]);
    }

    public function open(Request $request): Response
    {
        $user = $this->user();
        $notification = $this->notifications->find($request->paramInt('id'), $user->id)
            ?? throw new NotFoundException('Notificação não encontrada.');
        $this->notifications->markRead($notification->id, $user->id);

        return Response::redirect($notification->ticketId !== null ? "/tickets/{$notification->ticketId}" : '/notifications');
    }

    public function readAll(Request $request): Response
    {
        $count = $this->notifications->markAllRead($this->user()->id);

        return $this->redirect('/notifications', $count > 0 ? 'Todas as notificações foram marcadas como lidas.' : null);
    }
}
