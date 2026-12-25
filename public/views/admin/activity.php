<?php

declare(strict_types=1);

/**
 * The activity log. Modules name their own actions; those without a label
 * here show their code.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, created_at: string, action: string, subject: string, ip: string, user: string|null, details: array<string, mixed>}> $entries
 * @var int $page
 * @var bool $hasMore
 * @var string $action the filter, an action or a prefix such as "user."
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Activity')]);
$t = $this->translator();
$labels = require __DIR__ . '/activity-labels.php';
$filters = ['' => $t->t('Everything'), 'auth.' => $t->t('Signing in'), 'user.' => $t->t('Users'), 'role.' => $t->t('Roles'), 'page.' => $t->t('Pages'), 'settings.' => $t->t('Settings')];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Activity') ?></h1>
    </div>
    <form class="page__actions" method="get" action="<?= $this->url('/admin/activity') ?>">
        <label class="visually-hidden" for="action"><?= $this->t('Show') ?></label>
        <select class="select" id="action" name="action" data-autosubmit>
            <?php foreach ($filters as $value => $label) : ?>
            <option value="<?= $this->e($value) ?>"<?= $value === $action ? ' selected' : '' ?>><?= $this->e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="button button--secondary" type="submit"><?= $this->t('Show') ?></button></noscript>
    </form>
</header>
<?php if ($entries === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('Nothing here yet') ?></p>
</div>
<?php else : ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col" title="<?= $this->t('Site time zone') ?>"><?= $this->t('When') ?></th>
                <th scope="col"><?= $this->t('Who') ?></th>
                <th scope="col"><?= $this->t('What') ?></th>
                <th scope="col"><?= $this->t('Details') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($entries as $entry) : ?>
            <tr>
                <td class="text-sm"><?= $this->date($entry['created_at']) ?></td>
                <td>
                    <?= $entry['user'] === null ? '<span class="muted">' . $this->t('Nobody signed in') . '</span>' : $this->e($entry['user']) ?>
                    <span class="text-xs muted mono"><?= $this->e($entry['ip']) ?></span>
                </td>
                <td><?= $this->e($labels[$entry['action']] ?? $entry['action']) ?></td>
                <td class="text-sm">
                    <span class="mono"><?= $this->e($entry['subject']) ?></span>
                    <?php foreach ($entry['details'] as $key => $detail) :
                        if (!is_scalar($detail) || (string) $detail === '') {
                            continue;
                        }
                        ?>
                    <span class="muted"><?= $this->e((string) $key) ?>: <?= $this->e((string) $detail) ?></span>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<nav class="pagination" aria-label="<?= $this->t('Pages') ?>">
    <?php if ($page > 1) : ?>
    <a href="<?= $this->url('/admin/activity', array_filter(['action' => $action, 'page' => $page - 1])) ?>"><?= $this->icon('chevron-left', 'icon icon--sm') ?> <?= $this->t('Newer') ?></a>
    <?php endif; ?>
    <span aria-current="page"><?= $page ?></span>
    <?php if ($hasMore) : ?>
    <a href="<?= $this->url('/admin/activity', array_filter(['action' => $action, 'page' => $page + 1])) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right', 'icon icon--sm') ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>
