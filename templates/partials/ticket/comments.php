<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
/** @var list<App\Domain\Comment> $comments */
use App\Domain\Limits;
use App\Domain\Role;

$user = $view->user;
assert($user !== null);
?>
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
                                <?php if ($comment->isInternal): ?><span class="badge badge--plain badge--outline badge--warning"><?= icon('lock') ?> Nota interna</span><?php endif; ?>
                                <time datetime="<?= e($comment->createdAt->format(DATE_ATOM)) ?>" title="<?= e(format_datetime($comment->createdAt)) ?>"><?= e(relative_time($comment->createdAt, $view->now())) ?></time>
                            </div>
                            <div class="comment__body"><?= e($comment->body) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($view->policy->comment($user, $ticket)->allowed): ?>
            <form class="form" method="post" action="/tickets/<?= e($ticket->id) ?>/comments">
                <?= $view->csrfField() ?>
                <div class="field">
                    <label for="body">Escrever um comentário</label>
                    <textarea class="input" id="body" name="body" rows="3" maxlength="<?= Limits::COMMENT_MAX ?>" required<?= $view->fieldAttrs('body') ?>
                        placeholder="<?= $user->role === Role::Client ? 'Mande uma informação ou pergunta para a equipe de suporte.' : 'Responda ao cliente ou registre uma nota interna.' ?>"><?= e($view->old('body')) ?></textarea>
                    <?= $view->fieldError('body') ?>
                </div>
                <div class="flex-between">
                    <?php if ($view->policy->seeInternalDetails($user)): ?>
                        <label class="checkbox"><input type="checkbox" name="internal" value="1"> <?= icon('lock') ?> Nota interna (o cliente não vê)</label>
                    <?php else: ?><span></span><?php endif; ?>
                    <button class="btn btn--primary" type="submit"><?= icon('message') ?> Comentar</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>
