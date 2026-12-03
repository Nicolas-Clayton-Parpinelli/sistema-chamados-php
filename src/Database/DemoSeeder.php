<?php

declare(strict_types=1);

namespace App\Database;

use App\Domain\NotificationType;
use App\Domain\Priority;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Support\Clock;
use DateTimeImmutable;

/**
 * Popula o banco com um cenário de demonstração realista: empresas, equipe, chamados em todas
 * as etapas, OS com equipe, atrasos, comentários, anexos e notificações. As datas são relativas
 * ao momento da execução, então os painéis sempre parecem "vivos".
 */
final class DemoSeeder
{
    public const PASSWORD = 'Demo@2026';

    /** Contas exibidas na tela de login; ficam protegidas contra alteração de e-mail e senha. */
    public const ACCOUNTS = [
        'admin' => 'admin@demo.example',
        'attendant' => 'atendente@demo.example',
        'technician' => 'tecnico@demo.example',
        'client' => 'cliente@demo.example',
    ];

    private const TABLES = [
        'notifications', 'ticket_events', 'attachments', 'ticket_comments', 'work_order_technicians',
        'work_orders', 'tickets', 'sessions', 'users', 'companies', 'audit_logs', 'login_throttle',
    ];

    private DateTimeImmutable $now;
    private string $passwordHash;

    /** @var array<string, int> */
    private array $users = [];

    /** @var array<string, int> */
    private array $companies = [];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    public function run(): void
    {
        $this->now = $this->clock->now();
        $this->passwordHash = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
        mt_srand(20251112);

        $this->db->transaction(function (): void {
            $this->db->pdo()->exec('TRUNCATE ' . implode(', ', self::TABLES) . ' RESTART IDENTITY CASCADE');
            $this->seedCompanies();
            $this->seedUsers();
            $this->seedScenario();
            $this->seedHistory();
        });
    }

    private function seedCompanies(): void
    {
        $companies = [
            'padaria' => ['Padaria Pão Dourado Ltda', '112223330001', 'contato@paodourado.example', '(18) 3622-1010', 'Rua Marechal Deodoro, 450', 'Araçatuba'],
            'clinica' => ['Clínica Vida Plena', '445556660001', 'ti@vidaplena.example', '(18) 3641-2020', 'Av. Nove de Julho, 1200', 'Birigui'],
            'contabil' => ['Escritório Contábil Exatus', '778889990001', 'suporte@exatus.example', '(18) 3623-3030', 'Rua Tiradentes, 88, sala 12', 'Araçatuba'],
            'mercado' => ['Mercado Bom Preço', '223344550001', 'gerencia@bompreco.example', '(18) 3652-4040', 'Av. Brasil, 2100', 'Penápolis'],
        ];
        foreach ($companies as $key => [$name, $base, $email, $phone, $address, $city]) {
            $this->companies[$key] = $this->db->insert(
                'INSERT INTO companies (name, cnpj, email, phone, address, city, state, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$name, self::cnpj($base), $email, $phone, $address, $city, 'SP', $this->ago('60 days')],
            );
        }
    }

    private function seedUsers(): void
    {
        $users = [
            'admin' => ['Marina Costa', self::ACCOUNTS['admin'], 'admin', null, '(18) 99700-0001'],
            'rafael' => ['Rafael Souza', self::ACCOUNTS['attendant'], 'attendant', null, '(18) 99700-0002'],
            'juliana' => ['Juliana Lima', 'juliana@demo.example', 'attendant', null, '(18) 99700-0003'],
            'carlos' => ['Carlos Pereira', self::ACCOUNTS['technician'], 'technician', null, '(18) 99700-0004'],
            'ana' => ['Ana Ribeiro', 'ana@demo.example', 'technician', null, '(18) 99700-0005'],
            'bruno' => ['Bruno Martins', 'bruno@demo.example', 'technician', null, '(18) 99700-0006'],
            'fernanda' => ['Fernanda Alves', self::ACCOUNTS['client'], 'client', 'padaria', '(18) 99800-0001'],
            'paulo' => ['Paulo Henrique', 'paulo@vidaplena.example', 'client', 'clinica', '(18) 99800-0002'],
            'luciana' => ['Luciana Rocha', 'luciana@exatus.example', 'client', 'contabil', '(18) 99800-0003'],
            'jorge' => ['Jorge Nunes', 'jorge@bompreco.example', 'client', 'mercado', '(18) 99800-0004'],
        ];
        foreach ($users as $key => [$name, $email, $role, $company, $phone]) {
            $this->users[$key] = $this->db->insert(
                'INSERT INTO users (name, email, password_hash, role, company_id, phone, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$name, $email, $this->passwordHash, $role, $company === null ? null : $this->companies[$company], $phone, $this->ago('60 days')],
            );
        }
    }

