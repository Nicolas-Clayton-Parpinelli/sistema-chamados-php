# Central de Chamados — Sistema de Chamados e Ordens de Serviço

[![CI](https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php/actions/workflows/ci.yml/badge.svg)](https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php/actions/workflows/ci.yml)
![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777bb4)
![PostgreSQL 17](https://img.shields.io/badge/PostgreSQL-17-336791)
[![Licença MIT](https://img.shields.io/badge/licen%C3%A7a-MIT-green)](LICENSE)

Sistema web em que empresas abrem chamados de TI e a equipe de suporte acompanha cada atendimento:
triagem, ordem de serviço (OS) com prazo pela prioridade, equipe técnica com principal e apoio,
alertas de atraso e relatórios de cumprimento de prazo (SLA).

**Demonstração:** https://sistema-chamados-php.onrender.com
(no plano gratuito do Render, o primeiro acesso depois de um tempo parado leva cerca de 50 segundos).

| Perfil | E-mail | Senha |
|---|---|---|
| Administrador | `admin@demo.example` | `Demo@2026` |
| Atendente | `atendente@demo.example` | `Demo@2026` |
| Técnico | `tecnico@demo.example` | `Demo@2026` |
| Cliente | `cliente@demo.example` | `Demo@2026` |

A tela de login tem botões que entram direto com cada perfil. Os dados da demonstração voltam ao estado inicial uma vez por dia.

![Painel do atendimento](docs/img/painel-atendimento.png)

## Funcionalidades

**Cliente (empresa atendida)**
- Abre chamados com categoria, prioridade, local e anexos (imagens, PDF, logs).
- Acompanha a linha do tempo, conversa com o suporte e é avisado a cada etapa.
- Confirma a solução para encerrar ou reabre explicando o que ainda não funciona.

**Atendente**
- Fila de triagem: assume o chamado, resolve remotamente ou cria a ordem de serviço.
- Chamados de telefone: abre o chamado em nome da empresa.
- Notas internas que o cliente não vê.

**Técnico**
- Lista de OS disponíveis: o primeiro a aceitar vira o técnico principal.
- Chama técnicos de apoio, registra o que fez e conclui a sua parte.
- Pode sair da OS no meio do atendimento informando o motivo.

**Administrador**
- Cadastro de empresas (com validação de CNPJ) e de usuários dos quatro perfis.
- Relatórios: abertos × resolvidos por dia, SLA, tempo de primeira resposta, desempenho de técnicos e atendentes.
- Auditoria de acessos e de alterações administrativas.

## Regras de negócio

As regras partiram do planejamento original do TCC (o que foi implementado, adaptado ou descartado está em
[docs/planejamento.md](docs/planejamento.md)) e estão cobertas por testes:

- **Ciclo de vida do chamado** centralizado numa máquina de estados (`TicketStatus`/`WorkOrderStatus`). Toda mudança passa por `transition()`, que recusa saltos inválidos e também quem tenta agir sobre um estado que já mudou.
- **Prazo pela prioridade**: alta em 4 h, média em 24 h, baixa em 72 h.
- **Primeiro a aceitar leva**: toda ação trava o chamado, depois a OS e por último o usuário afetado (`SELECT ... FOR UPDATE`, sempre nessa ordem, para não haver deadlock). Se dois técnicos clicarem juntos, só o primeiro entra e o segundo recebe "Esta OS já foi aceita por outro técnico". O banco também garante uma única OS ativa por chamado e um único técnico principal por OS (índices únicos parciais); se uma dessas regras recusar algo no meio de uma disputa, a tela mostra o motivo (422), não um erro interno.
- **Continuidade da equipe**: quem sai fica no histórico da OS com o motivo. Se o principal sai, o apoio mais antigo é promovido. Se ninguém sobra, a OS volta a ficar disponível para todos.
- **Conclusão por partes**: a OS só termina quando todos os técnicos concluem. Fora do prazo, o motivo do atraso é obrigatório e fica num campo próprio (os relatórios listam por que as OS atrasaram). Se alguém saiu sem concluir, a OS não fecha sozinha: o atendente decide (conclui com justificativa ou chama outro técnico).
- **Escalonamento**: OS na fila há mais de 30 minutos (contados de quando entrou na fila, o que recomeça se o último técnico sair) avisa atendentes e administradores. Prazo estourado avisa a equipe da OS e o atendente responsável (uma vez só).
- **Ninguém fica órfão**: o chamado pode ser transferido entre atendentes. Ao desativar alguém ou trocar o perfil, os chamados dele passam para quem fez a mudança e ele sai das OS em andamento; um gatilho no banco impede o contrário.
- **Encerramento automático**: chamado resolvido sem resposta do cliente por 7 dias é encerrado, e o cliente é avisado (ainda pode reabrir). Se o cliente responder pela conversa, a equipe é avisada e os 7 dias recomeçam a partir da mensagem.
- **Mudanças no meio do caminho**: a equipe pode editar o chamado também durante o atendimento, e os técnicos da OS são avisados; mudança de prioridade antes do aceite recalcula o prazo da OS. Chamado cancelado cancela a OS e avisa quem estava indo atender.
- **Reabertura com prazo**: o cliente reabre um chamado resolvido, ou encerrado há até 30 dias. Depois disso, abre um novo. O reaberto volta para a fila de triagem sem responsável.
- **Integridade no banco**: `CHECK` e gatilhos impedem estados inconsistentes (ex.: chamado em atendimento sem responsável, chamado aberto com responsável, OS em andamento sem ninguém na equipe, cancelamento sem motivo, cliente como responsável, cliente com chamado em andamento trocando de empresa), mesmo que algum código esqueça uma regra.

## Arquitetura

PHP 8.3 sem framework, para mostrar os fundamentos: roteamento, injeção de dependências,
sessão, CSRF e acesso a dados escritos e testados no próprio projeto.

```mermaid
flowchart LR
    B[Navegador] --> K[Kernel<br/>sessão, CSRF, login, perfil,<br/>cabeçalhos de segurança]
    K --> R[Router]
    R --> C[Controllers<br/>finos]
    C -->|toda gravação| S[Serviços<br/>casos de uso + Policy]
    C -.->|leituras simples| Rep
    S --> Rep[Repositórios<br/>SQL com prepared statements]
    Rep --> DB[(PostgreSQL)]
    C --> V[Templates PHP<br/>com escape automático]
```

Toda gravação passa por um serviço, que confere a `Policy`, trava as linhas na ordem combinada e
grava numa transação. Leituras simples (listas de usuários, empresas, OS e relatórios) vão direto ao
repositório; a tela do chamado, que junta várias consultas e esconde o que é interno, passa pelo
`TicketQueryService`. A visibilidade de um chamado é decidida num lugar só (`TicketAccess`).

```
├── bin/console          migrations, dados de demonstração, rotina de manutenção
├── database/migrations  esquema do banco (SQL versionado)
├── docker/              Apache, PHP e script de inicialização do container
├── public/              front controller, CSS, JavaScript e ícones
├── src/
│   ├── Domain/          enums (status, eventos, notificações), limites e modelos de leitura
│   ├── Exception/       exceções da aplicação, cada uma com o seu status HTTP
│   ├── Http/            Kernel, Router, Request/Response e controllers
│   ├── Repository/      consultas SQL
│   ├── Security/        Auth, CSRF, Policy (autorização), sessão no banco, limite de login
│   ├── Service/         casos de uso (escrita) e consultas das telas (leitura)
│   ├── Support/         Clock, Config, Validator, paginação
│   └── View/            renderização de templates
├── templates/           telas (layouts, páginas e componentes)
└── tests/               unitários, integração (PostgreSQL real) e funcionais (HTTP)
```

Mais detalhes, com o modelo de dados e os diagramas de estado, em [docs/arquitetura.md](docs/arquitetura.md).

## Segurança

- Senhas com `password_hash` (bcrypt) e rehash automático; mesma mensagem para e-mail inexistente e senha errada.
- Bloqueio de 15 minutos após 5 erros no mesmo e-mail e IP, 20 erros vindos de um IP ou 50 contra um e-mail (força bruta distribuída). O IPv6 conta pela faixa /64. As contas públicas da demonstração não entram no último limite, para ninguém trancá-las para os outros visitantes. Como esse último bloqueio também tranca o dono da conta, a lista de usuários mostra quem está com o login bloqueado e o administrador pode liberar na hora (fica na auditoria).
- Entradas absurdas no login (e-mail acima de 254 caracteres, senha acima de 256 bytes) são recusadas antes de qualquer gravação; na auditoria o e-mail aparece mascarado.
- Token CSRF conferido em todo `POST`; cookie de sessão `HttpOnly` e `SameSite=Lax`, e em HTTPS também `Secure` com o prefixo `__Host-`; id de sessão trocado no login. Visitantes anônimos não criam sessão no banco até precisarem dela (login).
- Trocar a senha exige a senha atual, com o mesmo limite de tentativas do login (quem pegar uma sessão aberta não testa senhas à vontade).
- Sessões no PostgreSQL guardadas só pelo hash do id, com expiração por inatividade (2 h) e por tempo total (12 h). Trocar a senha encerra as outras sessões; desativar um usuário ou uma empresa encerra as sessões na hora.
- Autorização em duas camadas: perfil por rota e regras finas na `Policy` (ex.: cliente só vê chamados da própria empresa; quem não pode ver recebe 404). Ação proibida para o perfil dá 403 auditado; ação possível mas fora de hora volta com o motivo.
- Consultas sempre com prepared statements; saída sempre escapada (`e()`).
- Content Security Policy sem `unsafe-inline`, `X-Frame-Options`, HSTS e `nosniff`. Os gráficos são SVG gerados no servidor, sem scripts de terceiros.
- Anexos validados pelo conteúdo (`finfo`) e pela extensão, com nome sanitizado. Imagens e PDF abrem no navegador sob uma CSP própria com `sandbox`; os demais tipos são sempre baixados. Quem não pode ver o chamado recebe 404.
- Auditoria de logins, bloqueios, acessos negados (403), formulários com CSRF inválido e alterações de usuários e empresas. Eventos que alguém consegue repetir à vontade entram no máximo uma vez a cada 10 minutos por pessoa logada; para visitantes anônimos, por rede (o IPv4, ou o /64 do IPv6). Assim, numa empresa atrás de um mesmo IP, o registro de um usuário não esconde o de outro.
- IP real lido dos cabeçalhos de encaminhamento só com `TRUST_PROXY=true` e só quando a conexão vem de um proxy da lista `TRUSTED_PROXIES`; vale o último endereço que não é de proxy, então um `X-Forwarded-For` inventado pelo cliente não troca o IP. No Render, `CLIENT_IP_HEADER=CF-Connecting-IP` é obrigatório (sem ele, o IP registrado seria o da Cloudflare).

## Qualidade

- **Testes**: mais de 300, com cobertura de linhas acima de 85% conferida no CI (o relatório fica salvo em cada execução):
  - unitários;
  - de integração contra PostgreSQL real: a disputa pelo aceite com duas conexões, a matriz da `Policy` (perfil × situação × ação, separando 403 de 422), cada índice, `CHECK` e gatilho do banco pelo SQLSTATE, e a atualização de um banco antigo com dados até a migration mais nova;
  - funcionais passando pelo Kernel HTTP, um para cada ação de formulário (`composer test`).

  Dois testes impedem que a documentação e o banco fiquem para trás: os diagramas de estado de `docs/arquitetura.md` são comparados com as máquinas de estado do código, e as listas de valores aceitos pelo banco com os enums.
- **PHPStan nível 8** em `src`, `tests` e `templates` (`composer analyse`).
- **PHP-CS-Fixer** com PSR-12 (`composer lint`).
- **CI no GitHub Actions**: validação do `composer.json` e auditoria de dependências, estilo, análise estática, testes em ordem aleatória com cobertura mínima e build da imagem Docker com teste de fumaça (espera o `HEALTHCHECK` da imagem ficar saudável). As actions ficam fixadas por SHA e o Dependabot propõe as atualizações. O `render.yaml` declara que o Render só publica o `main` depois que o CI passa (ver [Deploy](#deploy)).
- **Acessibilidade**: navegação por teclado (o menu do celular funciona como diálogo: o resto da página fica inerte), contorno de foco visível e em alto contraste, contraste AA nos dois temas, alvos de toque de 44 px, dica e erro de cada campo anunciados juntos, foco no primeiro campo com erro, gráfico com tabela dos números e conferência com o axe-core.

## Como rodar

### Com Docker (recomendado)

```bash
git clone https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php.git
cd sistema-chamados-php
docker compose up --build
```

Acesse http://localhost:8080 e entre com uma das contas de demonstração.

### Sem Docker

Requisitos: PHP 8.3 com `pdo_pgsql`, Composer e PostgreSQL 17 (a mesma versão do Supabase e do CI).

```bash
composer install
cp .env.example .env              # ajuste a DATABASE_URL
php bin/console migrate
php bin/console demo:seed         # dados de exemplo (opcional)
php -S localhost:8080 -t public public/index.php
```

### Testes

```bash
createdb chamados_test
TEST_DATABASE_URL=postgres://usuario:senha@127.0.0.1:5432/chamados_test composer test
```

### Rotina de manutenção

O escalonamento, os alertas de atraso, o encerramento automático e a limpeza rodam sozinhos depois de uma requisição (no máximo a cada 5 minutos).
A página já foi enviada inteira antes disso: o PHP comprime a resposta e manda o tamanho exato, então o navegador não espera a rotina.
Em servidor próprio, também dá para agendar no cron:

```
*/5 * * * * php /caminho/bin/console maintenance:run
```

## Deploy

A demonstração roda no **Render** (container Docker) com banco **PostgreSQL no Supabase**.
Ao subir, o container aplica as migrations e, no modo demonstração, recria os dados de exemplo se tiverem mais de 24 horas.

| Variável | Para que serve |
|---|---|
| `DATABASE_URL` | Conexão com o PostgreSQL (`postgres://usuario:senha@host:5432/banco?sslmode=require`) |
| `APP_ENV` | `production` desliga as mensagens de erro detalhadas |
| `DEMO_MODE` | `true` mostra as contas de exemplo e reinicia os dados diariamente |
| `APP_DEBUG` | `true` mostra o erro detalhado; ignorado quando `APP_ENV=production` |
| `APP_NAME` / `APP_TIMEZONE` | Nome exibido e fuso das telas (padrão `America/Sao_Paulo`; o banco guarda em UTC) |
| `TRUST_PROXY` | `true` atrás do proxy do Render, para ler o IP real e o HTTPS (padrão `false`) |
| `TRUSTED_PROXIES` | Faixas dos proxies confiáveis (padrão: redes privadas) |
| `CLIENT_IP_HEADER` | Cabeçalho que a borda sempre reescreve com o IP do cliente. **No Render: `CF-Connecting-IP`** |
| `SESSION_LIFETIME` / `SESSION_ABSOLUTE_LIFETIME` | Expiração da sessão por inatividade e tempo máximo desde o login, em segundos |
| `MAX_UPLOAD_BYTES` | Limite por anexo (padrão 5 MB; 1 MB na demonstração) |
| `TICKETS_PER_HOUR` | Chamados que cada usuário pode abrir por hora (padrão 30; 10 na demonstração) |

A configuração do serviço está descrita em [`render.yaml`](render.yaml): imagem Docker, verificação de saúde em
`/health`, publicação só depois que o CI passa e as variáveis acima. O serviço foi criado pelo painel, então essas
opções precisam estar iguais lá (Settings → Build & Deploy → Auto-Deploy "After CI Checks Pass" e Health Check Path
`/health`), ou o serviço pode ser recriado pelo Blueprint.

**Migrations sem janela de quebra.** Durante o deploy, a versão nova aplica as migrations enquanto a antiga ainda
atende por alguns segundos. Por isso cada migration é compatível com o código anterior (expandir antes de contrair):
ela só cria tabelas, colunas, índices e regras que o código antigo também respeita. Remover ou renomear algo fica para
uma migration seguinte, depois que nenhum código em produção usa mais aquilo.

### Produção sem demonstração

Com `DEMO_MODE=false` o banco começa vazio. Crie o primeiro administrador (a senha é pedida no terminal, sem eco)
e entre com ele para cadastrar empresas e usuários:

```bash
php bin/console migrate
php bin/console admin:create "Maria Silva" maria@empresa.com.br
```

No Render, o comando roda pelo Shell do serviço. `demo:seed` (apaga tudo e recria os dados de exemplo) só roda com
`DEMO_MODE=true`, ou com `--force` fora de produção.

## Operação

- **Saúde**: `GET /health` responde `200` com o banco acessível e `503` sem ele; é o que o Render usa para decidir se a versão nova pode entrar no ar.
- **Logs**: cada requisição sai no log do Render com os cabeçalhos de IP recebidos (`X-Forwarded-For` e `CF-Connecting-IP`, como chegaram; o IP que a aplicação usa, calculado com `TRUSTED_PROXIES`, é o da auditoria), o tempo total no servidor e o `X-Request-Id`. Esse tempo (`%D` do Apache) inclui as tarefas de fundo que rodam depois do envio da página (`Kernel::terminate()`); o navegador já recebeu a resposta antes. Num erro interno, o mesmo código aparece na tela para o usuário e na linha do erro no log.
- **Backup**: o plano gratuito do Supabase não faz backup automático. Para guardar uma cópia, use o `pg_dump` **17 ou mais novo** (o servidor é 17) com a mesma URL do session pooler usada no Render: `pg_dump "$DATABASE_URL" -Fc -f chamados.dump`. Para conferir, restaure num PostgreSQL 17 local com `pg_restore --no-owner -d chamados_copia chamados.dump`.
- **Voltar uma versão**: no Render, "Rollback" volta o código, mas não desfaz migrations (elas só avançam). Com a regra de expandir antes de contrair, o código anterior continua funcionando com o banco novo. A exceção é a 005, de antes dessa regra: ela muda a chave da equipe da OS, e o código anterior a ela não funciona com o banco novo. Antes de publicar uma migration, faça o `pg_dump`.
- **Supabase pausado**: projetos gratuitos sem uso por uma semana são pausados. O container novo não sobe: o `migrate` tenta por cerca de 1 minuto (só quando o erro é de conexão, saída 75) e encerra com "Banco indisponível". Se o container já estava no ar, o `/health` passa a responder `503`. O projeto volta pelo painel do Supabase ("Restore project"); senha errada, migration alterada ou configuração inválida param na primeira tentativa, com a mensagem certa no log.

## Decisões técnicas

- **PostgreSQL**: índices únicos parciais garantem regras no próprio banco, e o `FOR UPDATE` resolve a disputa pelo aceite da OS.
- **Anexos e sessões no banco**: o disco do plano gratuito do Render é apagado a cada deploy, então nada fica só no sistema de arquivos.
- **Relógio injetável (`Clock`)**: é a única fonte de "agora" (inclusive para as sessões). Prazos, atrasos e escalonamento são testados com o tempo congelado, sem esperar horas de verdade.
- **Tarefas depois da resposta**: manutenção e reset da demonstração rodam em `Kernel::terminate()`, depois que a página foi enviada inteira (com tamanho exato), sem precisar de fila ou cron no plano gratuito.
- **Sem framework e sem dependências em produção**: o `vendor` de produção é só o autoload do Composer.

## Licença

Código aberto sob a [licença MIT](LICENSE).

## Histórico

A primeira versão foi o meu TCC do Técnico em Manutenção e Suporte em Informática (ETEC de Araçatuba), em 2025,
feita em PHP com MySQL. Em 2026 o projeto foi reescrito do zero, com arquitetura em camadas, PostgreSQL, testes
automatizados, novo design e deploy na nuvem. O que veio do planejamento original e o que mudou está em [docs/planejamento.md](docs/planejamento.md).
A evolução do mesmo tema em Python é o SupportOS (Flask).

Desenvolvido com apoio de IA; defini os requisitos e as regras, testei e estudei o código a fundo.

## Telas

| | |
|---|---|
| ![Login](docs/img/login.png) | ![Chamado com OS](docs/img/chamado-com-os.png) |
| ![Relatórios](docs/img/relatorios.png) | ![OS disponíveis para o técnico](docs/img/os-disponiveis-tecnico.png) |
| ![Painel do cliente](docs/img/painel-cliente.png) | ![Modo escuro](docs/img/painel-modo-escuro.png) |

<img src="docs/img/celular-chamado.png" alt="Chamado no celular" width="260">

---

Nicolas Parpinelli · [LinkedIn](https://www.linkedin.com/in/nicolas-clayton-parpinelli)
