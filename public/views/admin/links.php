<?php

declare(strict_types=1);

/**
 * What the link check found, entry by entry, each with a redirect when an address was suggested (LinkCheckController).
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, content_id: int, kind: string, address: string, suggestion: string|null, title: string}> $findings
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Link check')]);
$kinds = [
    'broken_link' => $t->t('Broken link'),
    'broken_image' => $t->t('Broken image'),
    'old_address' => $t->t('Old address'),
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Link check') ?></h1>
    </div>
    <form method="post" action="<?= $this->url('/admin/import/links/check') ?>">
        <?= $this->insert('partials/csrf') ?>
        <button class="button button--primary" type="submit"><?= $this->icon('arrow-path') ?> <?= $this->t('Run the check') ?></button>
    </form>
</header>
<div class="page__body stack">
    <?php if ($findings === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No problem links found') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Entry') ?></th>
                    <th scope="col"><?= $this->t('Kind') ?></th>
                    <th scope="col"><?= $this->t('Address') ?></th>
                    <th scope="col"><?= $this->t('Leads to') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($findings as $finding) : ?>
                <tr>
                    <td><a href="<?= $this->url('/admin/pages/' . $finding['content_id']) ?>"><?= $this->e($finding['title']) ?></a></td>
                    <td><?= $kinds[$finding['kind']] ?? '' ?></td>
                    <td><code><?= $this->e($finding['address']) ?></code></td>
                    <td><?php if ($finding['suggestion'] !== null) : ?><code><?= $this->e($finding['suggestion']) ?></code><?php endif; ?></td>
                    <td>
                        <div class="cluster">
                            <?php if ($finding['suggestion'] !== null && \Dotify\Lumos\Import\LinkCheck::from($finding['address']) !== null) : ?>
                            <form method="post" action="<?= $this->url('/admin/import/links/' . $finding['id'] . '/redirect') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--ghost button--small" type="submit"><?= $this->icon('arrow-uturn-right') ?> <?= $this->t('Redirect') ?></button>
                            </form>
                            <?php endif; ?>
                            <form method="post" action="<?= $this->url('/admin/import/links/' . $finding['id'] . '/dismiss') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Dismiss') ?>"
                                    title="<?= $this->t('Dismiss') ?>"><?= $this->icon('x-mark') ?></button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
