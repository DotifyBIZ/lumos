<?php

declare(strict_types=1);

/**
 * The old page and the new one side by side, and the buttons that sign the new one off or send it back.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, mixed> $row the entry as Compare keeps it
 * @var string $path the new page's address on this site
 * @var array<string, string> $errors already translated
 * @var bool $frameable whether the old page's headers let it be shown here
 */
$t = $this->translator();
$title = $row['title'] !== '' ? $row['title'] : $path;
$this->layout('admin/layout', ['title' => $title]);
$short = static fn (string $address): string => (string) preg_replace('~^https?://(www\.)?|/$~i', '', $address);
$panes = [
    ['key' => 'old', 'label' => $t->t('Old'), 'src' => $row['old'], 'shown' => $short($row['old'])],
    ['key' => 'new', 'label' => $t->t('New'), 'src' => $this->url($path), 'shown' => $path],
];
?>
<header class="page__header">
    <div>
        <a class="button button--ghost button--small" href="<?= $this->url('/admin/import/compare') ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Compare pages') ?></a>
        <h1 class="page__title"><?= $this->e($title) ?></h1>
    </div>
    <div class="compare__width" role="group" aria-label="<?= $this->t('Width') ?>">
        <button class="button button--secondary button--icon" type="button" data-width="desktop" aria-pressed="true"
            title="<?= $this->t('Desktop') ?>" aria-label="<?= $this->t('Desktop') ?>"><?= $this->icon('computer-desktop') ?></button>
        <button class="button button--secondary button--icon" type="button" data-width="phone" aria-pressed="false"
            title="<?= $this->t('Phone') ?>" aria-label="<?= $this->t('Phone') ?>"><?= $this->icon('device-phone-mobile') ?></button>
    </div>
</header>
<div class="page__body stack">
    <div class="compare" data-compare>
        <?php foreach ($panes as $pane) : ?>
        <section class="compare__pane" aria-labelledby="pane-<?= $pane['key'] ?>">
            <div class="compare__bar">
                <h2 class="card__title" id="pane-<?= $pane['key'] ?>"><?= $this->e($pane['label']) ?></h2>
                <span class="text-sm muted truncate compare__address"><?= $this->e($pane['shown']) ?></span>
                <?php if ($pane['src'] !== '') : ?>
                <a class="button button--ghost button--small button--icon" href="<?= $this->e($pane['src']) ?>" target="_blank" rel="noopener noreferrer"
                    title="<?= $this->t('Open in a new tab') ?>" aria-label="<?= $this->t('Open in a new tab') ?>"><?= $this->icon('arrow-top-right-on-square') ?></a>
                <?php endif; ?>
            </div>
            <div class="compare__stage">
                <?php $shown = $pane['src'] !== '' && ($pane['key'] === 'new' || $frameable); ?>
                <?php if ($shown) : ?>
                <iframe class="compare__frame" src="<?= $this->e($pane['src']) ?>" title="<?= $this->e($pane['label']) ?>"
                    referrerpolicy="no-referrer" data-frame></iframe>
                <?php endif; ?>
                <?php if ($pane['src'] !== '') : ?>
                <div class="compare__blocked" data-blocked<?= $shown ? ' hidden' : '' ?>>
                    <p><?= $this->t('This page cannot be shown here') ?></p>
                    <a class="button button--secondary" href="<?= $this->e($pane['src']) ?>" target="_blank" rel="noopener noreferrer"><?= $this->icon('arrow-top-right-on-square') ?> <?= $this->t('Open in a new tab') ?></a>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
    <section class="card"><form class="card__body form" method="post" action="<?= $this->url('/admin/import/compare/' . $row['id']) ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="field">
            <label class="field__label" for="note"><?= $this->t('Remarks') ?></label>
            <textarea class="textarea compare__note" id="note" name="note" maxlength="500" rows="2"><?= $this->e($row['note']) ?></textarea>
        </div>
        <?= $this->insert('partials/error', ['message' => $errors['state'] ?? null, 'id' => 'state-error']) ?>
        <div class="cluster">
            <button class="button button--primary" type="submit" name="state" value="matches"><?= $this->icon('check') ?> <?= $this->t('Matches') ?></button>
            <button class="button button--secondary" type="submit" name="state" value="needs_work"><?= $this->icon('exclamation-triangle') ?> <?= $this->t('Needs work') ?></button>
            <?php if ($row['by'] !== null) : ?>
            <span class="text-sm muted"><?= $this->e($t->t('Checked by %s on %s', $row['by'], $this->date($row['at']))) ?></span>
            <?php endif; ?>
        </div>
    </form></section>
</div>
<script src="<?= $this->asset('assets/compare.js') ?>" defer></script>
