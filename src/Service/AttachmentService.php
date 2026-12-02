<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Attachment;
use App\Domain\AuthorizationException;
use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Domain\Ticket;
use App\Domain\User;
use App\Http\UploadedFile;
use App\Repository\AttachmentRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Security\Policy;
use finfo;

/**
 * Validação e armazenamento de anexos. O tipo é conferido pelo conteúdo (finfo),
 * não pela extensão informada pelo navegador.
 */
class AttachmentService
{
    public const MAX_FILES_PER_TICKET = 10;

    /** Tipos MIME aceitos => extensões válidas para cada um. */
    private const ALLOWED = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
        'text/plain' => ['txt', 'log'],
        'application/zip' => ['zip'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
    ];

    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly TicketRepository $tickets,
        private readonly TicketEventRepository $events,
        private readonly Policy $policy,
        private readonly int $maxBytes,
    ) {
    }

    /**
     * Confere os arquivos antes de qualquer gravação.
     *
     * @param list<UploadedFile> $files
     * @return list<array{name: string, mime: string, content: string}>
     */
    public function validate(array $files, int $alreadyAttached = 0): array
    {
        if (count($files) + $alreadyAttached > self::MAX_FILES_PER_TICKET) {
            throw new DomainException('Cada chamado aceita no máximo ' . self::MAX_FILES_PER_TICKET . ' anexos.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $valid = [];
        foreach ($files as $file) {
            $name = $this->safeName($file->clientName);
            if (!$file->isValidUpload()) {
                throw new DomainException("{$name}: {$file->errorMessage()}");
            }
            if ($file->size > $this->maxBytes) {
                throw new DomainException(sprintf('%s: o limite é de %d MB por arquivo.', $name, intdiv($this->maxBytes, 1024 * 1024)));
            }
            $content = $file->contents();
            $mime = (string) $finfo->buffer($content);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!isset(self::ALLOWED[$mime]) || !in_array($extension, self::ALLOWED[$mime], true)) {
                throw new DomainException("{$name}: tipo de arquivo não permitido. Envie imagens, PDF, TXT, ZIP, DOCX ou XLSX.");
            }
            $valid[] = ['name' => $name, 'mime' => $mime, 'content' => $content];
        }

        return $valid;
    }

    /**
     * @param list<array{name: string, mime: string, content: string}> $validated
     */
    public function store(Ticket $ticket, User $actor, array $validated): void
    {
        foreach ($validated as $file) {
            $this->attachments->create($ticket->id, $actor->id, $file['name'], $file['mime'], $file['content']);
        }
        if ($validated !== []) {
            $names = implode(', ', array_column($validated, 'name'));
            $this->events->record($ticket->id, $actor->id, 'ATTACHMENT_ADDED', "Anexo(s) adicionado(s): {$names}");
        }
    }

    /**
     * @param list<UploadedFile> $files
     */
    public function attach(User $actor, int $ticketId, array $files): int
    {
        $ticket = $this->tickets->find($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');
        if (!$this->policy->uploadAttachment($actor, $ticket)) {
            throw new AuthorizationException();
        }
        if ($files === []) {
            throw new DomainException('Selecione pelo menos um arquivo.');
        }
        $validated = $this->validate($files, $this->attachments->countForTicket($ticketId));
        $this->store($ticket, $actor, $validated);

        return count($validated);
    }

    /**
     * @return array{attachment: Attachment, content: string}
     */
    public function download(User $actor, int $attachmentId): array
    {
        $attachment = $this->attachments->find($attachmentId) ?? throw new NotFoundException('Anexo não encontrado.');
        $ticket = $this->tickets->find($attachment->ticketId) ?? throw new NotFoundException();
        if (!$this->policy->viewTicket($actor, $ticket)) {
            // 404 em vez de 403: não confirma a existência de anexos de outras empresas.
            throw new NotFoundException('Anexo não encontrado.');
        }

        return ['attachment' => $attachment, 'content' => $this->attachments->content($attachmentId)];
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^\pL\pN._ -]+/u', '_', $name);
        $name = trim($name, '. ');

        return mb_substr($name === '' ? 'arquivo' : $name, 0, 120);
    }
}
