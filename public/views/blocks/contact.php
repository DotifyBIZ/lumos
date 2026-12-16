<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Contact;

/**
 * One of the site's contact details, as its settings have it: a phone number
 * or an email address links to a call or a message; nothing while it is empty.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{field: string} $block a field of Contact::FIELDS
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$value = Contact::all($app->settings())[$block['field']];
$href = match (true) {
    $value === '' => '',
    $block['field'] === 'phone' => Contact::tel($value),
    $block['field'] === 'email' => 'mailto:' . $value,
    default => '',
};
?>
<?php if ($href !== '') : ?>
<a class="l-contact__link" href="<?= $this->e($href) ?>"><?= $this->e($value) ?></a>
<?php elseif ($value !== '') : ?>
<span><?= nl2br($this->e($value), false) ?></span>
<?php endif; ?>
