# Arquitetura

## Camadas

| Camada | Onde | Responsabilidade |
|---|---|---|
| Entrada HTTP | `public/index.php`, `src/Http/Kernel.php` | Monta a requisição, inicia a sessão, confere CSRF, login e perfil da rota, converte exceções em respostas (HTML ou JSON) e aplica os cabeçalhos de segurança. Depois da resposta enviada, `terminate()` roda a manutenção e o reset da demonstração. |
| Rotas | `src/Http/Routes.php` | Mapa de URLs para controllers, com o perfil exigido em cada rota. |
| Controllers | `src/Http/Controllers` | Finos: leem a requisição, chamam um serviço e escolhem a resposta. |
| Consultas | `src/Service/TicketQueryService.php` | Leituras das telas (listagem e detalhe do chamado, montado em `TicketDetails`), separadas dos casos de uso que gravam. |
| Serviços | `src/Service` | Casos de uso. Numa transação: travam o chamado e depois a OS, conferem a permissão na `Policy`, mudam o estado por `transition()` e registram evento e notificações. |
| Autorização | `src/Security/Policy.php` | Todas as regras de "quem pode fazer o quê". As telas usam os mesmos métodos para decidir quais botões mostrar. |
| Repositórios | `src/Repository` | SQL com prepared statements. A visibilidade por perfil fica no próprio `WHERE`. |
| Domínio | `src/Domain` | Enums (status, prioridade, categoria, perfil, tipos de evento, notificação e auditoria), `Limits` (tamanhos usados no servidor e no HTML) e objetos de leitura imutáveis. |
| Templates | `templates/` | PHP puro com escape (`e()`) em toda saída. |

Exceções usadas como sinal entre as camadas (todas herdam de `App\Exception\AppException`, que informa o status HTTP):

| Exceção | Resposta HTML | Resposta JSON |
|---|---|---|
| `ValidationException` | Volta ao formulário com os erros por campo e o que foi digitado. | 422 com `errors` |
| `BusinessRuleException` | Volta à página anterior com a mensagem da regra violada. | 422 |
| `AuthorizationException` | 403 (e registro na auditoria) | 403 |
| `NotFoundException` | 404 (também usada quando o usuário não pode ver o registro) | 404 |
| `MethodNotAllowedException` | 405 | 405 |

Violação de índice único no banco (`23505`, duas pessoas fazendo a mesma coisa ao mesmo tempo) vira `BusinessRuleException` com uma mensagem amigável.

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
- `CHECK` de coerência: cancelado tem motivo e data; resolvido e encerrado têm data; chamado em atendimento tem responsável; OS aceita, concluída ou cancelada tem as datas correspondentes; prazo depois da criação.
- Gatilhos `tickets_check_roles` e `work_order_technicians_check_roles`: o responsável do chamado é atendente ou administrador, e membro de OS é técnico.
- Colunas geradas `priority_rank` e `is_finished` para as listagens ordenarem por índice.
- RLS ligado em todas as tabelas, sem acesso para os papéis públicos do Supabase (a aplicação conecta direto no PostgreSQL).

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

As transições permitidas ficam em `App\Domain\TicketStatus::allowedTransitions()` e são impostas por
`TicketRepository::transition()`: o `UPDATE` só acontece se o chamado ainda estiver no estado de origem.

## Ordem das travas

Todo caso de uso que mexe em chamado e OS trava **primeiro o chamado e depois a OS**. Como a ordem é sempre a
mesma, duas ações simultâneas nunca esperam uma pela outra em ordem cruzada (sem deadlock). Mesmo assim,
`Database::transaction()` repete a transação até 3 vezes se o PostgreSQL acusar deadlock ou falha de serialização,
e as conexões têm `lock_timeout` (5 s) e `statement_timeout` (15 s).

## Aceite da OS sem disputa

```mermaid
sequenceDiagram
    participant A as Técnico A
    participant B as Técnico B
    participant DB as PostgreSQL
    A->>DB: BEGIN; trava o chamado e a OS 7 (FOR UPDATE)
    B->>DB: BEGIN; FOR UPDATE no mesmo chamado (espera a trava)
    A->>DB: status = in_progress, A vira principal; COMMIT
    DB-->>B: linha liberada, status = in_progress
    B->>DB: ROLLBACK ("Esta OS já foi aceita por outro técnico")
```

## Rotina de manutenção

`MaintenanceService` roda pelo comando `php bin/console maintenance:run` ou sozinha depois das requisições
(`Kernel::terminate()`), no máximo a cada 5 minutos. A reserva de execução é atômica (`INSERT ... ON CONFLICT ... WHERE`),
e cada alerta é marcado com um `UPDATE` condicional: só quem conseguiu marcar cria o evento e as notificações,
dentro da mesma transação.

1. OS disponível há mais de 30 minutos: avisa atendentes e administradores uma vez (`escalated_at`).
2. OS com prazo estourado: avisa a equipe e o atendente responsável uma vez (`overdue_notified_at`).
3. Limpeza: notificações lidas com mais de 90 dias, auditoria com mais de 1 ano, travas de login e sessões expiradas.

## Testes

| Suíte | O que cobre |
|---|---|
| `tests/Unit` | CNPJ, validação, máquina de estados, prazos, roteador, contêiner, helpers e respostas HTTP. |
| `tests/Integration` | Fluxos completos contra PostgreSQL real: chamado, OS e equipe, anexos, login e bloqueio, sessões, manutenção, administração, demonstração e relatórios. `ConcurrencyTest` abre uma segunda conexão que segura a trava e confere que o banco recusa estados inconsistentes. |
| `tests/Functional` | Requisições passando pelo Kernel: cabeçalhos de segurança, CSRF, auditoria de 403, respostas JSON, redirecionamentos, perfis, escape de HTML e 404/405. |

Os testes de integração usam `Tests\Support\FrozenClock` (relógio parado, injetado no lugar do `SystemClock`)
e avançam o tempo com `travel('+5 hours')`, para testar prazos e escalonamento sem depender do horário real.
