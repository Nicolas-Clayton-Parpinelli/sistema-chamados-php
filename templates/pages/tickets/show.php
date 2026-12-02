<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
/** @var list<App\Domain\WorkOrder> $workOrders */
/** @var App\Domain\WorkOrder|null $activeWorkOrder */
/** @var list<App\Domain\Comment> $comments */
/** @var list<App\Domain\Attachment> $attachments */
/** @var list<App\Domain\TicketEvent> $events */
/** @var list<App\Domain\User> $technicians */
/** @var DateTimeImmutable $now */
use App\Domain\Role;
use App\Domain\TechnicianRole;

$view->share('title', $ticket->code() . ' · ' . $ticket->title);
$user = $view->user;
assert($user !== null);
$policy = $view->policy;
$wo = $activeWorkOrder;
$pastWorkOrders = array_values(array_filter($workOrders, static fn (App\Domain\WorkOrder $w): bool => !$w->status->isActive()));
$ticketActions = $policy->assumeTicket($user, $ticket) || $policy->createWorkOrder($user, $ticket) || $policy->resolveRemotely($user, $ticket)
    || $policy->closeTicket($user, $ticket) || $policy->reopenTicket($user, $ticket) || $policy->cancelTicket($user, $ticket)
    || $policy->editTicket($user, $ticket);
?>
<div class="page-header">
    <div class="ticket-head">
        <span class="category-icon" title="<?= e($ticket->category->label()) ?>"><?= icon($ticket->category->icon()) ?></span>
        <div>
            <div class="breadcrumb"><a href="/tickets">Chamados</a> <?= icon('chevron-right') ?> <span class="code"><?= e($ticket->code()) ?></span></div>
            <h1><?= e($ticket->title) ?></h1>
            <div class="ticket-meta">
                <span class="badge badge--<?= e($ticket->status->tone()) ?>"><?= e($ticket->status->label()) ?></span>
                <?= $view->partial('priority', ['priority' => $ticket->priority]) ?>
                <span><?= icon('building') ?><?= e($ticket->companyName) ?></span>
                <span><?= icon('clock') ?>aberto <?= e(relative_time($ticket->createdAt, $now)) ?> por <?= e($ticket->openedByName) ?></span>
                <?php if ($ticket->reopenCount > 0): ?><span class="badge badge--warning badge--plain">Reaberto <?= e($ticket->reopenCount) ?>×</span><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($ticket->status->value === 'resolved' && $policy->closeTicket($user, $ticket) && $user->role === Role::Client): ?>
    <div class="alert alert--info" role="status">
        <?= icon('check-circle') ?>
        <p><strong>O atendimento foi concluído.</strong> Confira se está tudo certo: confirme para encerrar o chamado ou reabra explicando o que ainda não funciona.</p>
    </div>
<?php endif; ?>

