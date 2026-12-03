# Planejamento × implementação

O módulo de Ordens de Serviço nasceu de um planejamento escrito na primeira versão do TCC (PHP com MySQL e AJAX).
O texto original está guardado sem alterações em [`historico/planejamento-original.md`](historico/planejamento-original.md).
Esta página mostra, item por item, o que foi **implementado**, o que foi **adaptado** (feito de outro jeito, com o
motivo) e o que foi **descartado**, para que nenhuma regra do plano contradiga o sistema sem uma explicação ao lado.

Legenda: ✅ implementado · 🔁 adaptado · ❌ descartado (ou fora do escopo desta versão)

## Casos especiais (seção 12 do plano)

| Item do plano | Situação | Como está no sistema |
|---|---|---|
| Principal sai: passar a OS para outro técnico e avisar o atendente | ✅ | O apoio mais antigo é promovido a principal e o atendente é avisado. Sem apoio, a OS volta para a fila. |
| OS sem técnico: fica "disponível" até alguém aceitar | ✅ | Todos os técnicos ativos são avisados na criação; a OS espera na aba "Disponíveis". |
| OS sem técnico: alerta ao admin e painel "sem cobertura" | 🔁 | Sem e-mail. Depois de 30 minutos na fila, atendentes e administradores recebem uma notificação, e o painel da equipe lista as OS sem técnico. |
| Todos recusam: escalonar depois de X horas | 🔁 | O escalonamento acontece depois de 30 minutos, contados de quando a OS entrou na fila (recomeça se o último técnico sair). |
| Todos recusam: atribuição forçada pelo admin | ❌ | O aceite é sempre do técnico, que sabe se pode ir. Depois do aceite, o principal ou a equipe de atendimento chamam apoio. |
| Todos recusam: aumentar a prioridade sozinho | ❌ | A prioridade define o prazo combinado com o cliente; mudá-la sozinha esconderia o atraso. Ela muda só por decisão da equipe e fica na linha do tempo. |
| OS atrasada: selo vermelho "Atrasada" | ✅ | Na OS, nas listas e no painel do técnico. |
| OS atrasada: avisar técnico, atendente e admin | 🔁 | Avisa a equipe da OS e o atendente responsável, uma vez. O admin vê a aba "Atrasadas" e os relatórios. |
| OS atrasada: relatório de atrasos | ✅ | Aba "Atrasadas" na lista de OS e taxa "no prazo" por técnico nos relatórios. |
| OS atrasada: concluir só com justificativa | ✅ | Fora do prazo, o relatório de conclusão precisa de no mínimo 20 caracteres. |
| Técnico sai no meio: "Solicitar substituição" | ✅ | Botão "Sair da OS (pedir substituição)", com motivo obrigatório; o atendente é avisado. |
| Técnico sai: atendente adiciona apoio, remove ou cancela e cria outra | ✅ | As três ações existem. Quem sai continua no histórico da equipe com data e motivo. |
| Técnico sai: quem ficou já concluiu | ✅ (regra nova) | A OS não se conclui sozinha, porque a parte de quem saiu pode ter ficado por fazer. O atendente decide: conclui com justificativa ou chama outro técnico. |
| Chamado alterado depois da OS: avisar os técnicos | ✅ | A equipe da OS recebe notificação. A equipe de atendimento pode editar também com a OS em andamento. |
| Chamado alterado: selo "Atualizado" e histórico | 🔁 | Sem selo; a alteração aparece na linha do tempo com autor e horário. |
| Cliente cancela com OS ativa: avisar técnicos, cancelar a OS e guardar o motivo | ✅ | Tudo na mesma transação; o motivo é obrigatório. |
| Cliente cancela: confirmar se o técnico já está no local | 🔁 | O formulário pede confirmação e avisa que os técnicos serão notificados na hora. |

## Relatórios (seção 13)

