<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Security\Auth;
use App\Security\Session;
use App\Service\AttachmentService;
use App\View\View;

final class AttachmentController extends Controller
{
    public function __construct(View $view, Session $session, Auth $auth, private readonly AttachmentService $service)
    {
        parent::__construct($view, $session, $auth);
    }

    public function store(Request $request): Response
    {
        $id = $request->paramInt('id');
        $count = $this->service->attach($this->user(), $id, $request->files('attachments'));

        return $this->redirect("/tickets/{$id}#anexos", $count === 1 ? 'Anexo enviado.' : "{$count} anexos enviados.");
    }

    public function download(Request $request): Response
    {
        $result = $this->service->download($this->user(), $request->paramInt('id'));
        $attachment = $result['attachment'];
        // Imagens e PDF abrem no navegador; o resto é sempre baixado.
        $inline = $attachment->isImage() || $attachment->mimeType === 'application/pdf';

        return Response::download($result['content'], $attachment->originalName, $attachment->mimeType, $inline)
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    }
}
