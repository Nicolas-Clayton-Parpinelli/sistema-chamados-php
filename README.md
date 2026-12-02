# Central de Chamados — Sistema de Chamados e Ordens de Serviço

[![CI](https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php/actions/workflows/ci.yml/badge.svg)](https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php/actions/workflows/ci.yml)
![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777bb4)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-336791)
![PHPStan nível 8](https://img.shields.io/badge/PHPStan-n%C3%ADvel%208-brightgreen)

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

As regras vieram do [planejamento do módulo de OS](docs/planejamento.md) e estão cobertas por testes:

- **Ciclo de vida do chamado** centralizado numa máquina de estados (`TicketStatus`/`WorkOrderStatus`). Toda mudança passa por `transition()`, que recusa saltos inválidos e também quem tenta agir sobre um estado que já mudou.
- **Prazo pela prioridade**: alta em 4 h, média em 24 h, baixa em 72 h.
- **Primeiro a aceitar leva**: toda ação trava o chamado e depois a OS (`SELECT ... FOR UPDATE`, sempre nessa ordem, para não haver deadlock). Se dois técnicos clicarem juntos, só o primeiro entra e o segundo recebe um aviso claro. O banco também garante uma única OS ativa por chamado e um único técnico principal por OS (índices únicos parciais).
- **Continuidade da equipe**: quem sai fica no histórico da OS com o motivo. Se o principal sai, o apoio mais antigo é promovido. Se ninguém sobra, a OS volta a ficar disponível para todos.
- **Conclusão por partes**: a OS só termina quando todos os técnicos concluem. Fora do prazo, a justificativa é obrigatória.
- **Escalonamento**: OS sem técnico há mais de 30 minutos avisa atendentes e administradores. Prazo estourado avisa a equipe da OS e o atendente responsável (uma vez só).
- **Mudanças no meio do caminho**: chamado editado com OS ativa avisa os técnicos; mudança de prioridade antes do aceite recalcula o prazo da OS. Chamado cancelado cancela a OS e avisa quem estava indo atender.
- **Reabertura com prazo**: o cliente reabre um chamado resolvido, ou encerrado há até 30 dias. Depois disso, abre um novo.
- **Integridade no banco**: `CHECK` e gatilhos impedem estados inconsistentes (ex.: chamado em atendimento sem responsável, cancelamento sem motivo, cliente como responsável), mesmo que algum código esqueça uma regra.

## Arquitetura

PHP 8.3 sem framework, para mostrar os fundamentos: roteamento, injeção de dependências,
sessão, CSRF e acesso a dados escritos e testados no próprio projeto.

```mermaid
flowchart LR
    B[Navegador] --> K[Kernel<br/>sessão, CSRF, login, perfil,<br/>cabeçalhos de segurança]
    K --> R[Router]
    R --> C[Controllers<br/>finos]
    C --> S[Serviços<br/>casos de uso + Policy]
    S --> Rep[Repositórios<br/>SQL com prepared statements]
    Rep --> DB[(PostgreSQL)]
    C --> V[Templates PHP<br/>com escape automático]
```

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
- Bloqueio de 15 minutos após 5 erros no mesmo e-mail e IP, 20 erros vindos de um IP ou 50 contra um e-mail (força bruta distribuída). As contas públicas da demonstração não entram no último limite, para ninguém trancá-las para os outros visitantes.
- Entradas absurdas no login (e-mail acima de 254 caracteres, senha acima de 256 bytes) são recusadas antes de qualquer gravação; na auditoria o e-mail aparece mascarado.
- Token CSRF conferido em todo `POST`; cookie de sessão `HttpOnly`, `SameSite=Lax` e `Secure`; id de sessão trocado no login.
- Sessões no PostgreSQL guardadas só pelo hash do id, com expiração por inatividade (2 h) e por tempo total (12 h). Trocar a senha encerra as outras sessões; desativar um usuário ou uma empresa encerra as sessões na hora.
- Autorização em duas camadas: perfil por rota e regras finas na `Policy` (ex.: cliente só vê chamados da própria empresa; quem não pode ver recebe 404).
- Consultas sempre com prepared statements; saída sempre escapada (`e()`).
- Content Security Policy sem `unsafe-inline`, `X-Frame-Options`, HSTS e `nosniff`. Os gráficos são SVG gerados no servidor, sem scripts de terceiros.
- Anexos validados pelo conteúdo (`finfo`) e pela extensão, com nome sanitizado. Imagens e PDF abrem no navegador sob uma CSP própria com `sandbox`; os demais tipos são sempre baixados. Quem não pode ver o chamado recebe 404.
- Auditoria de logins, bloqueios, acessos negados (403), formulários com CSRF inválido e alterações de usuários e empresas.
- IP real lido de `X-Forwarded-For` só com `TRUST_PROXY=true` (atrás de proxy confiável); sem isso, vale o IP da conexão.

## Qualidade

- **Testes**: unitários, de integração contra PostgreSQL real (inclusive concorrência com duas conexões e as restrições do banco) e funcionais passando pelo Kernel HTTP (`composer test`).
- **PHPStan nível 8** em `src` e `tests` (`composer analyse`).
- **PHP-CS-Fixer** com PSR-12 (`composer lint`).
- **CI no GitHub Actions**: estilo, análise estática, testes com cobertura e build da imagem Docker com teste de fumaça.

## Como rodar

### Com Docker (recomendado)

```bash
git clone https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php.git
cd sistema-chamados-php
docker compose up --build
```

Acesse http://localhost:8080 e entre com uma das contas de demonstração.

### Sem Docker

Requisitos: PHP 8.3 com `pdo_pgsql`, Composer e PostgreSQL 15+.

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

O escalonamento, os alertas de atraso e a limpeza rodam sozinhos depois que a resposta é enviada ao navegador (no máximo a cada 5 minutos), sem atrasar ninguém.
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
| `TRUST_PROXY` | `true` atrás do proxy do Render, para ler o IP real e o HTTPS (padrão `false`) |
| `SESSION_LIFETIME` / `SESSION_ABSOLUTE_LIFETIME` | Expiração da sessão por inatividade e tempo máximo desde o login, em segundos |
| `MAX_UPLOAD_BYTES` | Limite por anexo (padrão 5 MB; 1 MB na demonstração) |
| `TICKETS_PER_HOUR` | Chamados que cada usuário pode abrir por hora (padrão 30; 10 na demonstração) |

## Decisões técnicas

- **PostgreSQL**: índices únicos parciais garantem regras no próprio banco, e o `FOR UPDATE` resolve a disputa pelo aceite da OS.
- **Anexos e sessões no banco**: o disco do plano gratuito do Render é apagado a cada deploy, então nada fica só no sistema de arquivos.
- **Relógio injetável (`Clock`)**: é a única fonte de "agora" (inclusive para as sessões). Prazos, atrasos e escalonamento são testados com o tempo congelado, sem esperar horas de verdade.
- **Tarefas depois da resposta**: manutenção e reset da demonstração rodam em `Kernel::terminate()`, depois que a página já foi entregue.
- **Sem framework e sem dependências em produção**: o `vendor` de produção é só o autoload do Composer.

## Histórico

A primeira versão foi o meu TCC do Técnico em Manutenção e Suporte em Informática (ETEC de Araçatuba), em 2025,
feita em PHP com MySQL. Em 2026 o projeto foi reescrito do zero, com arquitetura em camadas, PostgreSQL, testes
automatizados, novo design e deploy na nuvem. O planejamento original das regras está em [docs/planejamento.md](docs/planejamento.md).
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
