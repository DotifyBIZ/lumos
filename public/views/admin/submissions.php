<?php

declare(strict_types=1);

/**
 * What visitors sent through the site's forms, newest first (SubmissionsController).
 *
 * @var \Dotify\Lumos\View $this
 * @var int $page
 * @var array{items: list<array{id: int, content_id: int|null, form: string, page: string,
 *                              data: list<array{label: string, value: string}>, created_at: string}>, more: bool} $list
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Submissions')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Submissions') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if ($list['items'] === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No submissions yet') ?></p>
    </div>
    <?php endif; ?>
    <?php foreach ($list['items'] as $submission) : ?>
    <details class="card submission">
        <summary class="card__body cluster cluster--between submission__summary">
            <span>
                <span class="table__primary"><?= $this->e($submission['form'] !== '' ? $submission['form'] : $t->t('Form')) ?></span>
                <span class="text-sm"><?= $this->e($submission['page']) ?> · <?= $this->date($submission['created_at']) ?></span>
            </span>
            <span class="text-sm submission__preview"><?= $this->e(mb_strimwidth($submission['data'][0]['value'] ?? '', 0, 60, '…')) ?></span>
        </summary>
        <div class="card__body stack">
            <dl class="submission__answers">
                <?php foreach ($submission['data'] as $answer) : ?>
                <dt><?= $this->e($answer['label']) ?></dt>
                <dd><?= $answer['value'] === '' ? '—' : nl2br($this->e($answer['value'])) ?></dd>
                <?php endforeach; ?>
            </dl>
            <form method="post" action="<?= $this->url('/admin/submissions/' . $submission['id'] . '/delete') ?>"
                data-confirm="<?= $this->t('Delete this submission? It cannot be brought back.') ?>">
                <?= $this->insert('partials/csrf') ?>
                <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash') ?> <?= $this->t('Delete') ?></button>
            </form>
        </div>
    </details>
    <?php endforeach; ?>
    <?php if ($page > 1 || $list['more']) : ?>
    <nav class="cluster" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/submissions', ['page' => $page - 1]) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
        <?php endif; ?>
        <?php if ($list['more']) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/submissions', ['page' => $page + 1]) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</div>
