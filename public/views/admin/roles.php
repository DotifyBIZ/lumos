<?php

declare(strict_types=1);

/**
 * Roles and what each may do, as one matrix. A permission the signed-in user
 * does not hold cannot be given or taken away by them, so it is shown locked.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}> $roles
 * @var array<string, array<string, string>> $groups group => [permission => label], in English
 * @var list<string> $grantable
 * @var array<string, string> $errors already translated
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Roles')]);
$owner = \Dotify\Lumos\Auth\Roles::OWNER;
$adminOnly = \Dotify\Lumos\Auth\Roles::ADMIN_PERMISSION;
$name = fn (array $role): string => $role['system'] ? $this->t($role['name']) : $this->e($role['name']);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Roles') ?></h1>
        <p class="page__subtitle"><?= $this->t('Each user has one role. Tick what a role may do, then save.') ?></p>
    </div>
</header>
<div class="page__body">
    <form class="stack" method="post" action="<?= $this->url('/admin/roles') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="table-wrap">
            <table class="matrix">
                <thead>
                    <tr>
                        <th scope="col"><?= $this->t('Permission') ?></th>
                        <?php foreach ($roles as $role) : ?>
                        <th scope="col"><?= $name($role) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($groups as $group => $permissions) : ?>
                    <tr class="matrix__group"><th colspan="<?= count($roles) + 1 ?>" scope="colgroup"><?= $this->t($group) ?></th></tr>
                    <?php foreach ($permissions as $permission => $label) : ?>
                    <tr>
                        <th scope="row"><?= $this->t($label) ?></th>
                        <?php foreach ($roles as $role) :
                            $isOwner = $role['slug'] === $owner;
                            $checked = $isOwner || in_array($permission, $role['permissions'], true);
                            $locked = $isOwner || $permission === $adminOnly || !in_array($permission, $grantable, true);
                            ?>
                        <td>
                            <input class="checkbox" type="checkbox" name="permissions[<?= $role['id'] ?>][]" value="<?= $this->e($permission) ?>"
                                aria-label="<?= $this->e($this->translator()->t($label)) ?>: <?= $name($role) ?>"<?= $checked ? ' checked' : '' ?><?= $locked ? ' disabled' : '' ?>>
                        </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="text-sm muted"><?= $this->t('The owner can always do everything. Locked boxes are permissions you do not have yourself.') ?></p>
        <div class="form-actions"><button class="button button--primary" type="submit"><?= $this->t('Save permissions') ?></button></div>
    </form>

    <div class="grid grid--2">
        <section class="card" aria-labelledby="new-role-title">
            <div class="card__header"><h2 class="card__title" id="new-role-title"><?= $this->t('Add a role') ?></h2></div>
            <form class="card__body form" method="post" action="<?= $this->url('/admin/roles/new') ?>">
                <?= $this->insert('partials/csrf') ?>
                <div class="field">
                    <label class="field__label" for="role-name"><?= $this->t('Role name') ?></label>
                    <input class="input" id="role-name" name="name" required maxlength="190"<?= isset($errors['name']) ? ' aria-invalid="true" aria-describedby="role-name-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'role-name-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="role-description"><?= $this->t('Description') ?></label>
                    <input class="input" id="role-description" name="description" maxlength="500">
                </div>
                <div class="field">
                    <label class="field__label" for="copy-from"><?= $this->t('Start from') ?></label>
                    <select class="select" id="copy-from" name="copy_from">
                        <option value="0"><?= $this->t('Nothing ticked') ?></option>
                        <?php foreach ($roles as $role) :
                            if ($role['slug'] === $owner) {
                                continue;
                            }
                            ?>
                        <option value="<?= $role['id'] ?>"><?= $name($role) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-actions"><button class="button button--secondary" type="submit"><?= $this->icon('plus', 'icon icon--sm') ?> <?= $this->t('Add role') ?></button></div>
            </form>
        </section>
        <section class="card" aria-labelledby="all-roles-title">
            <div class="card__header"><h2 class="card__title" id="all-roles-title"><?= $this->t('All roles') ?></h2></div>
            <ul class="card__body stack">
                <?php foreach ($roles as $role) : ?>
                <li class="cluster cluster--between">
                    <span class="stack stack--sm">
                        <strong><?= $name($role) ?></strong>
                        <span class="text-sm muted"><?= $role['system'] ? $this->t($role['description']) : $this->e($role['description']) ?></span>
                        <span class="text-sm muted"><?= $this->plural('%d user', '%d users', $role['users']) ?></span>
                    </span>
                    <?php if (!$role['system'] && $role['users'] === 0) : ?>
                    <form method="post" action="<?= $this->url('/admin/roles/' . $role['id'] . '/delete') ?>"
                        data-confirm="<?= $this->t('Delete the role “%s”?', $role['name']) ?>">
                        <?= $this->insert('partials/csrf') ?>
                        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>
</div>
