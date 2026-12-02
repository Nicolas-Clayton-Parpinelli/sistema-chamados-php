# Sistema de Chamados e Ordens de Serviço (PHP)

Sistema web em que empresas abrem chamados de TI e a equipe de suporte acompanha cada atendimento, da triagem até a ordem de serviço concluída.

É a primeira versão do meu TCC do Técnico em Manutenção e Suporte em Informática (ETEC de Araçatuba). Depois, o projeto foi refeito em Flask e PostgreSQL com o nome SupportOS.

## Funcionalidades

- Quatro perfis, cada um com o seu painel: administrador, atendente, técnico e empresa cliente.
- A empresa abre chamados, anexa arquivos e acompanha o andamento.
- O atendente faz a triagem e transforma o chamado em ordem de serviço (OS).
- Uma OS pode ter um ou mais técnicos, que veem as ordens disponíveis, assumem, concluem ou cancelam.
- Comentários no chamado e notificações dentro do sistema.
- Rotina agendada (cron) que encontra chamados atrasados e avisa os responsáveis.
- Cadastro de empresas e usuários, relatórios para o administrador e registro das ações em log.

## Stack

PHP orientado a objetos com PDO, MySQL, HTML, CSS e JavaScript (requisições AJAX).

## Estrutura

```
├── config/        conexão com o banco e constantes
├── classes/       Auth, User, Company, Ticket, WorkOrder, Notification, Upload, Log
├── controllers/   regras de cada tela
├── views/         telas por perfil (dashboard, tickets, work_orders, users, companies, admin)
├── ajax/          ações sem recarregar a página (despachar chamado, técnicos da OS, notificações)
├── api/           endpoint de chamados
├── cron/          verificação de chamados atrasados
├── public/        CSS e JavaScript
├── docs/          planejamento das regras do módulo de OS
├── index.php      ponto de entrada e rotas
└── BD.sql         criação das tabelas e dados de exemplo
```

## Como rodar

1. Instale o XAMPP (Apache e MySQL) e clone este repositório dentro de `htdocs`:
   `git clone https://github.com/Nicolas-Clayton-Parpinelli/sistema-chamados-php.git`
2. No phpMyAdmin, importe `BD.sql`.
3. Em `config/database.php`, deixe `DB_NAME` igual ao nome do banco criado pelo script.
4. Acesse `http://localhost/sistema-chamados-php/`. Se a pasta tiver outro nome, ajuste `BASE_URL` em `config/config.php`.

Login de demonstração: `admin@sistema.com`, senha `password`. Também existem `atendente@sistema.com`, `tecnico1@sistema.com` e `tecnico2@sistema.com`, com a mesma senha.

## Planejamento

O arquivo [`docs/planejamento.md`](docs/planejamento.md) traz o planejamento das regras e dos casos especiais, como OS sem técnico disponível, técnico que sai da OS no meio do atendimento e prazo estourado.

## Meu papel

Desenvolvido com apoio de IA; defini os requisitos e as regras, testei e estudei o código a fundo para apresentar.

## Status

Primeira versão do TCC, de 2025. Não está em produção. A versão final é o SupportOS, feito em Flask.

---

Nicolas Parpinelli · [LinkedIn](https://www.linkedin.com/in/nicolas-clayton-parpinelli)
