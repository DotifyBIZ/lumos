<?php

declare(strict_types=1);

/**
 * The modules found in modules/, each turned on or off.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{key: string, name: string, version: string, description: string, on: bool, error: string|null}> $modules
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Modules')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Modules') ?></h1>
    </div>
</header>
<?php if ($modules === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('No modules yet') ?></p>
</div>
<?php else : ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col"><?= $this->t('Module') ?></th>
                <th scope="col"><?= $this->t('Version') ?></th>
                <th scope="col"><?= $this->t('Status') ?></th>
                <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($modules as $module) : ?>
            <tr>
                <td>
                    <span class="stack stack--sm">
                        <span class="table__primary"><?= $this->t($module['name']) ?></span>
                        <?php if ($module['error'] !== null) : ?>
                        <span class="text-sm"><?= $this->t($module['error']) ?></span>
                        <?php elseif ($module['description'] !== '') : ?>
                        <span class="text-sm muted"><?= $this->t($module['description']) ?></span>
                        <?php endif; ?>
                    </span>
                </td>
                <td class="muted"><?= $this->e($module['version']) ?></td>
                <td>
                    <?php if ($module['error'] !== null) : ?>
                    <span class="badge badge--danger"><?= $this->t('Broken') ?></span>
                    <?php elseif ($module['on']) : ?>
                    <span class="badge badge--success"><?= $this->t('In use') ?></span>
                    <?php else : ?>
                    <span class="badge badge--neutral"><?= $this->t('Not in use') ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($module['error'] === null) : ?>
                    <form method="post" action="<?= $this->url('/admin/modules/' . $module['key'] . ($module['on'] ? '/disable' : '/enable')) ?>"
                        <?= $module['on'] ? '' : 'data-confirm="' . $this->t('Turn on %s? Its code runs on every page.', $this->translator()->t($module['name'])) . '"' ?>>
                        <?= $this->insert('partials/csrf') ?>
                        <button class="button button--secondary button--small" type="submit"><?= $module['on'] ? $this->t('Turn off') : $this->t('Turn on') ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
