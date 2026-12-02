<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Role;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Service\AttachmentService;
use App\Service\TicketService;
use App\Support\UploadedFile;

final class AttachmentTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'anexo');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return new UploadedFile($name, $path, strlen($content), UPLOAD_ERR_OK, requireHttpUpload: false);
    }

    private function pngBytes(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==');
    }

    public function testStoresValidFilesWhenOpeningTicket(): void
    {
        $client = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($client, $this->ticketInput(), [
            $this->file('erro.txt', "linha 1\nlinha 2"),
            $this->file('foto.png', $this->pngBytes()),
        ]);

        $rows = $this->db->fetchAll('SELECT original_name, mime_type, size_bytes FROM attachments WHERE ticket_id = ? ORDER BY id', [$ticketId]);
        self::assertSame('text/plain', $rows[0]['mime_type']);
        self::assertSame('image/png', $rows[1]['mime_type']);

        $download = $this->service(AttachmentService::class)->download($client, 1);
        self::assertSame("linha 1\nlinha 2", $download['content']);
    }

    public function testRejectsFileWhoseContentDoesNotMatchExtension(): void
    {
        $client = $this->user(Role::Client);

        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('tipo de arquivo não permitido');
        // Script PHP disfarçado de imagem.
        $this->service(TicketService::class)->open($client, $this->ticketInput(), [
            $this->file('foto.png', "<?php system(\$_GET['c']); ?>"),
        ]);
    }

    public function testRejectsOversizedFileAndKeepsNothing(): void
    {
        $client = $this->user(Role::Client);

        try {
            $this->service(TicketService::class)->open($client, $this->ticketInput(), [
                $this->file('grande.txt', str_repeat('a', 1024 * 1024 + 1)),
            ]);
            self::fail('Arquivo acima do limite');
        } catch (BusinessRuleException $e) {
            self::assertStringContainsString('limite', $e->getMessage());
        }
        self::assertSame(0, $this->countRows('tickets'), 'o chamado não é criado pela metade');
    }

    public function testSanitizesFileName(): void
    {
        $client = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($client, $this->ticketInput());
        $this->service(AttachmentService::class)->attach($client, $ticketId, [$this->file('../../etc/<passwd>.txt', 'conteudo')]);

        self::assertSame('_passwd_.txt', $this->db->fetchValue('SELECT original_name FROM attachments'));
    }

    public function testOtherCompanyCannotDownload(): void
    {
        $owner = $this->user(Role::Client);
        $stranger = $this->user(Role::Client);
        $this->service(TicketService::class)->open($owner, $this->ticketInput(), [$this->file('a.txt', 'segredo')]);

        $this->expectException(NotFoundException::class);
        $this->service(AttachmentService::class)->download($stranger, 1);
    }
}
