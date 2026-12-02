# Arquitetura

## Camadas

| Camada | Onde | Responsabilidade |
|---|---|---|
| Entrada HTTP | `public/index.php`, `src/Http/Kernel.php` | Monta a requisição, inicia a sessão, confere CSRF, login e perfil da rota, converte exceções em respostas e aplica os cabeçalhos de segurança. |
| Rotas | `src/Http/Routes.php` | Mapa de URLs para controllers, com o perfil exigido em cada rota. |
| Controllers | `src/Http/Controllers` | Finos: leem a requisição, chamam um serviço e escolhem a resposta. |
| Serviços | `src/Service` | Casos de uso. Conferem a permissão na `Policy`, travam as linhas necessárias, validam o estado e registram o evento na linha do tempo. |
| Autorização | `src/Security/Policy.php` | Todas as regras de "quem pode fazer o quê". As telas usam os mesmos métodos para decidir quais botões mostrar. |
| Repositórios | `src/Repository` | SQL com prepared statements. A visibilidade por perfil fica no próprio `WHERE`. |
| Domínio | `src/Domain` | Enums (status, prioridade, categoria, perfil) e objetos de leitura imutáveis. |
| Templates | `templates/` | PHP puro com escape (`e()`) em toda saída. |

Exceções usadas como sinal entre as camadas:

| Exceção | Resposta |
|---|---|
| `ValidationException` | Volta ao formulário com os erros por campo e o que foi digitado. |
| `DomainException` | Volta à página anterior com a mensagem da regra violada. |
| `AuthorizationException` | 403 |
| `NotFoundException` | 404 (também usada quando o usuário não pode ver o registro). |

## Modelo de dados

```mermaid
erDiagram
    companies ||--o{ users : "tem (clientes)"
    companies ||--o{ tickets : abre
    users ||--o{ tickets : "abre / é responsável"
    tickets ||--o{ work_orders : gera
    work_orders ||--o{ work_order_technicians : equipe
    users ||--o{ work_order_technicians : participa
    tickets ||--o{ ticket_comments : conversa
    tickets ||--o{ attachments : anexos
    tickets ||--o{ ticket_events : "linha do tempo"
    users ||--o{ notifications : recebe
    users ||--o{ audit_logs : registra
```

Garantias no próprio banco:

- `users_company_matches_role`: usuário cliente sempre tem empresa e a equipe interna nunca tem.
- `work_orders_one_active_per_ticket`: índice único parcial, com no máximo uma OS disponível ou em andamento por chamado.
- `work_order_one_primary`: índice único parcial, com no máximo um técnico principal por OS.
- `CHECK` em todos os campos de status, prioridade e categoria.

## Ciclo de vida do chamado

```mermaid
stateDiagram-v2
    [*] --> Aberto
    Aberto --> EmTriagem: atendente assume
    Reaberto --> EmTriagem: atendente assume
    EmTriagem --> AguardandoTecnico: cria OS
    EmTriagem --> Resolvido: resolve sem visita
    AguardandoTecnico --> EmAtendimento: técnico aceita
    EmAtendimento --> AguardandoTecnico: último técnico sai
    EmAtendimento --> EmTriagem: OS cancelada
    EmAtendimento --> Resolvido: todos concluem
    Resolvido --> Encerrado: cliente confirma
    Resolvido --> Reaberto: cliente reabre
    Encerrado --> Reaberto: cliente reabre
    Aberto --> Cancelado
    EmTriagem --> Cancelado
    AguardandoTecnico --> Cancelado
    EmAtendimento --> Cancelado
```

As transições permitidas ficam em `App\Domain\TicketStatus::allowedTransitions()`.

## Aceite da OS sem disputa

```mermaid
sequenceDiagram
    participant A as Técnico A
    participant B as Técnico B
    participant DB as PostgreSQL
    A->>DB: BEGIN; SELECT ... FROM work_orders WHERE id = 7 FOR UPDATE
    B->>DB: BEGIN; SELECT ... FOR UPDATE (espera a trava)
    A->>DB: status = in_progress, A vira principal; COMMIT
    DB-->>B: linha liberada, status = in_progress
    B->>DB: ROLLBACK ("Esta OS já foi aceita por outro técnico")
```

## Rotina de manutenção

`MaintenanceService` roda pelo comando `php bin/console maintenance:run` ou sozinha durante as requisições,
no máximo a cada 5 minutos. A reserva de execução é atômica (`INSERT ... ON CONFLICT ... WHERE`), então duas
requisições simultâneas nunca rodam a rotina em dobro.

1. OS disponível há mais de 30 minutos: avisa atendentes e administradores uma vez (`escalated_at`).
2. OS com prazo estourado: avisa a equipe e o atendente responsável uma vez (`overdue_notified_at`).
3. Limpeza: notificações lidas com mais de 90 dias, auditoria com mais de 1 ano e travas de login expiradas.

## Testes

| Suíte | O que cobre |
|---|---|
| `tests/Unit` | CNPJ, validação, máquina de estados, prazos, roteador, contêiner, helpers e respostas HTTP. |
| `tests/Integration` | Fluxos completos contra PostgreSQL real: chamado, OS e equipe, anexos, login e bloqueio, manutenção, administração, demonstração e relatórios. |
| `tests/Functional` | Requisições passando pelo Kernel: cabeçalhos de segurança, CSRF, redirecionamentos, perfis, escape de HTML e 404/405. |

Os testes de integração congelam o relógio (`Clock::freeze`) e avançam o tempo com `Clock::travel('+5 hours')`,
para testar prazos e escalonamento sem depender do horário real.
