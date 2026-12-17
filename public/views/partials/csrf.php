<?php

declare(strict_types=1);

/** @var \Dotify\Lumos\View $this */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
?>
<input type="hidden" name="<?= \Dotify\Lumos\Security\Csrf::FIELD ?>" value="<?= $this->e($app->csrf()->token()) ?>">
