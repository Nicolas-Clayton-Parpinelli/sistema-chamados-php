<?php
/** @var App\View\View $view */
/** @var int $days */
/** @var array<int, string> $periods */
/** @var array{created: int, resolved: int, active: int, avg_resolution_hours: ?float, avg_first_response_minutes: ?float, sla_rate: ?float, overdue: int, reopened: int} $summary */
/** @var array<string, int> $byStatus */
/** @var array<string, int> $byPriority */
/** @var array<string, int> $byCategory */
/** @var list<array{day: string, created: int, resolved: int}> $daily */
/** @var list<array{id: int, name: string, assignments: int, completed: int, active: int, left: int, avg_hours: ?float, on_time_rate: ?float}> $technicians */
/** @var list<array{id: int, name: string, assumed: int, avg_response_minutes: ?float}> $attendants */
/** @var list<array{id: int, name: string, total: int, active: int}> $companies */
/** @var list<array{work_order_id: int, ticket_id: int, technician: string, reason: string, completed_at: string}> $delays */
use App\Domain\Category;
use App\Domain\Priority;
use App\Domain\TicketStatus;

$view->share('title', 'Relatórios');
$toItems = static function (array $counts, callable $label, callable $tone): array {
    $items = [];
    foreach ($counts as $key => $value) {
        $items[] = ['label' => $label((string) $key), 'value' => $value, 'tone' => $tone((string) $key)];
    }

    return $items;
};
?>
<div class="page-header">
    <div>
        <h1>Relatórios</h1>
        <p>Volume de chamados, cumprimento de prazo e desempenho da equipe.</p>
    </div>
    <form class="page-header__actions" method="get" action="/reports">
        <label class="sr-only" for="days">Período</label>
        <select class="input input--auto" id="days" name="days">
            <?php foreach ($periods as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $days === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Aplicar</button>
    </form>
</div>

<section class="stats" aria-label="Indicadores do período">
    <div class="stat"><span class="stat__icon"><?= icon('ticket') ?></span><div><div class="stat__label">Chamados abertos</div><div class="stat__value"><?= e($summary['created']) ?></div><div class="stat__hint"><?= e($summary['resolved']) ?> resolvidos no período</div></div></div>
    <div class="stat"><span class="stat__icon stat__icon--success"><?= icon('target') ?></span><div><div class="stat__label">OS dentro do prazo</div><div class="stat__value"><?= $summary['sla_rate'] === null ? '—' : e(format_number($summary['sla_rate'], 1)) . '%' ?></div><div class="stat__hint">das OS concluídas</div></div></div>
    <div class="stat"><span class="stat__icon stat__icon--violet"><?= icon('zap') ?></span><div><div class="stat__label">Primeira resposta</div><div class="stat__value"><?= $summary['avg_first_response_minutes'] === null ? '—' : e(format_hours($summary['avg_first_response_minutes'] / 60)) ?></div><div class="stat__hint">média até a triagem</div></div></div>
    <div class="stat"><span class="stat__icon stat__icon--warning"><?= icon('clock') ?></span><div><div class="stat__label">Tempo de resolução</div><div class="stat__value"><?= e(format_hours($summary['avg_resolution_hours'])) ?></div><div class="stat__hint"><?= e(plural((int) $summary['reopened'], 'reaberto', 'reabertos')) ?></div></div></div>
</section>

<section class="card mb-2">
    <header class="card__header"><h2><?= icon('chart') ?> Abertos × resolvidos por dia</h2></header>
    <div class="card__body"><?= $view->partial('daily_chart', ['daily' => $daily, 'large' => true]) ?></div>
</section>

<div class="grid grid--3">
    <section class="card">
        <header class="card__header"><h2>Por situação</h2></header>
        <div class="card__body"><?= $view->partial('bars', ['items' => $toItems($byStatus, static fn (string $k): string => TicketStatus::from($k)->label(), static fn (string $k): string => TicketStatus::from($k)->tone())]) ?></div>
    </section>
    <section class="card">
        <header class="card__header"><h2>Por prioridade</h2></header>
        <div class="card__body"><?= $view->partial('bars', ['items' => $toItems($byPriority, static fn (string $k): string => Priority::from($k)->label(), static fn (string $k): string => Priority::from($k)->tone())]) ?></div>
    </section>
    <section class="card">
        <header class="card__header"><h2>Por categoria</h2></header>
        <div class="card__body"><?= $view->partial('bars', ['items' => $toItems($byCategory, static fn (string $k): string => Category::from($k)->label(), static fn (string $k): string => 'info')]) ?></div>
    </section>
</div>

<section class="card mt-2">
    <header class="card__header"><h2><?= icon('tool') ?> Desempenho dos técnicos</h2></header>
    <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de desempenho dos técnicos">
        <table class="table">
            <caption class="sr-only">Ordens de serviço por técnico no período</caption>
            <thead>
                <tr><th scope="col">Técnico</th><th scope="col" class="num">Participações</th><th scope="col" class="num">Concluídas</th><th scope="col" class="num">Em andamento</th><th scope="col" class="num">Saídas</th><th scope="col" class="num">Tempo médio</th><th scope="col">No prazo</th></tr>
            </thead>
            <tbody>
                <?php foreach ($technicians as $row): ?>
                    <tr>
                        <td><span class="table__title"><?= e($row['name']) ?></span></td>
                        <td class="num"><?= e($row['assignments']) ?></td>
                        <td class="num"><?= e($row['completed']) ?></td>
                        <td class="num"><?= e($row['active']) ?></td>
                        <td class="num"><?= e($row['left']) ?></td>
                        <td class="num"><?= e(format_hours($row['avg_hours'])) ?></td>
                        <td>
                            <?php if ($row['on_time_rate'] === null): ?><span class="muted">—</span>
                            <?php else: $rate = $row['on_time_rate']; ?>
                                <span class="badge badge--<?= $rate >= 90 ? 'success' : ($rate >= 70 ? 'warning' : 'danger') ?>"><?= e(format_number($rate, 0)) ?>%</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<div class="grid grid--2 mt-2">
    <section class="card">
        <header class="card__header"><h2><?= icon('users') ?> Triagem por atendente</h2></header>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de triagem por atendente">
            <table class="table">
                <thead><tr><th scope="col">Atendente</th><th scope="col" class="num">Assumidos</th><th scope="col" class="num">1ª resposta</th></tr></thead>
                <tbody>
                    <?php foreach ($attendants as $row): ?>
                        <tr>
                            <td><span class="table__title"><?= e($row['name']) ?></span></td>
                            <td class="num"><?= e($row['assumed']) ?></td>
                            <td class="num"><?= $row['avg_response_minutes'] === null ? '—' : e(format_hours($row['avg_response_minutes'] / 60)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section class="card">
        <header class="card__header"><h2><?= icon('building') ?> Empresas com mais chamados</h2></header>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de empresas com mais chamados">
            <table class="table">
                <thead><tr><th scope="col">Empresa</th><th scope="col" class="num">Chamados</th><th scope="col" class="num">Em aberto</th></tr></thead>
                <tbody>
                    <?php if ($companies === []): ?>
                        <tr><td colspan="3" class="muted">Sem chamados no período.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($companies as $row): ?>
                        <tr>
                            <td><a class="table__title" href="/tickets?status=all&amp;company=<?= e($row['id']) ?>"><?= e($row['name']) ?></a></td>
                            <td class="num"><?= e($row['total']) ?></td>
                            <td class="num"><?= e($row['active']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<section class="card mt-2">
    <header class="card__header"><h2><?= icon('clock') ?> Por que as OS atrasaram</h2></header>
    <?php if ($delays === []): ?>
        <?= $view->partial('empty', ['iconName' => 'check-circle', 'title' => 'Nenhuma parte concluída fora do prazo', 'text' => 'No período escolhido, toda a equipe concluiu dentro do prazo.']) ?>
    <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de motivos de atraso">
            <table class="table">
                <thead><tr><th scope="col">OS</th><th scope="col">Técnico</th><th scope="col">Motivo informado</th><th scope="col" class="hide-sm">Concluída</th></tr></thead>
                <tbody>
                    <?php foreach ($delays as $row): ?>
                        <tr>
                            <td class="nowrap"><a href="/tickets/<?= e($row['ticket_id']) ?>#os"><?= e(App\Domain\WorkOrder::formatCode($row['work_order_id'])) ?></a></td>
                            <td class="nowrap"><?= e($row['technician']) ?></td>
                            <td><?= e($row['reason']) ?></td>
                            <td class="hide-sm nowrap"><?= e(format_datetime(new DateTimeImmutable($row['completed_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