    /**
     * Chamados que contam uma história em cada etapa do fluxo.
     */
    private function seedScenario(): void
    {
        // 1) Aberto há pouco, aguardando triagem.
        $t = $this->ticket('padaria', 'fernanda', 'Impressora fiscal não imprime o cupom', "Desde a abertura da loja a impressora fiscal do caixa 2 acende, mas não imprime o cupom. O sistema mostra 'erro de comunicação'. Já reiniciamos a impressora e o computador.", 'printer', 'high', '20 minutes');
        $this->comment($t, 'fernanda', 'O caixa 1 está funcionando normalmente, só o caixa 2 está com problema.', false, '15 minutes');
        $this->attachment($t, 'fernanda', 'erro-impressora.txt', "[08:02:11] ECF: falha ao abrir porta COM3\n[08:02:12] ECF: tentativa 2/3\n[08:02:14] ECF: timeout de comunicação\n", '18 minutes');
        $this->notify(['admin', 'rafael', 'juliana'], $t, NotificationType::TicketCreated, 'Novo chamado CH-%05d de Padaria Pão Dourado Ltda: Impressora fiscal não imprime o cupom', '20 minutes');

        // 2) Aberto há 2 horas.
        $t = $this->ticket('clinica', 'paulo', 'Computador da recepção reinicia sozinho', 'O computador da recepção reinicia sem aviso várias vezes ao dia, principalmente quando abrimos a agenda de pacientes. Às vezes aparece uma tela azul antes.', 'computer', 'medium', '2 hours');
        $this->notify(['admin', 'rafael', 'juliana'], $t, NotificationType::TicketCreated, 'Novo chamado CH-%05d de Clínica Vida Plena: Computador da recepção reinicia sozinho', '2 hours');

        // 3) Em triagem com o atendente.
        $t = $this->ticket('contabil', 'luciana', 'Wi-Fi do escritório caindo toda hora', 'A rede sem fio cai várias vezes por hora e todos os computadores perdem o acesso ao sistema contábil na nuvem. O roteador foi trocado de lugar na semana passada.', 'network', 'high', '1 hour');
        $this->assume($t, 'rafael', '50 minutes');
        $this->comment($t, 'rafael', 'Luciana, vocês conseguem me dizer o modelo do roteador e se a luz de internet fica piscando quando cai?', false, '45 minutes');
        $this->comment($t, 'luciana', 'É um TP-Link Archer C6. A luz de internet fica laranja quando cai.', false, '30 minutes');
        $this->comment($t, 'rafael', 'Provável problema no link da operadora ou no cabo WAN. Se não resolver por telefone, abrir OS com prioridade alta.', true, '25 minutes');

        // 4) OS disponível há 45 minutos (sem técnico: será escalonada pela rotina de manutenção).
        $t = $this->ticket('padaria', 'fernanda', 'Instalar antivírus nos computadores dos caixas', 'Precisamos instalar o antivírus nos três computadores dos caixas antes da auditoria da próxima semana.', 'computer', 'low', '3 hours');
        $this->assume($t, 'juliana', '2 hours');
        $this->workOrder($t, 'juliana', 'low', '45 minutes', 'Levar as licenças do antivírus. Os caixas só podem ser desligados entre 14h e 16h.');

        // 5) OS em andamento com principal + apoio, dentro do prazo.
        $t = $this->ticket('clinica', 'paulo', 'Servidor de prontuários muito lento', 'O sistema de prontuários está demorando mais de um minuto para abrir a ficha do paciente. Os médicos estão reclamando e há fila na recepção.', 'server', 'high', '3 hours');
        $this->assume($t, 'rafael', '170 minutes');
        $wo = $this->workOrder($t, 'rafael', 'high', '160 minutes', 'Prioridade máxima: a clínica está atendendo com fila. Verificar disco e memória do servidor.');
        $this->accept($wo, $t, 'carlos', '150 minutes');
        $this->support($wo, $t, 'ana', 'carlos', '120 minutes');
        $this->comment($t, 'carlos', 'Disco do servidor com 98% de uso. Liberando espaço e verificando os logs do banco.', false, '100 minutes');
        $this->comment($t, 'ana', 'Encontrei backups antigos ocupando 300 GB no volume de dados. Aguardando autorização para mover para o NAS.', true, '60 minutes');

        // 6) OS atrasada (prazo estourado) com o técnico de demonstração.
        $t = $this->ticket('contabil', 'luciana', 'Monitor do sócio piscando', 'O monitor da sala do sócio fica piscando e às vezes apaga por alguns segundos. Já trocamos o cabo HDMI.', 'tv', 'low', '4 days');
        $this->assume($t, 'juliana', '4 days');
        $wo = $this->workOrder($t, 'juliana', 'low', '4 days');
        $this->accept($wo, $t, 'carlos', '3 days');
        $this->comment($t, 'carlos', 'Aguardando a fonte de reposição chegar do fornecedor.', false, '2 days');

        // 7) Resolvido remotamente, aguardando o cliente confirmar.
        $t = $this->ticket('padaria', 'fernanda', 'Celular corporativo não sincroniza o e-mail', 'O celular do gerente parou de receber e-mails desde ontem. No computador está funcionando.', 'mobile', 'medium', '1 day');
        $this->assume($t, 'juliana', '23 hours');
        $this->resolve($t, 'juliana', 'A senha do e-mail tinha sido alterada no computador e o celular ainda usava a antiga. Atualizamos a senha no aplicativo por acesso remoto e a sincronização voltou.', '20 hours');

        // 8) Reaberto pelo cliente.
        $t = $this->ticket('clinica', 'paulo', 'Computador do consultório 3 não liga', 'O computador do consultório 3 não liga. Nenhuma luz acende quando apertamos o botão.', 'computer', 'high', '3 days');
        $this->assume($t, 'rafael', '3 days');
        $wo = $this->workOrder($t, 'rafael', 'high', '3 days');
        $this->accept($wo, $t, 'bruno', '3 days');
        $this->completeWorkOrder($wo, $t, ['bruno' => 'Fonte queimada substituída por uma nova de 500 W. Computador ligando e testado.'], '2 days', onTime: true);
        $this->event($t, 'paulo', TicketEventType::Reopened, 'Chamado reaberto pelo cliente: o computador voltou a desligar sozinho hoje de manhã.', TicketStatus::Resolved, TicketStatus::Reopened, null, '3 hours');
        $this->comment($t, 'paulo', 'Chamado reaberto: o computador voltou a desligar sozinho hoje de manhã, depois de uns 10 minutos ligado.', false, '3 hours');
        $this->db->execute("UPDATE tickets SET status = 'reopened', resolution = NULL, resolved_at = NULL, assigned_to = NULL, assumed_at = NULL, reopen_count = 1, updated_at = ? WHERE id = ?", [$this->ago('3 hours'), $t]);
        $this->notify(['rafael'], $t, NotificationType::TicketReopened, 'O chamado CH-%05d foi reaberto pelo cliente.', '3 hours');

        // 9) Cancelado pelo cliente.
        $t = $this->ticket('contabil', 'luciana', 'Instalar impressora nova na recepção', 'Compramos uma impressora multifuncional para a recepção e precisamos instalar em rede.', 'printer', 'low', '6 days');
        $this->event($t, 'luciana', TicketEventType::Cancelled, 'Chamado cancelado: o fornecedor da impressora fez a instalação junto com a entrega.', TicketStatus::Open, TicketStatus::Cancelled, null, '5 days');
        $this->db->execute(
            "UPDATE tickets SET status = 'cancelled', cancelled_at = ?, cancel_reason = ? WHERE id = ?",
            [$this->ago('5 days'), 'O fornecedor da impressora fez a instalação junto com a entrega.', $t],
        );

        // 10) Concluído com dois técnicos e encerrado.
        $t = $this->ticket('contabil', 'luciana', 'Configurar backup automático dos arquivos', 'Queremos que os arquivos da pasta de clientes sejam copiados todos os dias para um HD externo e para a nuvem.', 'server', 'medium', '7 days');
        $this->assume($t, 'rafael', '7 days');
        $wo = $this->workOrder($t, 'rafael', 'medium', '7 days');
        $this->accept($wo, $t, 'carlos', '7 days');
        $this->support($wo, $t, 'bruno', 'carlos', '7 days');
        $this->completeWorkOrder($wo, $t, [
            'bruno' => 'HD externo formatado e tarefa agendada às 19h configurada.',
            'carlos' => 'Backup em nuvem configurado com retenção de 30 dias. Restauração testada com sucesso.',
        ], '6 days', onTime: true);
        $this->close($t, 'luciana', '6 days');
    }

