<?php

declare(strict_types=1);

/**
 * The site's pages, each below its parent.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, locale: string, parent_id: int|null, path: string, title: string, status: string,
 *                 author_id: int|null, updated_at: string}> $pages
 * @var array<int, list<string>> $editors by page id, who else has it open in the editor now
 * @var list<bool> $editable whether the signed-in user may change each one
 * @var list<string> $locales
 * @var bool $canCreate
 * @var bool $canDelete
 * @var bool $canDesign
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Pages')]);
$languages = count($locales) > 1;
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Pages') ?></h1>
    </div>
    <div class="page__actions">
        <?php if ($canDesign) : ?>
        <a class="button button--secondary" href="<?= $this->url('/admin/pages/not-found') ?>"><?= $this->icon('paint-brush') ?> <?= $this->t('Page not found') ?></a>
        <?php endif; ?>
        <?php if ($canCreate) : ?>
        <a class="button button--primary" href="<?= $this->url('/admin/pages/new') ?>"><?= $this->icon('plus') ?> <?= $this->t('New page') ?></a>
        <?php endif; ?>
    </div>
</header>
<?php if ($pages === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('No pages yet') ?></p>
</div>
<?php else : ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col"><?= $this->t('Title') ?></th>
                <th scope="col"><?= $this->t('Address') ?></th>
                <th scope="col"><?= $this->t('Status') ?></th>
                <th scope="col"><?= $this->t('Changed') ?></th>
                <?php if ($canDelete) : ?><th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($pages as $index => $page) :
            $address = ($page['locale'] === $locales[0] ? '' : '/' . $page['locale']) . $page['path'];
            $depth = substr_count($page['path'], '/') - 1;
            ?>
            <tr>
                <td>
                    <span class="cluster">
                        <?php if ($depth > 0) : ?><span class="muted" aria-hidden="true"><?= str_repeat("— ", $depth) ?></span><?php endif; ?>
                        <?php if ($editable[$index] ?? false) : ?>
                        <a class="table__primary" href="<?= $this->url('/admin/pages/' . $page['id']) ?>"><?= $this->e($page['title']) ?></a>
                        <?php else : ?>
                        <span class="table__primary"><?= $this->e($page['title']) ?></span>
                        <?php endif; ?>
                        <?php if ($languages) : ?><span class="badge badge--neutral"><?= $this->e(strtoupper($page['locale'])) ?></span><?php endif; ?>
                        <?php if (isset($editors[$page['id']])) : ?>
                        <span class="badge badge--warning" title="<?= $this->t('Saves merge; a clash waits to be checked.') ?>">
                            <?= $this->icon('users') ?> <?= $this->t('Editing: %s', implode(', ', $editors[$page['id']])) ?>
                        </span>
                        <?php endif; ?>
                    </span>
                </td>
                <td><a href="<?= $this->url($address, $page['status'] === 'published' ? [] : ['preview' => '1']) ?>" target="_blank" rel="noopener"><?= $this->e($address) ?></a></td>
                <td>
                    <?php if ($page['status'] === 'published') : ?>
                    <span class="badge badge--success"><?= $this->t('Published') ?></span>
                    <?php else : ?>
                    <span class="badge badge--neutral"><?= $this->t('Draft') ?></span>
                    <?php endif; ?>
                    <?php if ($page['pending']) : ?>
                    <span class="badge badge--warning"><?= $this->t('Awaiting review') ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $this->date($page['updated_at']) ?></td>
                <?php if ($canDelete) : ?>
                <td>
                    <form method="post" action="<?= $this->url('/admin/pages/' . $page['id'] . '/delete') ?>"
                        data-confirm="<?= $this->t('Delete the page “%s”? This cannot be undone.', $page['title']) ?>">
                        <?= $this->insert('partials/csrf') ?>
                        <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Delete the page “%s”', $page['title']) ?>">
                            <?= $this->icon('trash') ?>
                        </button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
