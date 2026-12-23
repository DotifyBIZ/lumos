<?php

declare(strict_types=1);

/**
 * API tokens, newest first, and the form for a new one; a token just made is shown once at the top (TokensController).
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, name: string, scopes: list<string>, expires_at: string|null, last_used_at: string|null,
 *                 created_at: string, revoked_at: string|null, created_by: string|null}> $tokens
 * @var string|null $token the token just made
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('API tokens')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : '';
$chosen = is_array($old['scopes'] ?? null) ? $old['scopes'] : array_keys(\Dotify\Lumos\Auth\ApiTokens::SCOPES);
$now = gmdate('Y-m-d H:i:s');
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('API tokens') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if ($token !== null) : ?>
    <section class="card">
        <div class="card__body stack">
            <div class="input-group">
                <input class="input mono" id="api-token" value="<?= $this->e($token) ?>" readonly aria-label="<?= $this->t('API token') ?>">
                <button class="button button--primary" type="button" data-copy="api-token" data-copied="<?= $this->t('Copied') ?>">
                    <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
                </button>
            </div>
            <p class="text-sm muted"><?= $this->t('Copy it now: it is not shown again.') ?></p>
        </div>
    </section>
    <?php endif; ?>
    <section class="card">
    <form class="card__body form" method="post" action="<?= $this->url('/admin/tokens') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="grid grid--2">
            <div class="field">
                <label class="field__label" for="name"><?= $this->t('Token name') ?></label>
                <input class="input" id="name" name="name" required maxlength="100" autocomplete="off" placeholder="Zabbix"
                    value="<?= $this->e($value('name')) ?>"<?= $invalid('name') ?>>
                <?= $error('name') ?>
            </div>
            <div class="field">
                <label class="field__label" for="expires"><?= $this->t('Expires') ?></label>
                <input class="input" id="expires" name="expires" type="date" min="<?= gmdate('Y-m-d') ?>"
                    value="<?= $this->e($value('expires')) ?>"<?= $invalid('expires') ?>>
                <?= $error('expires') ?>
            </div>
        </div>
        <fieldset class="field">
            <legend class="field__label"><?= $this->t('Access') ?></legend>
            <?php foreach (\Dotify\Lumos\Auth\ApiTokens::SCOPES as $scope => $label) : ?>
            <label class="check"><input class="checkbox" type="checkbox" name="scopes[]" value="<?= $this->e($scope) ?>"<?=
                in_array($scope, $chosen, true) ? ' checked' : '' ?>> <?= $this->t($label) ?></label>
            <?php endforeach; ?>
            <?= $error('scopes') ?>
        </fieldset>
        <div class="cluster">
            <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Make a token') ?></button>
        </div>
    </form>
    </section>
    <?php if ($tokens === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No API tokens yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Token name') ?></th>
                    <th scope="col"><?= $this->t('Access') ?></th>
                    <th scope="col"><?= $this->t('Expires') ?></th>
                    <th scope="col"><?= $this->t('Last used') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tokens as $row) :
                    $expired = $row['expires_at'] !== null && $row['expires_at'] < $now;
                    ?>
                <tr>
                    <td>
                        <span class="table__primary"><?= $this->e($row['name']) ?></span>
                        <?php if ($row['revoked_at'] !== null) : ?>
                        <span class="badge badge--neutral"><?= $this->t('Revoked') ?></span>
                        <?php elseif ($expired) : ?>
                        <span class="badge badge--neutral"><?= $this->t('Expired') ?></span>
                        <?php endif; ?>
                        <?php if ($row['created_by'] !== null) : ?>
                        <span class="text-sm muted"><?= $this->e($row['created_by']) ?>, <?= $this->date($row['created_at']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= $this->e(implode(', ', array_map(
                        static fn (string $scope): string => $t->t(\Dotify\Lumos\Auth\ApiTokens::SCOPES[$scope] ?? $scope),
                        $row['scopes']
                    ))) ?></td>
                    <td><?= $row['expires_at'] === null ? $this->t('Never') : $this->date($row['expires_at']) ?></td>
                    <td><?= $row['last_used_at'] === null ? $this->t('Never') : $this->date($row['last_used_at']) ?></td>
                    <td>
                        <?php if ($row['revoked_at'] === null && !$expired) : ?>
                        <form method="post" action="<?= $this->url('/admin/tokens/' . $row['id'] . '/revoke') ?>"
                            data-confirm="<?= $this->t('Revoke this token? Programs that use it are refused at once.') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <button class="button button--ghost button--small" type="submit"><?= $this->t('Revoke') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
