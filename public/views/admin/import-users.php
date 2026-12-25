<?php

declare(strict_types=1);

/**
 * Before a real import goes on: who of the old site's people comes over, and as what. Everyone is ticked, with the
 * role their WordPress role becomes; someone whose email is here already is linked to that account as it is.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, name: string, email: string, role: string, posts: int, pick: string, here: bool}> $roster
 * @var list<array{slug: string, name: string, system: bool}> $roles
 * @var bool $entra whether Microsoft sign-in is on
 */
$t = $this->translator();
$wordpress = [
    'administrator' => $t->t('Administrator'),
    'editor' => $t->t('Editor'),
    'author' => $t->t('Author'),
    'contributor' => $t->t('Contributor'),
    'subscriber' => $t->t('Subscriber'),
    'customer' => $t->t('Customer'),
    'shop_manager' => $t->t('Shop manager'),
];
?>
<form class="stack import-users" id="import-users" method="post" action="<?= $this->url('/admin/import/users') ?>">
    <?= $this->insert('partials/csrf') ?>
    <div class="cluster cluster--between">
        <h3 class="card__title"><?= $this->t('Users') ?></h3>
        <?php if ($entra) : ?>
        <label class="check">
            <input class="switch" type="checkbox" name="entra" value="1" checked>
            <span><?= $this->t('Connect Microsoft accounts at first sign-in') ?></span>
        </label>
        <?php endif; ?>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col" class="table__check"><input class="checkbox" type="checkbox" checked data-pick-all aria-label="<?= $this->t('Select all') ?>"></th>
                    <th scope="col"><?= $this->t('Name') ?></th>
                    <th scope="col" class="import-users__more"><?= $this->t('WordPress role') ?></th>
                    <th scope="col" class="import-users__more table__num"><?= $this->t('Posts') ?></th>
                    <th scope="col"><?= $this->t('Role') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($roster as $person) : ?>
                <tr>
                    <td class="table__check"><input class="checkbox" type="checkbox" name="pick[]" value="<?= $person['id'] ?>" checked data-pick
                        aria-label="<?= $this->t('Select “%s”', $person['name']) ?>"></td>
                    <td class="import-users__who">
                        <span class="table__primary"><?= $this->e($person['name']) ?></span>
                        <span class="text-sm muted"><?= $this->e($person['email']) ?></span>
                    </td>
                    <td class="import-users__more muted"><?= $this->e($wordpress[$person['role']] ?? $person['role']) ?></td>
                    <td class="import-users__more table__num"><?= $person['posts'] ?></td>
                    <td>
                        <?php if ($person['here']) : ?>
                        <span class="badge badge--neutral" title="<?= $this->t('Linked to the account with this email. Nothing on it changes.') ?>"><?= $this->t('Already here') ?></span>
                        <?php else : ?>
                        <select class="select" name="role[<?= $person['id'] ?>]" aria-label="<?= $this->t('Role of %s', $person['name']) ?>">
                            <?php foreach ($roles as $role) : ?>
                            <option value="<?= $this->e($role['slug']) ?>"<?= $person['pick'] === $role['slug'] ? ' selected' : '' ?>><?= $role['system'] ? $this->t($role['name']) : $this->e($role['name']) ?></option>
                            <?php endforeach; ?>
                            <option value="member"<?= $person['pick'] === 'member' ? ' selected' : '' ?>><?= $this->t('Visitor account') ?></option>
                        </select>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</form>