    /**
     * Histórico dos últimos 30 dias para os gráficos e relatórios terem volume.
     */
    private function seedHistory(): void
    {
        $samples = [
            ['padaria', 'fernanda', 'Leitor de código de barras sem resposta', 'printer'],
            ['clinica', 'paulo', 'Atualizar sistema operacional da recepção', 'computer'],
            ['contabil', 'luciana', 'Lentidão no acesso à pasta compartilhada', 'network'],
            ['mercado', 'jorge', 'Balança não comunica com o PDV', 'other'],
            ['padaria', 'fernanda', 'Troca de toner da impressora do escritório', 'printer'],
            ['clinica', 'paulo', 'Tablet da triagem não conecta no Wi-Fi', 'mobile'],
            ['contabil', 'luciana', 'Certificado digital não aparece no navegador', 'computer'],
            ['mercado', 'jorge', 'Câmera do estoque sem imagem', 'tv'],
            ['padaria', 'fernanda', 'Configurar e-mail no computador novo', 'computer'],
            ['clinica', 'paulo', 'Ramal telefônico da recepção mudo', 'other'],
            ['contabil', 'luciana', 'Notebook com tela azul ao iniciar', 'computer'],
            ['mercado', 'jorge', 'Internet do caixa caindo à tarde', 'network'],
            ['clinica', 'paulo', 'Servidor de imagens sem espaço', 'server'],
            ['padaria', 'fernanda', 'Mouse e teclado sem fio falhando', 'computer'],
            ['mercado', 'jorge', 'Impressora de etiquetas desalinhada', 'printer'],
            ['contabil', 'luciana', 'Backup do sistema contábil falhou', 'server'],
            ['clinica', 'paulo', 'Monitor da sala de espera sem sinal', 'tv'],
            ['mercado', 'jorge', 'Computador do gerente muito lento', 'computer'],
        ];
        $attendants = ['rafael', 'juliana', 'admin'];
        $technicians = ['carlos', 'ana', 'bruno'];
        $priorities = ['low', 'medium', 'medium', 'high'];

        foreach ($samples as $index => [$company, $client, $title, $category]) {
            $daysAgo = 8 + (int) floor($index * 21 / count($samples)) + mt_rand(0, 1);
            $hour = mt_rand(8, 17);
            $opened = "{$daysAgo} days -{$hour} hours";
            $priority = $priorities[mt_rand(0, 3)];
            $attendant = $attendants[$index % 3];
            $technician = $technicians[mt_rand(0, 2)];
            $description = "Chamado aberto pelo cliente: {$title}. Problema relatado no dia a dia da empresa e acompanhado pela equipe de suporte.";

            $t = $this->ticket($company, $client, $title, $description, $category, $priority, $opened);
            $assumeMinutes = mt_rand(5, 45);
            $this->assume($t, $attendant, $this->shift($opened, $assumeMinutes));

            if ($index % 5 === 4) {
                $this->resolve($t, $attendant, 'Problema resolvido por acesso remoto, sem necessidade de visita técnica.', $this->shift($opened, $assumeMinutes + 40));
                $this->close($t, $client, $this->shift($opened, 60 * 24));
                continue;
            }

            $wo = $this->workOrder($t, $attendant, $priority, $this->shift($opened, $assumeMinutes + 10));
            $this->accept($wo, $t, $technician, $this->shift($opened, $assumeMinutes + 25));
            $sla = ['high' => 4, 'medium' => 24, 'low' => 72][$priority] * 60;
            $late = $index % 6 === 5;
            $workMinutes = $late ? $sla + mt_rand(60, 300) : (int) ($sla * mt_rand(20, 80) / 100);
            $this->completeWorkOrder(
                $wo,
                $t,
                [$technician => 'Atendimento realizado no local, equipamento testado com o cliente.'],
                $this->shift($opened, $assumeMinutes + 10 + $workMinutes),
                onTime: !$late,
            );
            $this->close($t, $client, $this->shift($opened, $assumeMinutes + 10 + $workMinutes + 180));
        }

        // Notificações recentes para cada perfil de demonstração.
        $this->notify(['carlos'], null, NotificationType::WorkOrderOverdue, 'Há uma OS sua com prazo estourado. Confira em "Minhas OS".', '1 day', read: false);
        $this->notify(['fernanda'], null, NotificationType::TicketResolved, 'Um chamado seu foi resolvido. Confira e confirme o encerramento.', '20 hours', read: false);
    }

