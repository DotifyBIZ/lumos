<?php

declare(strict_types=1);

/**
 * The imported pages with what was found when each was compared with the old one (CompareController).
 *
 * @var \Dotify\Lumos\View $this
 * @var string $state the filter: '', open, matches or needs_work
 * @var int $page
 * @var array{items: list<array<string, mixed>>, more: bool} $list
 * @var array{total: int, signed_off: int, needs_work: int} $counts
 * @var string $main the site's first language, whose addresses have no prefix
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Compare pages')]);
$filters = ['' => $t->t('All'), 'open' => $t->t('Not checked'), 'matches' => $t->t('Matches'), 'needs_work' => $t->t('Needs work')];
$tones = ['matches' => 'success', 'needs_work' => 'warning', 'open' => 'neutral'];
$labels = ['matches' => $t->t('Matches'), 'needs_work' => $t->t('Needs work'), 'open' => $t->t('Not checked')];
$query = static fn (array $more): array => ($state === '' ? [] : ['state' => $state]) + $more;
$short = static fn (string $address): string => (string) preg_replace('~^https?://(www\.)?|/$~i', '', $address);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Compare pages') ?></h1>
    </div>
    <div class="compare__meter">
        <progress class="progress" max="<?= max(1, $counts['total']) ?>" value="<?= $counts['signed_off'] ?>"
            aria-label="<?= $this->e($t->t('%d of %d signed off', $counts['signed_off'], $counts['total'])) ?>"></progress>
        <span class="text-sm muted"><?= $this->e($t->t('%d of %d signed off', $counts['signed_off'], $counts['total'])) ?></span>
    </div>
</header>
<div class="page__body stack">
    <nav class="tabs" aria-label="<?= $this->t('Compare pages') ?>">
        <?php foreach ($filters as $key => $label) : ?>
        <a class="tabs__tab" href="<?= $this->url('/admin/import/compare', $key === '' ? [] : ['state' => $key]) ?>"<?= $state === $key ? ' aria-current="page"' : '' ?>>
            <?= $this->e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($list['items'] === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $state === '' ? $this->t('Nothing imported to compare') : $this->t('No pages here') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Title') ?></th>
                    <th scope="col"><?= $this->t('Old address') ?></th>
                    <th scope="col"><?= $this->t('New address') ?></th>
                    <th scope="col"><?= $this->t('Status') ?></th>
                    <th scope="col"><?= $this->t('Remarks') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list['items'] as $row) : ?>
                <?php $new = ($row['locale'] === $main ? '' : '/' . $row['locale']) . ($row['path'] === '/' && $row['locale'] !== $main ? '' : $row['path']); ?>
                <tr>
                    <td class="compare__title"><a class="table__primary" href="<?= $this->url('/admin/import/compare/' . $row['id']) ?>"><?= $this->e($row['title'] !== '' ? $row['title'] : $new) ?></a></td>
                    <td class="text-sm"><span class="truncate compare__address"><?= $this->e($short($row['old'])) ?></span></td>
                    <td class="text-sm"><span class="truncate compare__address"><?= $this->e($new) ?></span></td>
                    <td><span class="badge badge--<?= $tones[$row['state']] ?>"><?= $this->e($labels[$row['state']]) ?></span></td>
                    <td class="text-sm"><?= $this->e($row['note']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($page > 1 || $list['more']) : ?>
    <nav class="cluster" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/import/compare', $query(['page' => $page - 1])) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
        <?php endif; ?>
        <?php if ($list['more']) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/import/compare', $query(['page' => $page + 1])) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</div>
