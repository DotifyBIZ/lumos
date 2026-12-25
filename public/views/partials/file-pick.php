<?php

declare(strict_types=1);

/**
 * A file field with our own button and file names, so the browser's own text never shows.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $id
 * @var string $name
 * @var string $label the button text, also the field's accessible name
 * @var string $accept
 * @var bool $multiple
 * @var string $attributes extra attributes for the input, already escaped
 */
$multiple = $multiple ?? false;
$attributes = $attributes ?? '';
?>
<span class="file-pick">
    <input class="visually-hidden" id="<?= $this->e($id) ?>" name="<?= $this->e($name) ?>" type="file" <?= $multiple ? 'multiple ' : '' ?>required accept="<?= $this->e($accept) ?>" data-file-pick <?= $attributes ?>>
    <label class="button button--secondary" for="<?= $this->e($id) ?>"><?= $this->icon('document', 'icon icon--sm') ?> <?= $this->e($label) ?></label>
    <span class="file-pick__name" data-file-name aria-live="polite"></span>
</span>
