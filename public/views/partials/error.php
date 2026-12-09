<?php

declare(strict_types=1);

/**
 * One message under a form field, already translated.
 *
 * @var \Dotify\Lumos\View $this
 * @var string|null $message
 * @var string $id
 */
if (($message ?? null) !== null && $message !== '') : ?>
<span class="field__error" id="<?= $this->e($id) ?>"><?= $this->icon('exclamation-triangle', 'icon icon--sm') ?> <?= $this->e($message) ?></span>
<?php endif; ?>