    // ---- Construtores do cenário ----------------------------------------

    private function ticket(string $company, string $client, string $title, string $description, string $category, string $priority, string $ago): int
    {
        $at = $this->ago($ago);
        $id = $this->db->insert(
            'INSERT INTO tickets (company_id, opened_by, title, description, category, priority, address, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, (SELECT address || \' - \' || city FROM companies WHERE id = ?), ?, ?)',
            [$this->companies[$company], $this->users[$client], $title, $description, $category, $priority, $this->companies[$company], $at, $at],
        );
        $this->event($id, $client, TicketEventType::Created, 'Chamado aberto', null, TicketStatus::Open, null, $ago);

        return $id;
    }

    private function assume(int $ticketId, string $user, string $ago): void
    {
        $at = $this->ago($ago);
        $this->db->execute(
            "UPDATE tickets SET status = 'assumed', assigned_to = ?, assumed_at = ?, updated_at = ? WHERE id = ?",
            [$this->users[$user], $at, $at, $ticketId],
        );
        $name = (string) $this->db->fetchValue('SELECT name FROM users WHERE id = ?', [$this->users[$user]]);
        $this->event($ticketId, $user, TicketEventType::Assumed, "Chamado assumido por {$name}", TicketStatus::Open, TicketStatus::Assumed, null, $ago);
    }