<div class="grid grid--sidebar">
    <div class="stack">
        <section class="card" aria-labelledby="descricao">
            <header class="card__header"><h2 id="descricao"><?= icon('message') ?> Descrição</h2></header>
            <div class="card__body">
                <p class="prose mb-0"><?= e($ticket->description) ?></p>
                <?php if ($ticket->resolution !== null && in_array($ticket->status->value, ['resolved', 'closed'], true)): ?>
                    <hr>
                    <h3 class="mb-2 flex text-success"><?= icon('check-circle') ?> Solução aplicada</h3>
                    <p class="prose mb-0"><?= e($ticket->resolution) ?></p>
                <?php endif; ?>
                <?php if ($ticket->cancelReason !== null && $ticket->status->value === 'cancelled'): ?>
                    <hr>
                    <h3 class="mb-2 flex text-danger"><?= icon('x-circle') ?> Motivo do cancelamento</h3>
                    <p class="prose mb-0"><?= e($ticket->cancelReason) ?></p>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($wo !== null): ?>
            <?php
            $overdue = $wo->isOverdue($now);
            $member = $wo->member($user->id);
            ?>
            <section class="card" id="os" aria-labelledby="os-title">
                <header class="card__header">
                    <h2 id="os-title"><?= icon('clipboard') ?> Ordem de serviço <span class="code"><?= e($wo->code()) ?></span></h2>
                    <span class="badge badge--<?= e($overdue ? 'danger' : $wo->status->tone()) ?>"><?= e($overdue ? 'Atrasada' : $wo->status->label()) ?></span>
                </header>
                <div class="card__body stack">
                    <div class="sla <?= $overdue ? 'sla--late' : 'sla--ok' ?>">
                        <?= icon($overdue ? 'alert' : 'clock') ?>
                        <span>
                            <?php if ($overdue): ?>
                                Prazo estourado: venceu <?= e(relative_time($wo->deadlineAt, $now)) ?> (<?= e(format_datetime($wo->deadlineAt)) ?>)
                            <?php else: ?>
                                Prazo: <?= e(format_datetime($wo->deadlineAt)) ?> (<?= e(relative_time($wo->deadlineAt, $now)) ?>) · SLA de <?= e($wo->priority->slaHours()) ?> h
                            <?php endif; ?>
                        </span>
                    </div>

                    <?php if ($wo->notes !== null && $user->role->isInternal()): ?>
                        <div>
                            <p class="label mb-0">Orientações da triagem</p>
                            <p class="prose text-sm mb-0"><?= e($wo->notes) ?></p>
                        </div>
                    <?php endif; ?>

                    <div>
                        <p class="label">Equipe técnica</p>
                        <?php if ($wo->team === []): ?>
                            <p class="muted text-sm mb-0">Nenhum técnico aceitou esta OS ainda. Todos os técnicos foram avisados.</p>
                        <?php else: ?>
                            <ul class="team">
                                <?php foreach ($wo->team as $m): ?>
                                    <li class="team__member">
                                        <span class="avatar avatar--sm"><?= e(mb_strtoupper(mb_substr($m->name, 0, 1))) ?></span>
                                        <div class="team__info">
                                            <strong><?= e($m->name) ?><?= $m->technicianId === $user->id ? ' (você)' : '' ?></strong>
                                            <span><?= $m->role === TechnicianRole::Primary ? 'Técnico principal' : 'Apoio' ?> · entrou <?= e(relative_time($m->joinedAt, $now)) ?><?= $m->phone !== null && $user->role !== Role::Client ? ' · ' . e($m->phone) : '' ?></span>
                                        </div>
                                        <?php if ($m->completed): ?>
                                            <span class="badge badge--success">Concluiu</span>
                                        <?php else: ?>
                                            <span class="badge badge--primary">Em atendimento</span>
                                            <?php if ($policy->removeTechnician($user, $wo)): ?>
                                                <details class="action action--danger">
                                                    <summary aria-label="Remover <?= e($m->name) ?> da OS"><?= icon('x') ?> Remover</summary>
                                                    <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/technicians/<?= e($m->technicianId) ?>/remove">
                                                        <?= $view->csrfField() ?>
                                                        <label class="label" for="remove-<?= e($m->technicianId) ?>">Motivo da remoção</label>
                                                        <input class="input input--sm" id="remove-<?= e($m->technicianId) ?>" name="reason" required minlength="5" maxlength="1000">
                                                        <button class="btn btn--sm btn--danger" type="submit">Remover da OS</button>
                                                    </form>
                                                </details>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                    <?php if ($user->role->isInternal()): ?>
                        <div class="actions-panel">
                            <?php if ($policy->acceptWorkOrder($user, $wo)): ?>
                                <form method="post" action="/work-orders/<?= e($wo->id) ?>/accept">
                                    <?= $view->csrfField() ?>
                                    <button class="btn btn--primary btn--block" type="submit"><?= icon('check') ?> Aceitar esta OS</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($member !== null && $policy->completeWorkOrderPart($user, $wo)): ?>
                                <details class="action action--primary" open>
                                    <summary><?= icon('check-circle') ?> Concluir a minha parte</summary>
                                    <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/complete">
                                        <?= $view->csrfField() ?>
                                        <label class="label" for="complete-notes"><?= $overdue ? 'O que foi feito e por que atrasou' : 'O que foi feito' ?></label>
                                        <textarea class="input" id="complete-notes" name="notes" rows="3" required minlength="<?= $overdue ? 20 : 10 ?>" maxlength="5000" placeholder="Descreva o serviço realizado, peças trocadas e testes feitos."></textarea>
                                        <?php if ($overdue): ?><p class="field__hint">A OS está atrasada: a justificativa é obrigatória (mín. 20 caracteres).</p><?php endif; ?>
                                        <button class="btn btn--success" type="submit"><?= icon('check') ?> Registrar conclusão</button>
                                    </form>
                                </details>
                            <?php endif; ?>

                            <?php if ($policy->addTechnician($user, $wo)):
                                $candidates = array_filter($technicians, static fn (App\Domain\User $t): bool => $wo->member($t->id) === null); ?>
                                <?php if ($candidates !== [] && count($wo->team) < App\Service\WorkOrderService::MAX_TECHNICIANS): ?>
                                    <details class="action">
                                        <summary><?= icon('user-plus') ?> Chamar técnico de apoio</summary>
                                        <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/technicians">
                                            <?= $view->csrfField() ?>
                                            <label class="label" for="technician_id">Técnico</label>
                                            <select class="input" id="technician_id" name="technician_id" required>
                                                <?php foreach ($candidates as $candidate): ?>
                                                    <option value="<?= e($candidate->id) ?>"><?= e($candidate->name) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="btn" type="submit">Adicionar como apoio</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($policy->leaveWorkOrder($user, $wo)): ?>
                                <details class="action action--danger">
                                    <summary><?= icon('logout') ?> Sair da OS (pedir substituição)</summary>
                                    <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/leave" data-confirm="Sair desta OS? O atendente será avisado.">
                                        <?= $view->csrfField() ?>
                                        <label class="label" for="leave-reason">Motivo</label>
                                        <input class="input" id="leave-reason" name="reason" required minlength="5" maxlength="1000" placeholder="Ex.: emergência familiar, precisei ir a outro cliente">
                                        <p class="field__hint"><?= $member?->role === TechnicianRole::Primary && count($wo->team) > 1 ? 'O técnico de apoio mais antigo vira o principal.' : (count($wo->team) === 1 ? 'Como você é o único técnico, a OS volta a ficar disponível para todos.' : '') ?></p>
                                        <button class="btn btn--danger" type="submit">Sair da OS</button>
                                    </form>
                                </details>
                            <?php endif; ?>

                            <?php if ($policy->cancelWorkOrder($user, $wo)): ?>
                                <details class="action action--danger">
                                    <summary><?= icon('x-circle') ?> Cancelar OS</summary>
                                    <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/cancel" data-confirm="Cancelar esta ordem de serviço? O chamado volta para a triagem.">
                                        <?= $view->csrfField() ?>
                                        <label class="label" for="wo-cancel-reason">Motivo</label>
                                        <input class="input" id="wo-cancel-reason" name="reason" required minlength="5" maxlength="1000">
                                        <button class="btn btn--danger" type="submit">Cancelar OS</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="card" id="comentarios" aria-labelledby="comentarios-title">
            <header class="card__header"><h2 id="comentarios-title"><?= icon('message') ?> Conversa <span class="muted text-sm">(<?= e(count($comments)) ?>)</span></h2></header>
            <div class="card__body stack">
                <?php if ($comments === []): ?>
                    <p class="muted text-sm mb-0">Nenhum comentário ainda.</p>
                <?php else: ?>
                    <div class="comments">
                        <?php foreach ($comments as $comment): ?>
                            <article class="comment<?= $comment->isInternal ? ' comment--internal' : '' ?>">
                                <span class="avatar avatar--sm" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($comment->authorName, 0, 1))) ?></span>
                                <div class="comment__bubble">
                                    <div class="comment__head">
                                        <strong><?= e($comment->authorName) ?></strong>
                                        <span class="badge badge--plain badge--neutral"><?= e($comment->authorRole->label()) ?></span>
                                        <?php if ($comment->isInternal): ?><span class="badge badge--warning"><?= icon('lock') ?> Nota interna</span><?php endif; ?>
                                        <time datetime="<?= e($comment->createdAt->format(DATE_ATOM)) ?>" title="<?= e(format_datetime($comment->createdAt)) ?>"><?= e(relative_time($comment->createdAt, $now)) ?></time>
                                    </div>
                                    <div class="comment__body"><?= e($comment->body) ?></div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($policy->comment($user, $ticket)): ?>
                    <form class="form" method="post" action="/tickets/<?= e($ticket->id) ?>/comments">
                        <?= $view->csrfField() ?>
                        <div class="field">
                            <label for="body">Escrever um comentário</label>
                            <textarea class="input" id="body" name="body" rows="3" maxlength="5000" required placeholder="<?= $user->role === Role::Client ? 'Mande uma informação ou pergunta para a equipe de suporte.' : 'Responda ao cliente ou registre uma nota interna.' ?>"><?= e($view->old('body')) ?></textarea>
                            <?= $view->fieldError('body') ?>
                        </div>
                        <div class="flex-between">
                            <?php if ($policy->writeInternalNote($user)): ?>
                                <label class="checkbox"><input type="checkbox" name="internal" value="1"> <?= icon('lock') ?> Nota interna (o cliente não vê)</label>
                            <?php else: ?><span></span><?php endif; ?>
                            <button class="btn btn--primary" type="submit"><?= icon('message') ?> Comentar</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <section class="card" aria-labelledby="historico-title">
            <header class="card__header"><h2 id="historico-title"><?= icon('clock') ?> Linha do tempo</h2></header>
            <div class="card__body">
                <ol class="timeline">
                    <?php foreach ($events as $event): ?>
                        <li class="timeline__item">
                            <span class="timeline__dot"><?= icon($event->icon()) ?></span>
                            <div class="timeline__body">
                                <p><?= e($event->description) ?><?php if ($event->userName !== null): ?> <span class="muted">— <?= e($event->userName) ?></span><?php endif; ?></p>
                                <time datetime="<?= e($event->createdAt->format(DATE_ATOM)) ?>"><?= e(format_datetime($event->createdAt)) ?></time>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </section>
    </div>

    <aside class="stack stack--aside">
        <?php if ($ticketActions): ?>
            <section class="card priority-first" aria-labelledby="acoes-title">
                <header class="card__header"><h2 id="acoes-title"><?= icon('zap') ?> Ações</h2></header>
                <div class="card__body actions-panel">
                    <?php if ($policy->assumeTicket($user, $ticket)): ?>
                        <form method="post" action="/tickets/<?= e($ticket->id) ?>/assume">
                            <?= $view->csrfField() ?>
                            <button class="btn btn--primary btn--block" type="submit"><?= icon('user') ?> Assumir chamado</button>
                        </form>
                    <?php endif; ?>

                    <?php if ($policy->createWorkOrder($user, $ticket)): ?>
                        <details class="action action--primary" open>
                            <summary><?= icon('clipboard') ?> Criar ordem de serviço</summary>
                            <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/work-orders">
                                <?= $view->csrfField() ?>
                                <label class="label" for="wo-notes">Orientações para o técnico (opcional)</label>
                                <textarea class="input" id="wo-notes" name="notes" rows="3" maxlength="2000" placeholder="Horário de acesso, materiais, contato no local..."></textarea>
                                <p class="field__hint">Prazo automático: <?= e($ticket->priority->slaHours()) ?> h (prioridade <?= e(mb_strtolower($ticket->priority->label())) ?>). Todos os técnicos serão avisados.</p>
                                <button class="btn btn--primary" type="submit">Criar OS</button>
                            </form>
                        </details>
                    <?php endif; ?>

                    <?php if ($policy->resolveRemotely($user, $ticket)): ?>
                        <details class="action">
                            <summary><?= icon('check-circle') ?> Resolver sem visita</summary>
                            <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/resolve">
                                <?= $view->csrfField() ?>
                                <label class="label" for="resolution">Solução aplicada</label>
                                <textarea class="input" id="resolution" name="resolution" rows="3" required minlength="10" maxlength="5000" placeholder="Ex.: senha redefinida por acesso remoto"></textarea>
                                <button class="btn btn--success" type="submit">Marcar como resolvido</button>
                            </form>
                        </details>
                    <?php endif; ?>

                    <?php if ($policy->closeTicket($user, $ticket)): ?>
                        <form method="post" action="/tickets/<?= e($ticket->id) ?>/close">
                            <?= $view->csrfField() ?>
                            <button class="btn btn--success btn--block" type="submit"><?= icon('check') ?> <?= $user->role === Role::Client ? 'Confirmar solução e encerrar' : 'Encerrar chamado' ?></button>
                        </form>
                    <?php endif; ?>

                    <?php if ($policy->reopenTicket($user, $ticket)): ?>
                        <details class="action">
                            <summary><?= icon('rotate') ?> Reabrir chamado</summary>
                            <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/reopen">
                                <?= $view->csrfField() ?>
                                <label class="label" for="reopen-reason">O que ainda não está funcionando?</label>
                                <textarea class="input" id="reopen-reason" name="reason" rows="3" required minlength="10" maxlength="2000"></textarea>
                                <button class="btn" type="submit">Reabrir</button>
                            </form>
                        </details>
                    <?php endif; ?>

                    <?php if ($policy->editTicket($user, $ticket)): ?>
                        <a class="btn btn--block" href="/tickets/<?= e($ticket->id) ?>/edit"><?= icon('edit') ?> Editar chamado</a>
                    <?php endif; ?>

                    <?php if ($policy->cancelTicket($user, $ticket)): ?>
                        <details class="action action--danger">
                            <summary><?= icon('x-circle') ?> Cancelar chamado</summary>
                            <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/cancel" data-confirm="Cancelar este chamado? Esta ação não pode ser desfeita.">
                                <?= $view->csrfField() ?>
                                <label class="label" for="cancel-reason">Motivo do cancelamento</label>
                                <input class="input" id="cancel-reason" name="reason" required minlength="5" maxlength="1000">
                                <?php if ($wo !== null && $wo->team !== []): ?><p class="field__hint">Os técnicos da OS serão avisados imediatamente.</p><?php endif; ?>
                                <button class="btn btn--danger" type="submit">Cancelar chamado</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="card" aria-labelledby="detalhes-title">
            <header class="card__header"><h2 id="detalhes-title"><?= icon('info') ?> Detalhes</h2></header>
            <div class="card__body">
                <dl class="details">
                    <dt>Número</dt><dd class="code"><?= e($ticket->code()) ?></dd>
                    <dt>Empresa</dt><dd><?= e($ticket->companyName) ?></dd>
                    <dt>Aberto por</dt><dd><?= e($ticket->openedByName) ?></dd>
                    <dt>Responsável</dt><dd><?= $ticket->assignedToName !== null ? e($ticket->assignedToName) : '<span class="muted">Aguardando triagem</span>' ?></dd>
                    <dt>Categoria</dt><dd><?= e($ticket->category->label()) ?></dd>
                    <dt>Aberto em</dt><dd><?= e(format_datetime($ticket->createdAt)) ?></dd>
                    <?php if ($ticket->resolvedAt !== null): ?><dt>Resolvido em</dt><dd><?= e(format_datetime($ticket->resolvedAt)) ?></dd><?php endif; ?>
                    <?php if ($ticket->closedAt !== null): ?><dt>Encerrado em</dt><dd><?= e(format_datetime($ticket->closedAt)) ?></dd><?php endif; ?>
                    <?php if ($ticket->address !== null): ?><dt>Local</dt><dd><?= e($ticket->address) ?></dd><?php endif; ?>
                </dl>
            </div>
        </section>

        <section class="card" id="anexos" aria-labelledby="anexos-title">
            <header class="card__header"><h2 id="anexos-title"><?= icon('paperclip') ?> Anexos <span class="muted text-sm">(<?= e(count($attachments)) ?>)</span></h2></header>
            <div class="card__body stack">
                <?php if ($attachments === []): ?>
                    <p class="muted text-sm mb-0">Nenhum arquivo anexado.</p>
                <?php else: ?>
                    <ul class="attachments">
                        <?php foreach ($attachments as $attachment): ?>
                            <li class="attachment">
                                <?= icon($attachment->isImage() ? 'eye' : 'download') ?>
                                <div class="list__main">
                                    <a href="/attachments/<?= e($attachment->id) ?>"><?= e($attachment->originalName) ?></a>
                                    <span class="table__sub"><?= e(format_bytes($attachment->sizeBytes)) ?> · <?= e($attachment->uploadedByName) ?> · <?= e(relative_time($attachment->createdAt, $now)) ?></span>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($policy->uploadAttachment($user, $ticket) && count($attachments) < App\Service\AttachmentService::MAX_FILES_PER_TICKET): ?>
                    <form class="form" method="post" action="/tickets/<?= e($ticket->id) ?>/attachments" enctype="multipart/form-data">
                        <?= $view->csrfField() ?>
                        <label class="label" for="new-attachments">Adicionar arquivos</label>
                        <input class="text-sm" id="new-attachments" type="file" name="attachments[]" multiple required accept=".jpg,.jpeg,.png,.webp,.pdf,.txt,.log,.zip,.docx,.xlsx" data-file-input="new-attachments-list">
                        <ul class="file-list" id="new-attachments-list" aria-live="polite"></ul>
                        <button class="btn btn--sm" type="submit"><?= icon('paperclip') ?> Enviar</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($pastWorkOrders !== []): ?>
            <section class="card" aria-labelledby="os-anteriores">
                <header class="card__header"><h2 id="os-anteriores"><?= icon('layers') ?> Ordens de serviço anteriores</h2></header>
                <ul class="list">
                    <?php foreach ($pastWorkOrders as $past): ?>
                        <li class="list__item">
                            <div class="list__main">
                                <span class="list__title code"><?= e($past->code()) ?></span>
                                <div class="list__meta">
                                    <?php if ($past->primary() !== null): ?><span><?= e(implode(', ', array_map(static fn ($m) => $m->name, $past->team))) ?></span><?php endif; ?>
                                    <span><?= e(format_datetime($past->completedAt ?? $past->createdAt, 'd/m/Y')) ?></span>
                                </div>
                                <?php if ($past->cancelReason !== null): ?><p class="text-sm muted mb-0"><?= e($past->cancelReason) ?></p><?php endif; ?>
                            </div>
                            <span class="badge badge--<?= e($past->status->tone()) ?>"><?= e($past->status->label()) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </aside>
</div>
