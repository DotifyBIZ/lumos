<?php

declare(strict_types=1);

/**
 * Messages left by the previous request. They are translated when created.
 *
 * @var \Dotify\Lumos\View $this
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$icons = ['success' => 'check-circle', 'warning' => 'exclamation-triangle', 'danger' => 'x-circle', 'info' => 'information-circle'];
foreach ($app->session()->pullFlashes() as $flash) :
    $type = array_key_exists($flash['type'], $icons) ? $flash['type'] : 'info';
    ?>
<div class="alert alert--<?= $type ?>" role="<?= $type === 'danger' ? 'alert' : 'status' ?>">
    <?= $this->icon($icons[$type]) ?>
    <div><p class="alert__text"><?= $this->e($flash['message']) ?></p></div>
</div>
<?php endforeach; ?>
