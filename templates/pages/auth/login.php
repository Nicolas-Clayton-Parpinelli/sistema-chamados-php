<?php
/** @var string $next caminho para voltar depois do login */
/** @var App\View\View $view */
/** @var list<array{role: string, email: string, hint: string}> $demoAccounts */
/** @var string|null $demoPassword */
$view->share('title', 'Entrar');
?>
<div class="auth">
    <section class="auth__aside" aria-label="Sobre o sistema">
        <a class="brand" href="/login"><span class="brand__mark"><?= icon('logo') ?></span><span><?= e($view->appName) ?></span></a>
        <div class="auth__pitch">
            <p class="auth__headline">Do chamado aberto à ordem de serviço concluída, tudo num só lugar.</p>
            <p>Empresas abrem chamados de TI, a equipe faz a triagem, os técnicos aceitam as ordens de serviço e todo mundo acompanha o andamento em tempo real.</p>
            <ul class="auth__features">
                <li><?= icon('zap') ?> Triagem e ordens de serviço com prazo por prioridade</li>
                <li><?= icon('users') ?> Equipe técnica com principal e apoio na mesma OS</li>
                <li><?= icon('bell') ?> Alertas de OS parada e de prazo estourado</li>
                <li><?= icon('chart') ?> Relatórios de SLA e desempenho da equipe</li>
            </ul>
        </div>
        <p class="auth__foot">Projeto de portfólio · PHP 8.3 · PostgreSQL</p>
    </section>

    <main class="auth__main" id="conteudo">
        <div class="auth__card">
            <h1>Entrar</h1>
            <p>Acesse com o e-mail e a senha cadastrados.</p>

            <div class="mt-2"><?= $view->partial('flash') ?></div>

            <form class="form" method="post" action="/login" data-login-form>
                <?= $view->csrfField() ?>
                <?php if ($next !== '/'): ?><input type="hidden" name="next" value="<?= e($next) ?>"><?php endif; ?>
                <div class="field">
                    <label for="email">E-mail</label>
                    <input class="input" id="email" name="email" type="email" autocomplete="username" required value="<?= e($view->old('email')) ?>" autofocus>
                </div>
                <div class="field">
                    <label for="password">Senha</label>
                    <input class="input" id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <button class="btn btn--primary btn--block" type="submit">Entrar <?= icon('arrow-right') ?></button>
            </form>

            <?php if ($demoAccounts !== []): ?>
                <section class="demo-accounts" aria-labelledby="demo-title">
                    <h2 id="demo-title">Experimente com uma conta de demonstração</h2>
                    <div class="demo-accounts__grid">
                        <?php foreach ($demoAccounts as $account): ?>
                            <button class="demo-account" type="button" data-demo-email="<?= e($account['email']) ?>" data-demo-password="<?= e((string) $demoPassword) ?>">
                                <strong><?= e($account['role']) ?></strong>
                                <span><?= e($account['hint']) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <p>Ou digite um dos e-mails (<?= e($demoAccounts[0]['email']) ?>, …) com a senha <code><?= e((string) $demoPassword) ?></code>.</p>
                </section>
            <?php endif; ?>
        </div>
    </main>
</div>