    private function resolve(int $ticketId, string $user, string $resolution, string $ago): void
    {
        $at = $this->ago($ago);
        $this->db->execute(
            "UPDATE tickets SET status = 'resolved', resolution = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
            [$resolution, $at, $at, $ticketId],
        );
        $this->event($ticketId, $user, TicketEventType::Resolved, 'Resolvido remotamente: ' . $resolution, TicketStatus::Assumed, TicketStatus::Resolved, null, $ago);
    }

    private function close(int $ticketId, string $user, string $ago): void
    {
        $at = $this->ago($ago);
        $this->db->execute("UPDATE tickets SET status = 'closed', closed_at = ?, updated_at = ? WHERE id = ?", [$at, $at, $ticketId]);
        $this->event($ticketId, $user, TicketEventType::Closed, 'Solução confirmada pelo cliente', TicketStatus::Resolved, TicketStatus::Closed, null, $ago);
    }

    private function workOrder(int $ticketId, string $user, string $priority, string $ago, ?string $notes = null): int
    {
        $created = $this->at($ago);
        $hours = Priority::from($priority)->slaHours();
        $id = $this->db->insert(
            'INSERT INTO work_orders (ticket_id, created_by, priority, deadline_at, notes, created_at, updated_at, available_since) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $this->users[$user], $priority, $this->clock->sql($created->modify("+{$hours} hours")), $notes, $this->clock->sql($created), $this->clock->sql($created), $this->clock->sql($created)],
        );
        $this->db->execute("UPDATE tickets SET status = 'awaiting_technician' WHERE id = ?", [$ticketId]);
        $this->event($ticketId, $user, TicketEventType::WorkOrderCreated, sprintf('OS-%05d criada (prazo de %dh)', $id, $hours), TicketStatus::Assumed, TicketStatus::AwaitingTechnician, $id, $ago);

        return $id;
    }

