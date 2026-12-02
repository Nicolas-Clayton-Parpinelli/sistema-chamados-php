<?php
/** @var App\View\View $view */
/** @var list<array<string, mixed>> $logs */
/** @var App\Support\Paginator $paginator */
/** @var list<string> $actions */
/** @var string $action */
/** @var array<string, mixed> $query */
$view->share('title', 'Auditoria');
$labels = [
    'login.success' => 'Login', 'login.failed' => 'Login recusado', 'login.blocked' => 'Login bloqueado', 'logout' => 'Logout',
    'user.created' => 'Usuário criado', 'user.updated' => 'Usuário alterado', 'user.activated' => 'Usuário reativado',
    'user.deactivated' => 'Usuário desativado', 'user.password_reset' => 'Senha redefinida', 'user.password_changed' => 'Senha alterada',
    'company.created' => 'Empresa criada', 'company.updated' => 'Empresa alterada', 'company.activated' => 'Empresa reativada',
    'company.deactivated' => 'Empresa desativada',
];
$tone = static fn (string $a): string => match (true) {
    str_contains($a, 'failed'), str_contains($a, 'blocked'), str_contains($a, 'deactivated') => 'danger',
    str_starts_with($a, 'login'), $a === 'logout' => 'info',
    default => 'neutral',
};
?>
<div class="page-header">
    <div>
        <h1>Auditoria</h1>
        <p>Registro de acessos e de alterações administrativas, com IP e navegador.</p>
    </div>
</div>

<section class="card">
    <form class="filters" method="get" action="/audit">
        <label class="sr-only" for="action">Tipo de evento</label>
        <select class="input" id="action" name="action">
            <option value="">Todos os eventos</option>
            <?php foreach ($actions as $item): ?>
                <option value="<?= e($item) ?>"<?= $action === $item ? ' selected' : '' ?>><?= e($labels[$item] ?? $item) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>
    <?php if ($logs === []): ?>
        <?= $view->partial('empty', ['iconName' => 'shield', 'title' => 'Nenhum registro', 'text' => 'Os acessos e alterações aparecem aqui.']) ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Quando</th><th scope="col">Evento</th><th scope="col">Usuário</th><th scope="col" class="hide-sm">Detalhes</th><th scope="col" class="hide-sm">IP</th></tr></thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $when = new DateTimeImmutable((string) $log['created_at']); ?>
                        <tr>
                            <td class="nowrap"><?= e(format_datetime($when, 'd/m/Y H:i:s')) ?></td>
                            <td><span class="badge badge--<?= e($tone((string) $log['action'])) ?>"><?= e($labels[(string) $log['action']] ?? $log['action']) ?></span></td>
                            <td><?= isset($log['user_name']) ? e($log['user_name']) : '<span class="muted">—</span>' ?></td>
                            <td class="hide-sm text-sm"><?= e($log['details'] ?? '') ?></td>
                            <td class="hide-sm code"><?= e($log['ip_address'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/audit', 'query' => $query]) ?>
</section>
