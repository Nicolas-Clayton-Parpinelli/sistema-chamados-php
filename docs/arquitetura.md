# Arquitetura

## Camadas

| Camada | Onde | Responsabilidade |
|---|---|---|
| Entrada HTTP | `public/index.php`, `src/Http/Kernel.php` | Monta a requisição, inicia a sessão (uma sessão vazia, de visitante que só abriu páginas, não é gravada no banco; o destino depois do login vai na URL, em `?next=`), confere CSRF, login e perfil da rota, converte exceções em respostas (HTML ou JSON) e aplica os cabeçalhos de segurança. Depois da resposta enviada, `terminate()` roda a manutenção e o reset da demonstração. |
| Rotas | `src/Http/Routes.php` | Mapa de URLs para controllers, com o perfil exigido em cada rota. |
| Controllers | `src/Http/Controllers` | Finos: leem a requisição, montam os filtros tipados (`TicketFilters`, `WorkOrderFilters`) e escolhem a resposta. **Toda gravação passa por um serviço.** Leituras simples (listas de OS, usuários, empresas, notificações, relatórios e painel) vão direto ao repositório, porque não têm regra além do filtro por perfil, que já fica no `WHERE`. |
| Consultas | `src/Service/TicketQueryService.php`, `src/Service/TicketAccess.php` | Leituras do chamado que juntam várias consultas e escondem o que é interno (listagem em `TicketList`, detalhe em `TicketDetails`). `TicketAccess` é o único lugar que decide se um chamado existe para alguém (404 para quem não pode vê-lo), usado também pelos casos de uso, pelas OS e pelos anexos. Leituras não abrem transação nem travam linhas. |
| Serviços | `src/Service` | Casos de uso que gravam. Numa transação: travam o chamado, depois a OS e por último o usuário afetado (veja [Ordem das travas](#ordem-das-travas)), conferem a permissão na `Policy`, mudam o estado por `transition()` e registram evento e notificações. |
| Autorização | `src/Security/Policy.php` | Todas as regras de "quem pode fazer o quê". Cada ação devolve uma `Decision` (veja abaixo); as telas usam as mesmas decisões para mostrar só os botões possíveis. |
| Repositórios | `src/Repository` | SQL com prepared statements. A visibilidade por perfil fica no próprio `WHERE`. |
| Domínio | `src/Domain` | Enums (situações, prioridade, categoria, perfil, tipos de evento, notificação e auditoria), filtros de listagem, `Limits` (tamanhos e prazos usados no servidor e no HTML) e objetos de leitura imutáveis. |
| Templates | `templates/` | PHP puro com escape (`e()`) em toda saída. |

### Decisões da Policy

`Policy` responde de dois jeitos diferentes, porque "não é seu papel" e "agora não dá" pedem respostas diferentes:

| Decisão | Quando | Resposta |
|---|---|---|
| `Decision::forbid()` | O perfil nunca pode fazer isso (cliente tentando assumir um chamado). | 403, registrado na auditoria. |
| `Decision::invalid('motivo')` | O perfil pode, mas não neste momento (chamado já assumido por outra pessoa, OS já aceita). | Volta à tela com o motivo exato ("Este chamado já está com Marina."). |
| `Decision::allow()` | Pode. | A ação segue. |

### Exceções e respostas

Todas herdam de `App\Exception\AppException`, que informa o status HTTP.

| Situação | Resposta HTML | Resposta JSON |
|---|---|---|
| `ValidationException` | Volta ao formulário com os erros por campo e o que foi digitado. | 422 com `errors` |
| `BusinessRuleException` em POST | Volta à página anterior com a mensagem e o que foi digitado. O formulário de ação que falhou (campo oculto `_form`) reabre sozinho. | 422 |
| `BusinessRuleException` em GET | Página de aviso com status 422 (nunca redireciona para a própria URL). | 422 |
| `AuthorizationException` | 403, com registro na auditoria | 403 |
| `NotFoundException` | 404 (também quando o usuário não pode ver o registro) | 404 |
| `MethodNotAllowedException` | 405 | 405 |
| Formulário sem token CSRF válido | 419 ("Sessão expirada"), com registro na auditoria | 419 |
| Rota protegida sem login | Redireciona para `/login` | 401 |

Erros do PostgreSQL que vêm de duas pessoas agindo ao mesmo tempo, ou de uma regra que só o banco garante, viram
`BusinessRuleException` (422) em `App\Database\ConflictError`: `23505` (índice único, por exemplo uma segunda OS
ativa), `23514` (um gatilho recusou; a frase do gatilho é a mensagem mostrada, e um `CHECK` comum vira um aviso
genérico), `55P03` (a linha ficou travada além do `lock_timeout`) e `40001`/`40P01` (falha de serialização ou deadlock
depois das novas tentativas). O erro original fica no log.

Eventos que qualquer um consegue repetir à vontade (CSRF inválido, acesso negado) entram na auditoria no máximo uma vez
a cada 10 minutos por ação e por pessoa logada; para visitantes anônimos, por ação e rede (IPv4 inteiro ou o /64 do
IPv6). Um robô não enche a tabela, e numa empresa atrás de um mesmo IP o registro de um usuário não esconde o de outro.

## Modelo de dados

```mermaid
erDiagram
    companies ||--o{ users : "tem (clientes)"
    companies ||--o{ tickets : abre
    users ||--o{ tickets : "abre / é responsável"
    tickets ||--o{ work_orders : gera
    work_orders ||--o{ work_order_technicians : "equipe (com histórico)"
    users ||--o{ work_order_technicians : participa
    tickets ||--o{ ticket_comments : conversa
    tickets ||--o{ attachments : anexos
    tickets ||--o{ ticket_events : "linha do tempo"
    work_orders ||--o{ ticket_events : "eventos da OS"
    users ||--o{ notifications : recebe
    users ||--o{ audit_logs : registra
```

Ficam fora do diagrama as tabelas de infraestrutura: `sessions` (sessões no banco, ligadas a `users`),
`login_throttle` (limite de tentativas), `app_meta` (última manutenção e último reset) e `schema_migrations`.

`work_order_technicians` guarda o histórico da equipe: cada entrada de um técnico numa OS é uma linha (com `id` próprio).
Quem sai fica com `status = 'left'`, data e motivo; se a mesma pessoa voltar, ganha uma linha nova.

Garantias no próprio banco (valem mesmo que algum código esqueça uma regra):

- **Unicidade**: no máximo uma OS ativa por chamado (`work_orders_one_active_per_ticket`), um técnico principal
  entre os membros que não saíram (`work_order_one_primary`) e uma participação atual por técnico em cada OS.
- **Valores conhecidos**: `CHECK` em situação, prioridade, categoria, perfil, papel e situação na equipe, tipo de evento e tipo
  de notificação. O teste `SchemaSyncTest` compara essas listas com os enums do PHP.
- **Coerência**: cancelado tem motivo e data; resolvido e encerrado têm data e solução; chamado em atendimento tem
  responsável e chamado aberto não tem; OS em andamento tem pelo menos um técnico na equipe (gatilho conferido no fim
  da transação); motivo de atraso só em parte concluída; OS aceita, concluída ou cancelada tem as datas correspondentes; OS disponível sabe desde quando
  (`available_since`); datas em ordem (criação ≤ aceite ≤ conclusão, entrada ≤ saída); título não vazio; UF válida;
  tamanho e hash dos anexos conferem com o conteúdo.
- **Evento da OS certa**: `ticket_events` referencia `(work_order_id, ticket_id)` juntos, então um evento não pode
  apontar para a OS de outro chamado.
- **Perfis** (gatilhos): o responsável do chamado é atendente ou administrador ativo, quem cria a OS é da equipe de atendimento (`work_orders_check_roles`), um cliente só abre chamado para a própria empresa (`tickets_check_opener`) e membro de OS é técnico ativo.
  A conferência trava a linha do usuário (`FOR SHARE`), para uma troca de perfil não passar no meio.
  `users_check_company_change` impede trocar a empresa de um cliente com chamado em andamento.
  `users_check_responsibilities` impede desativar ou trocar o perfil de quem ainda é responsável por chamado em
  atendimento ou resolvido esperando o cliente, ou tem parte pendente em OS (a aplicação transfere tudo antes; o
  gatilho é a rede de segurança). O teste `SchemaRulesTest` confere cada índice, `CHECK` e gatilho pelo SQLSTATE.
- **Índices** para as telas: colunas geradas `priority_rank`, `is_finished` e `is_active` deixam as listagens ordenarem por índice.
- **Supabase**: RLS ligado em todas as tabelas e funções sem `EXECUTE` para os papéis públicos (`anon`, `authenticated`).
  A aplicação conecta direto no PostgreSQL e não usa a API REST do Supabase.

## Ciclo de vida do chamado

Os nomes dentro do diagrama são os valores de `App\Domain\TicketStatus`. O teste `DocsTest` confere que as setas
são exatamente as de `allowedTransitions()`, então o diagrama não fica desatualizado em silêncio.

```mermaid
stateDiagram-v2
    state "Aberto" as open
    state "Reaberto" as reopened
    state "Em triagem" as assumed
    state "Aguardando técnico" as awaiting_technician
    state "Em atendimento" as in_progress
    state "Resolvido" as resolved
    state "Encerrado" as closed
    state "Cancelado" as cancelled

    [*] --> open
    open --> assumed: atendente assume
    reopened --> assumed: atendente assume
    open --> cancelled: cancela (cliente ou equipe)
    reopened --> cancelled: cancela (cliente ou equipe)
    assumed --> awaiting_technician: cria OS
    assumed --> resolved: resolve sem visita
    assumed --> cancelled: cancela (cliente ou equipe)
    awaiting_technician --> in_progress: técnico aceita
    awaiting_technician --> assumed: OS cancelada antes do aceite
    awaiting_technician --> cancelled: cancela (cliente ou equipe)
    in_progress --> resolved: equipe conclui a OS
    in_progress --> awaiting_technician: último técnico sai
    in_progress --> assumed: OS cancelada
    in_progress --> cancelled: cancela (técnicos avisados na hora)
    resolved --> closed: cliente confirma, equipe encerra ou 7 dias sem resposta
    resolved --> reopened: cliente reabre
    closed --> reopened: cliente reabre (até 30 dias)
```

As transições são impostas por `TicketRepository::transition()`: o `UPDATE` só acontece se o chamado ainda estiver
no estado de origem (compare-and-set), então duas ações simultâneas não conseguem aplicar a mesma mudança.
A transferência de responsável não muda a situação; fica registrada como evento `ticket.transferred`.

## Ciclo de vida da OS

```mermaid
stateDiagram-v2
    state "Disponível" as available
    state "Em andamento" as in_progress
    state "Concluída" as completed
    state "Cancelada" as cancelled

    [*] --> available: atendente ou administrador cria (prazo pela prioridade)
    available --> in_progress: primeiro técnico aceita
    available --> cancelled: equipe cancela
    in_progress --> completed: todos concluem (ou a equipe conclui)
    in_progress --> available: último técnico sai ou é removido
    in_progress --> cancelled: equipe cancela
```

Dentro de "Em andamento", a equipe muda sem mudar a situação da OS:

- O principal (ou a equipe de atendimento) chama apoio, até 5 técnicos.
- Se o principal sai, o apoio mais antigo é promovido.
- Quando todos os que ficaram concluíram a própria parte, a OS se conclui sozinha e o chamado fica resolvido com os relatórios como solução.
- Se alguém **saiu sem concluir** e todos os que ficaram já concluíram, a OS **não** se conclui sozinha, porque a parte de
  quem saiu pode ter ficado por fazer. Ela fica "aguardando decisão" e o atendente é avisado: ele conclui com uma
  justificativa ou chama outro técnico.

## Ordem das travas

Todo caso de uso trava na mesma ordem: **chamado → OS → usuário**. O chamado vem sempre primeiro
(`TicketAccess::lockVisible`), a OS depois (`WorkOrderService::inLockedWorkOrder`), e a linha de um usuário por último:
os gatilhos de perfil a travam com `FOR SHARE`, e `UserService` trava o usuário (`FOR UPDATE`) só depois de transferir
os chamados e tirar a pessoa das OS. A conferência do último administrador usa uma trava consultiva própria
(`users.active-admins`), que não entra na fila das linhas. Como a ordem é sempre a mesma, duas ações simultâneas nunca
esperam uma pela outra em ordem cruzada (sem deadlock). Mesmo assim,
`Database::transaction()` faz até 3 tentativas (a original e mais 2) se o PostgreSQL acusar deadlock ou falha de
serialização, e as conexões da aplicação têm `lock_timeout` de 5 s e `statement_timeout` de 15 s.

O limite de chamados por hora usa uma trava consultiva por usuário (`pg_advisory_xact_lock`) dentro da transação de
abertura: dois envios simultâneos não passam juntos pelo limite.

## Aceite da OS sem disputa

```mermaid
sequenceDiagram
    participant A as Técnico A
    participant B as Técnico B
    participant DB as PostgreSQL
    A->>DB: BEGIN; trava o chamado e a OS 7 (FOR UPDATE)
    B->>DB: BEGIN; FOR UPDATE no mesmo chamado (espera a trava)
    A->>DB: status = in_progress, A vira principal; COMMIT
    DB-->>B: linha liberada; relê a OS já com A na equipe
    B->>DB: ROLLBACK (a Policy responde "Esta OS já foi aceita por outro técnico.")
```

## Rotina de manutenção

`MaintenanceService` roda pelo comando `php bin/console maintenance:run` ou depois das requisições
(`Kernel::terminate()`), no máximo a cada 5 minutos. A conferência "já está na hora?" é só uma leitura; quando está,
a reserva é atômica (`INSERT ... ON CONFLICT ... WHERE`) e só uma requisição ganha. Cada alerta é marcado com um
`UPDATE` condicional: só quem conseguiu marcar cria o evento e as notificações, na mesma transação.

1. OS disponível há mais de 30 minutos, contados de quando ela **entrou na fila** (`available_since`, que recomeça
   quando o último técnico sai): avisa atendentes e administradores uma vez por entrada na fila.
2. OS com prazo estourado: avisa a equipe e o atendente responsável uma vez.
3. Chamado resolvido sem resposta do cliente por 7 dias: encerrado automaticamente, com aviso ao cliente (que ainda pode reabrir por 30 dias).
4. Limpeza: notificações lidas com mais de 90 dias (e qualquer notificação com mais de 1 ano), auditoria com mais de 1 ano,
   travas de login e sessões expiradas. Em lotes de 5 mil linhas por rodada: depois de um período parado, a limpeza
   se espalha pelas próximas rodadas em vez de virar um DELETE enorme.

A página é enviada inteira antes dessas tarefas: o PHP comprime a resposta e manda o tamanho exato
(`Content-Length`), então o navegador termina de carregar sem esperar a manutenção, mesmo no Apache com mod_php
(que não tem `fastcgi_finish_request()`).

## Migrations

`bin/console migrate` (chamado pelo `entrypoint` do container a cada inicialização) aplica os arquivos de
`database/migrations` em ordem, cada um na sua transação. Uma trava consultiva faz a segunda instância esperar a
primeira; uma migration já aplicada que for editada, ou uma nova com número menor que a última aplicada, interrompe a
inicialização com uma mensagem clara. Nenhuma migration é editada depois de publicada: correções viram um arquivo novo.

Cada arquivo espera no máximo 3 s por uma trava de tabela e tenta de novo até 5 vezes: um `ALTER TABLE` parado na fila
da trava seguraria todas as consultas que chegam depois dele, então é melhor desistir rápido e voltar.

O `migrate` sai com **75** quando o banco ainda não aceita conexões (SQLSTATE da classe 08, servidor iniciando,
conexões esgotadas) e com **1** em qualquer outro erro. O `entrypoint` só tenta de novo no 75; senha errada,
migration alterada ou configuração inválida param o container na primeira tentativa.

Regra para migrations novas (**expandir antes de contrair**): durante o deploy, a instância nova aplica a migration
enquanto a antiga ainda atende. Cada migration precisa funcionar com o código anterior: só cria tabelas, colunas,
índices e regras que ele também respeita. Remover ou renomear vai numa migration seguinte, quando nenhum código em
produção usa mais aquilo. A 006, a 007 e a 008 seguem a regra; a 005, de antes dela, não (muda a chave da equipe da OS).
Fica para uma migration de contração o `CHECK` "reaberto não tem responsável": a versão anterior do código ainda
mantinha o responsável ao reabrir.

## Testes

| Suíte | O que cobre |
|---|---|
| `tests/Unit` | CNPJ, validação, máquina de estados, prazos, roteador, contêiner, helpers, compressão da resposta e IP do cliente atrás de proxy. |
| `tests/Integration` | Fluxos completos contra PostgreSQL real: chamado, OS e equipe, transferência e liberação de responsabilidades, anexos, login e bloqueio, sessões, manutenção, administração, demonstração, relatórios, migrations e a sincronia entre enums e `CHECK`s. `ConcurrencyTest` abre uma segunda conexão que segura a trava (inclusive no meio do aceite de uma OS disputada por dois técnicos). `PolicyTest` cobre a matriz perfil × situação × ação. `SchemaRulesTest` confere cada regra do banco pelo SQLSTATE. `MigrationUpgradeTest` cria um banco com as migrations antigas e dados no formato de antes e aplica as novas. |
| `tests/Functional` | Requisições passando pelo Kernel: cabeçalhos de segurança, CSRF, auditoria de 403, 403 × 422, respostas JSON, redirecionamentos, formulários que voltam preenchidos, perfis, escape de HTML e 404/405. `ActionsTest` passa por cada ação de formulário até o efeito no banco; `ConsoleTest` roda o `bin/console` de verdade (códigos de saída e travas). |

Os testes de integração usam `Tests\Support\FrozenClock` (relógio parado, injetado no lugar do `SystemClock`)
e avançam o tempo com `travel('+5 hours')`, para testar prazos, escalonamento e encerramento automático sem depender do horário real.
