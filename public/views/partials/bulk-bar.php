<?php

declare(strict_types=1);

/**
 * The actions for the rows ticked in a list. The row checkboxes (name "ids[]", form "bulk-form") sit in the table.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $action where the form is sent
 * @var bool $canPublish
 * @var bool $canDelete
 */
?>
<form class="bulkbar" id="bulk-form" method="post" action="<?= $this->e($action) ?>" data-bulk>
    <?= $this->insert('partials/csrf') ?>
    <span class="bulkbar__count" data-bulk-count data-template="<?= $this->t('Selected: %d') ?>" role="status"></span>
    <?php if ($canPublish) : ?>
    <button class="button button--secondary button--small" type="submit" name="action" value="publish"><?= $this->icon('eye', 'icon icon--sm') ?> <?= $this->t('Publish selected') ?></button>
    <button class="button button--secondary button--small" type="submit" name="action" value="unpublish"><?= $this->icon('eye-slash', 'icon icon--sm') ?> <?= $this->t('Unpublish selected') ?></button>
    <?php endif; ?>
    <?php if ($canDelete) : ?>
    <button class="button button--danger button--small" type="submit" name="action" value="delete"
        data-confirm="<?= $this->t('Delete the selected rows? This cannot be undone.') ?>"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete selected') ?></button>
    <?php endif; ?>
</form>