| Item do plano | Situação | Como está no sistema |
|---|---|---|
| Desempenho por técnico: aceitas, concluídas, tempo médio, taxa no prazo, em andamento | ✅ | Tabela "Desempenho dos técnicos", com saídas registradas. |
| Avaliação do cliente | ❌ | Não existe avaliação nesta versão. |
| Por situação e por prioridade | ✅ | Barras proporcionais (no lugar do gráfico de pizza, que é mais difícil de comparar). |
| Evolução no tempo | ✅ | Gráfico de abertos × resolvidos por dia. |
| Períodos: hoje, semana, mês, ano, customizado | 🔁 | Últimos 7, 30 ou 90 dias. |
| Tempo médio em cada situação, colaboração entre técnicos, horários de pico | ❌ | Fora do escopo desta versão. |
| (extra) Triagem por atendente e empresas com mais chamados | ✅ | Não estava no plano. |

## Automações e integrações (seção 14)

| Item do plano | Situação | Como está no sistema |
|---|---|---|
| Escalonar OS disponível há mais de 30 minutos | ✅ | Rotina de manutenção a cada 5 minutos. |
| Escalonar para o admin depois de 1 hora (alta prioridade) | 🔁 | Os administradores já recebem o aviso dos 30 minutos, em qualquer prioridade. |
| Aviso diário de OS atrasada | 🔁 | Um aviso só, para não virar ruído; a OS continua marcada como atrasada. |
| Técnico sem aceitar OS há dias | ❌ | Os relatórios mostram a participação de cada técnico. |
| (extra) Encerrar chamado resolvido sem resposta | ✅ | Depois de 7 dias; o cliente ainda pode reabrir por 30 dias. |
| Gamificação (pontos e ranking) | ❌ | Fora do escopo. |
| E-mail | ❌ | As notificações ficam no sistema (sino com contador atualizado a cada minuto). Um envio de e-mail exigiria um serviço de terceiros. |
| SMS/WhatsApp | ❌ | Fora do escopo. |

## Testes (seção 15)

| Item do plano | Situação | Como está no sistema |
|---|---|---|
| Criação, aceite, equipe e conclusão de OS | ✅ | Testes automáticos de integração contra PostgreSQL real (`tests/Integration`). |
| Dois técnicos aceitando ao mesmo tempo | ✅ | `ConcurrencyTest` usa duas conexões de verdade: uma segura a OS no meio do aceite, a outra espera, e depois só o primeiro técnico entra. |
| CSRF, SQL injection, XSS, permissões | ✅ | `tests/Functional` e `SecurityTest`. |
| Desempenho (tempos de resposta) | 🔁 | Não há teste de carga; as listagens usam índices próprios e a paginação é feita no banco. |
| Usabilidade e celular | 🔁 | Conferida manualmente e com o axe-core; sem teste automático. |

## Roadmap (seção 16)

| Fase | Situação |
|---|---|
| Fase 1 (OS, aceite, equipe, notificações, conclusão) | ✅ Completa. |
| Fase 2: fotos | 🔁 Anexos no chamado (imagens, PDF, documentos), sem a separação "antes/depois". |
| Fase 2: GPS, cronômetro, checklist, avaliação | ❌ |
| Fases 3 e 4 (IA, app nativo, API pública, custos) | ❌ |

## Estrutura técnica (seções 17 a 22)

| Item do plano | Situação | Como está no sistema |
|---|---|---|
| MySQL, páginas PHP soltas e endpoints AJAX | 🔁 | PostgreSQL (Supabase), front controller com rotas, serviços e repositórios. O único JavaScript de dados é o contador de notificações. |
| Concorrência no aceite | ✅ | `SELECT ... FOR UPDATE` em ordem fixa (chamado → OS) e índice único parcial no banco. Veja [arquitetura](arquitetura.md). |
| Notificações em massa | ✅ | Um único `INSERT` para todos os destinatários, só para usuários ativos. |
| Excesso de logs | ✅ | Retenção: notificações lidas por 90 dias, auditoria por 1 ano. |
| Fuso horário | ✅ | O banco guarda tudo em UTC; as telas mostram no fuso configurado (`APP_TIMEZONE`, padrão `America/Sao_Paulo`). |
| Anexos | ✅ | Tipos e tamanhos limitados, conteúdo conferido pelo tipo real do arquivo e guardado no banco com hash SHA-256. |
| Backup e monitoramento | 🔁 | Verificação de saúde em `/health` e cópia do banco com `pg_dump` (o plano gratuito do Supabase não faz backup automático). Veja "Operação" no README. |
