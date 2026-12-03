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
        $result = $this->service->download($this->user(), $request->paramInt('id'), $request->header('if-none-match'));
        $attachment = $result['attachment'];
        // O conteúdo de um anexo nunca muda: cache privado curto + ETag (hash) para revalidar sem baixar de novo.
        $cache = ['Cache-Control' => 'private, max-age=3600', 'ETag' => $attachment->etag()];
        if ($result['content'] === null) {
            return new Response('', 304, $cache);
        }

        return Response::download($result['content'], $attachment->originalName, $attachment->mimeType, $attachment->opensInBrowser())
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('Cache-Control', $cache['Cache-Control'])
            ->withHeader('ETag', $cache['ETag']);
    }
}