    private function accept(int $workOrderId, int $ticketId, string $technician, string $ago): void
    {
        $at = $this->ago($ago);
        $this->db->execute(
            "INSERT INTO work_order_technicians (work_order_id, technician_id, role, joined_at) VALUES (?, ?, 'primary', ?)",
            [$workOrderId, $this->users[$technician], $at],
        );
        $this->db->execute("UPDATE work_orders SET status = 'in_progress', accepted_at = ? WHERE id = ?", [$at, $workOrderId]);
        $this->db->execute("UPDATE tickets SET status = 'in_progress' WHERE id = ?", [$ticketId]);
        $name = (string) $this->db->fetchValue('SELECT name FROM users WHERE id = ?', [$this->users[$technician]]);
        $this->event($ticketId, $technician, TicketEventType::WorkOrderAccepted, "{$name} aceitou a OS e é o técnico principal", TicketStatus::AwaitingTechnician, TicketStatus::InProgress, $workOrderId, $ago);
    }

    private function support(int $workOrderId, int $ticketId, string $technician, string $by, string $ago): void
    {
        $this->db->execute(
            "INSERT INTO work_order_technicians (work_order_id, technician_id, role, joined_at) VALUES (?, ?, 'support', ?)",
            [$workOrderId, $this->users[$technician], $this->ago($ago)],
        );
        $name = (string) $this->db->fetchValue('SELECT name FROM users WHERE id = ?', [$this->users[$technician]]);
        $this->event($ticketId, $by, TicketEventType::TechnicianAdded, "{$name} entrou como apoio", null, null, $workOrderId, $ago);
    }

    /**
     * @param array<string, string> $notesByTechnician
     */
    private function completeWorkOrder(int $workOrderId, int $ticketId, array $notesByTechnician, string $ago, bool $onTime): void
    {
        // O prazo é o da regra (criação + SLA da prioridade) e não é mexido: para o cenário "no prazo"
        // ou "atrasado" dar certo, quem se ajusta é o horário da conclusão.
        $deadline = new DateTimeImmutable((string) $this->db->fetchValue('SELECT deadline_at FROM work_orders WHERE id = ?', [$workOrderId]));
        $accepted = new DateTimeImmutable((string) $this->db->fetchValue('SELECT accepted_at FROM work_orders WHERE id = ?', [$workOrderId]));
        $at = $this->at($ago);
        if ($onTime && $at >= $deadline) {
            $at = max($accepted->modify('+40 minutes'), $deadline->modify('-30 minutes'));
        } elseif (!$onTime && $at <= $deadline) {
            $at = min($this->now, $deadline->modify('+2 hours'));
        }
        // Fora do prazo, a regra exige o motivo do atraso (como na tela de conclusão).
        $delays = ['A peça de reposição chegou do fornecedor só no dia seguinte.', 'O cliente só liberou o acesso à sala no fim da tarde.', 'Foi preciso esperar a operadora reativar o link de internet.'];
        $delay = $onTime ? null : $delays[$workOrderId % count($delays)];
        $offset = count($notesByTechnician);
        foreach ($notesByTechnician as $technician => $notes) {
            $when = $at->modify('-' . (--$offset * 15) . ' minutes');
            $this->db->execute(
                "UPDATE work_order_technicians SET status = 'completed', notes = ?, delay_reason = ?, completed_at = ? WHERE work_order_id = ? AND technician_id = ?",
                [$notes, $delay, $this->clock->sql($when), $workOrderId, $this->users[$technician]],
            );
            $text = $delay !== null ? "Parte concluída fora do prazo: {$notes} Motivo do atraso: {$delay}" : "Parte concluída: {$notes}";
            $this->event($ticketId, $technician, TicketEventType::TechnicianCompleted, $text, null, null, $workOrderId, null, $when);
        }
        $this->db->execute("UPDATE work_orders SET status = 'completed', completed_at = ? WHERE id = ?", [$this->clock->sql($at), $workOrderId]);
        $this->db->execute(
            "UPDATE tickets SET status = 'resolved', resolved_at = ?, resolution = ? WHERE id = ?",
            [$this->clock->sql($at), implode("\n", $notesByTechnician), $ticketId],
        );
        $last = (string) array_key_last($notesByTechnician);
        $this->event($ticketId, $last, TicketEventType::WorkOrderCompleted, sprintf('OS-%05d concluída por toda a equipe', $workOrderId), TicketStatus::InProgress, TicketStatus::Resolved, $workOrderId, null, $at);
    }

