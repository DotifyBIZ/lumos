<?php

declare(strict_types=1);

/**
 * Inviting someone, or changing a user.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Auth\User|null $target null when inviting
 * @var list<array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}> $roles
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var bool $secured
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$self = $target !== null && $target->id === $app->auth()->user()?->id;
$title = $target === null ? $this->translator()->t('Invite someone') : $target->name;
$this->layout('admin/layout', ['title' => $title]);
$value = static fn (string $key, string $default): string => is_string($old[$key] ?? null) ? $old[$key] : $default;
$roleId = $value('role_id', (string) ($target->roleId ?? ''));
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/users') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Users') ?></a></p>
        <h1 class="page__title"><?= $this->e($title) ?></h1>
        <?php if ($target === null) : ?>
        <p class="page__subtitle"><?= $this->t('You get a link to send them. With it they choose their own password.') ?></p>
        <?php endif; ?>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url($target === null ? '/admin/users' : '/admin/users/' . $target->id) ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="name"><?= $this->t('Name') ?></label>
                    <input class="input" id="name" name="name" required maxlength="190" autocomplete="off"
                        value="<?= $this->e($value('name', $target->name ?? '')) ?>"<?= isset($errors['name']) ? ' aria-invalid="true" aria-describedby="name-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'name-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="email"><?= $this->t('Email') ?></label>
                    <input class="input" id="email" name="email" type="email" required autocomplete="off"
                        value="<?= $this->e($value('email', $target->email ?? '')) ?>"<?= isset($errors['email']) ? ' aria-invalid="true" aria-describedby="email-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['email'] ?? null, 'id' => 'email-error']) ?>
                </div>
            </div>
            <fieldset class="fieldset">
                <legend class="fieldset__legend"><?= $this->t('Role') ?></legend>
                <?php if ($self) : ?>
                <p class="muted"><?= $this->t('%s. You cannot change your own role; another administrator can.', $this->translator()->t($target->roleName)) ?></p>
                <?php else : ?>
                <div class="stack stack--sm">
                    <?php foreach ($roles as $role) : ?>
                    <label class="check">
                        <input class="radio" type="radio" name="role_id" value="<?= $role['id'] ?>" required<?= $roleId === (string) $role['id'] ? ' checked' : '' ?>>
                        <span>
                            <strong><?= $role['system'] ? $this->t($role['name']) : $this->e($role['name']) ?></strong>
                            <span class="text-sm muted"><?= $role['system'] ? $this->t($role['description']) : $this->e($role['description']) ?></span>
                        </span>
                    </label>
                    <?php endforeach; ?>
                    <?= $this->insert('partials/error', ['message' => $errors['role_id'] ?? null, 'id' => 'role-error']) ?>
                </div>
                <?php endif; ?>
            </fieldset>
            <?php if ($target !== null && !$self) : ?>
            <input type="hidden" name="status" value="disabled">
            <label class="check">
                <input class="switch" type="checkbox" name="status" value="active"<?= $value('status', $target->status) === 'active' ? ' checked' : '' ?>>
                <span><?= $this->t('Can sign in') ?></span>
            </label>
            <?php endif; ?>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $target === null ? $this->t('Invite') : $this->t('Save') ?></button>
                <a class="button button--ghost" href="<?= $this->url('/admin/users') ?>"><?= $this->t('Cancel') ?></a>
            </div>
        </form>
    </section>

    <?php if ($target !== null && !$self) : ?>
    <section class="card" aria-labelledby="access-title">
        <div class="card__header"><h2 class="card__title" id="access-title"><?= $this->t('Signing in') ?></h2></div>
        <div class="card__body stack">
            <div class="cluster cluster--between">
                <p><?= $this->t('A new link lets them choose a password. Their current password stops working once they do.') ?></p>
                <form method="post" action="<?= $this->url('/admin/users/' . $target->id . '/invite') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--secondary button--small" type="submit"><?= $this->icon('link', 'icon icon--sm') ?> <?= $this->t('Make a sign-in link') ?></button>
                </form>
            </div>
            <?php if ($secured) : ?>
            <div class="cluster cluster--between">
                <p><?= $this->t('Lost their phone and passkeys? Removing them lets them sign in with the password alone and set them up again.') ?></p>
                <form method="post" action="<?= $this->url('/admin/users/' . $target->id . '/reset-two-factor') ?>"
                    data-confirm="<?= $this->t('Remove all passkeys, the authenticator app and the recovery codes of %s?', $target->name) ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--secondary button--small" type="submit"><?= $this->t('Remove sign-in protection') ?></button>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <div class="card__footer">
            <form method="post" action="<?= $this->url('/admin/users/' . $target->id . '/delete') ?>"
                data-confirm="<?= $this->t('Delete %s? This cannot be undone.', $target->name) ?>">
                <?= $this->insert('partials/csrf') ?>
                <button class="button button--danger button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete user') ?></button>
            </form>
        </div>
    </section>
    <?php endif; ?>
</div>
