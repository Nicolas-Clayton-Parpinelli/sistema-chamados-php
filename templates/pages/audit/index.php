<?php
/** @var App\View\View $view */
/** @var list<array{id: int, action: App\Domain\AuditAction, details: ?string, ip: ?string, user_name: ?string, created_at: string}> $logs */
/** @var App\Support\Paginator $paginator */
/** @var list<App\Domain\AuditAction> $actions */
/** @var App\Domain\AuditAction|null $action */
/** @var array<string, mixed> $query */
$view->share('title', 'Auditoria');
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
                <option value="<?= e($item->value) ?>"<?= $action === $item ? ' selected' : '' ?>><?= e($item->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>
    <?php if ($logs === []): ?>
        <?= $view->partial('empty', ['iconName' => 'shield', 'title' => 'Nenhum registro', 'text' => 'Os acessos e alterações aparecem aqui.']) ?>
    <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela da auditoria">
            <table class="table">
                <thead><tr><th scope="col">Quando</th><th scope="col">Evento</th><th scope="col">Usuário</th><th scope="col" class="hide-sm">Detalhes</th><th scope="col" class="hide-sm">IP</th></tr></thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $when = new DateTimeImmutable((string) $log['created_at']); ?>
                        <tr>
                            <td class="nowrap"><?= e(format_datetime($when, 'd/m/Y H:i:s')) ?></td>
                            <td><span class="badge badge--<?= e($log['action']->tone()) ?>"><?= e($log['action']->label()) ?></span></td>
                            <td><?= isset($log['user_name']) ? e($log['user_name']) : '<span class="muted">—</span>' ?></td>
                            <td class="hide-sm text-sm"><?= e($log['details'] ?? '') ?></td>
                            <td class="hide-sm code"><?= e($log['ip'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/audit', 'query' => $query]) ?>
</section>
