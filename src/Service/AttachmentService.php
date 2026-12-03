<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Domain\Attachment;
use App\Domain\Ticket;
use App\Domain\TicketEventType;
use App\Domain\User;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Repository\AttachmentRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Security\Policy;
use App\Support\Clock;
use App\Support\UploadedFile;
use finfo;

/**
 * Validação e armazenamento de anexos. O tipo é conferido pelo conteúdo (finfo),
 * não pela extensão nem pelo tipo informado pelo navegador.
 */
final class AttachmentService
{
    public const MAX_FILES_PER_TICKET = 10;

    /** Tipos aceitos => extensões válidas para cada um (lista única, usada também no HTML). */
    public const ALLOWED = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
        'text/plain' => ['txt', 'log'],
        'application/zip' => ['zip'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
    ];

    /** Na demonstração pública, limite diário de anexos por empresa (evita lotar o banco gratuito). */
    private const DEMO_DAILY_BYTES_PER_COMPANY = 20 * 1024 * 1024;

    public function __construct(
        private readonly Database $db,
        private readonly AttachmentRepository $attachments,
        private readonly TicketRepository $tickets,
        private readonly TicketEventRepository $events,
        private readonly Policy $policy,
        private readonly Clock $clock,
        private readonly int $maxBytes,
        private readonly bool $demoMode = false,
    ) {
    }

    /** Valor do atributo accept dos campos de arquivo. */
    public static function acceptAttribute(): string
    {
        return implode(',', array_map(static fn (string $ext): string => '.' . $ext, array_merge(...array_values(self::ALLOWED))));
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
            throw new BusinessRuleException('Cada chamado aceita no máximo ' . self::MAX_FILES_PER_TICKET . ' anexos.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $valid = [];
        foreach ($files as $file) {
            $name = self::safeName($file->clientName);
            if (!$file->isValidUpload()) {
                throw new BusinessRuleException("{$name}: {$file->errorMessage()}");
            }
            if ($file->size > $this->maxBytes) {
                throw new BusinessRuleException(sprintf('%s: o limite é de %s por arquivo.', $name, format_bytes($this->maxBytes)));
            }
            $content = $file->contents();
            $mime = (string) $finfo->buffer($content);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!isset(self::ALLOWED[$mime]) || !in_array($extension, self::ALLOWED[$mime], true)) {
                throw new BusinessRuleException("{$name}: tipo de arquivo não permitido. Envie imagens, PDF, TXT, ZIP, DOCX ou XLSX.");
            }
            $valid[] = ['name' => $name, 'mime' => $mime, 'content' => $content];
        }

        return $valid;
    }

    /**
     * Grava anexos já validados (dentro da transação de quem chama).
     *
     * @param list<array{name: string, mime: string, content: string}> $validated
     */
    public function store(Ticket $ticket, User $actor, array $validated): void
    {
        if ($validated === []) {
            return;
        }
        if ($this->demoMode) {
            $since = $this->clock->sql($this->clock->now()->modify('-1 day'));
            $incoming = array_sum(array_map(static fn (array $f): int => strlen($f['content']), $validated));
            if ($this->attachments->bytesForCompanySince($ticket->companyId, $since) + $incoming > self::DEMO_DAILY_BYTES_PER_COMPANY) {
                throw new BusinessRuleException('Limite diário de anexos da demonstração atingido. Tente novamente amanhã.');
            }
        }
        foreach ($validated as $file) {
            $this->attachments->create($ticket->id, $actor->id, $file['name'], $file['mime'], $file['content']);
        }
        $this->events->record(
            $ticket->id,
            TicketEventType::AttachmentAdded,
            (count($validated) === 1 ? 'Anexo adicionado: ' : 'Anexos adicionados: ') . implode(', ', array_column($validated, 'name')),
            actorId: $actor->id,
        );
    }

    /**
     * Anexa arquivos a um chamado existente. O chamado fica travado durante a gravação,
     * então dois envios simultâneos não furam o limite de anexos.
     *
     * @param list<UploadedFile> $files
     */
    public function attach(User $actor, int $ticketId, array $files): int
    {
        if ($files === []) {
            throw new BusinessRuleException('Selecione pelo menos um arquivo.');
        }

        return $this->db->transaction(function () use ($actor, $ticketId, $files): int {
            $this->tickets->lock($ticketId);
            $ticket = $this->tickets->find($ticketId);
            // Quem não pode ver o chamado recebe 404: a resposta não confirma que ele existe.
            if ($ticket === null || !$this->policy->viewTicket($actor, $ticket)) {
                throw new NotFoundException('Chamado não encontrado.');
            }
            $this->policy->uploadAttachment($actor, $ticket)->authorize();
            $validated = $this->validate($files, $this->attachments->countForTicket($ticketId));
            $this->store($ticket, $actor, $validated);

            return count($validated);
        });
    }

    /**
     * @return array{attachment: Attachment, content: ?string} conteúdo nulo = o navegador já tem (304)
     */
    public function download(User $actor, int $attachmentId, string $ifNoneMatch = ''): array
    {
        $attachment = $this->attachments->find($attachmentId) ?? throw new NotFoundException('Anexo não encontrado.');
        $ticket = $this->tickets->find($attachment->ticketId);
        if ($ticket === null || !$this->policy->viewTicket($actor, $ticket)) {
            throw new NotFoundException('Anexo não encontrado.');
        }
        // O navegador já tem este conteúdo (mesmo hash): responde 304 sem ler o arquivo do banco.
        // A permissão é conferida antes, a cada revalidação.
        if ($attachment->sha256 !== '' && in_array($attachment->etag(), array_map('trim', explode(',', $ifNoneMatch)), true)) {
            return ['attachment' => $attachment, 'content' => null];
        }

        return ['attachment' => $attachment, 'content' => $this->attachments->content($attachmentId)];
    }

    private static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^\pL\pN._ -]+/u', '_', $name);
        $name = trim($name, '. ');

        return mb_substr($name === '' ? 'arquivo' : $name, 0, 120);
    }
}