    private function comment(int $ticketId, string $user, string $body, bool $internal, string $ago): void
    {
        $this->db->execute(
            'INSERT INTO ticket_comments (ticket_id, user_id, body, is_internal, created_at) VALUES (?, ?, ?, ?, ?)',
            [$ticketId, $this->users[$user], $body, $internal, $this->ago($ago)],
        );
    }

    private function attachment(int $ticketId, string $user, string $name, string $content, string $ago): void
    {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO attachments (ticket_id, uploaded_by, original_name, mime_type, size_bytes, sha256, content, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $ticketId, \PDO::PARAM_INT);
        $statement->bindValue(2, $this->users[$user], \PDO::PARAM_INT);
        $statement->bindValue(3, $name);
        $statement->bindValue(4, 'text/plain');
        $statement->bindValue(5, strlen($content), \PDO::PARAM_INT);
        $statement->bindValue(6, hash('sha256', $content));
        $statement->bindValue(7, $content, \PDO::PARAM_LOB);
        $statement->bindValue(8, $this->ago($ago));
        $statement->execute();
        $this->event($ticketId, $user, TicketEventType::AttachmentAdded, "Anexo adicionado: {$name}", null, null, null, $ago);
    }

    /**
     * @param list<string> $users
     */
    private function notify(array $users, ?int $ticketId, NotificationType $type, string $message, string $ago, bool $read = false): void
    {
        foreach ($users as $user) {
            $this->db->execute(
                'INSERT INTO notifications (user_id, ticket_id, type, message, read_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$this->users[$user], $ticketId, $type->value, sprintf($message, $ticketId ?? 0), $read ? $this->ago($ago) : null, $this->ago($ago)],
            );
        }
    }

    private function event(
        int $ticketId,
        ?string $user,
        TicketEventType $type,
        string $description,
        ?TicketStatus $old,
        ?TicketStatus $new,
        ?int $workOrderId,
        ?string $ago,
        ?DateTimeImmutable $at = null,
    ): void {
        $this->db->execute(
            'INSERT INTO ticket_events (ticket_id, work_order_id, user_id, action, description, old_status, new_status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $workOrderId, $user === null ? null : $this->users[$user], $type->value, $description, $old?->value, $new?->value,
                $at !== null ? $this->clock->sql($at) : $this->ago((string) $ago)],
        );
    }

    // ---- Datas -----------------------------------------------------------

    private function at(string $ago): DateTimeImmutable
    {
        return $this->now->modify('-' . $ago);
    }

    private function ago(string $ago): string
    {
        return $this->clock->sql($this->at($ago));
    }

    /** "X days -Y hours" deslocado N minutos para frente (mais perto de agora). */
    private function shift(string $ago, int $minutes): string
    {
        $moment = $this->at($ago)->modify("+{$minutes} minutes");
        $diff = $this->now->getTimestamp() - $moment->getTimestamp();

        return max(60, $diff) . ' seconds';
    }

    /** Gera um CNPJ válido a partir dos 12 primeiros dígitos. */
    private static function cnpj(string $base): string
    {
        $digits = $base;
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $weights) {
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (int) $digits[$i] * $w;
            }
            $rest = $sum % 11;
            $digits .= (string) ($rest < 2 ? 0 : 11 - $rest);
        }

        return $digits;
    }
}
