<?php

declare(strict_types=1);

/**
 * Backups: the ones kept on the host, made daily or now, uploaded, restored, and copied off the host.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{name: string, size: int, time: int}> $backups the newest first
 * @var array<string, string> $errors already translated
 * @var array<string, string> $values the stored settings
 * @var array<string, mixed> $old
 * @var array<string, bool> $secrets whether each secret is stored
 * @var array{ran_at: string|null, started_by: string|null, error: string|null}|null $run the last daily backup
 * @var array{at: int, ok: bool, error: string|null, code: int}|null $copy the last copy off the host
 * @var bool $sftp whether the host can copy over SFTP
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Backups')]);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : ($values[$key] ?? '');
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$field = function (string $key, string $label, string $type = 'text', string $placeholder = '') use ($value, $invalid, $errors): string {
    return '<div class="field"><label class="field__label" for="' . $key . '">' . $this->e($label) . '</label>'
        . '<input class="input" id="' . $key . '" name="' . $key . '" type="' . $type . '" spellcheck="false"'
        . ' autocomplete="' . ($type === 'password' ? 'new-password' : 'off') . '"'
        . ($placeholder === '' ? '' : ' placeholder="' . $this->e($placeholder) . '"')
        . ' value="' . ($type === 'password' ? '' : $this->e($value($key))) . '"' . $invalid($key) . '>'
        . $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']) . '</div>';
};
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Backups') ?></h1>
    </div>
    <div class="page__actions">
        <form method="post" action="<?= $this->url('/admin/backups') ?>">
            <?= $this->insert('partials/csrf') ?>
            <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Back up now') ?></button>
        </form>
    </div>
</header>
<div class="page__body">
    <?php if ($run !== null && $run['error'] !== null) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->t('The last daily backup failed: %s', $run['error']) ?></p></div></div>
    <?php endif; ?>
    <?php if ($copy !== null && !$copy['ok']) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->t('The last copy failed: %s', $t->t((string) $copy['error']) . ($copy['code'] > 0 ? ' (HTTP ' . $copy['code'] . ')' : '')) ?></p></div></div>
    <?php endif; ?>
    <?php if ($backups === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No backups yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Made') ?></th>
                    <th scope="col"><?= $this->t('Size') ?></th>
                    <th scope="col"><?= $this->t('File') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($backups as $backup) : ?>
                <tr>
                    <td><?= $this->date(gmdate('Y-m-d H:i:s', $backup['time'])) ?></td>
                    <td class="nowrap"><?= $this->e(number_format($backup['size'] / 1048576, 1)) ?> MB</td>
                    <td class="muted"><?= $this->e($backup['name']) ?></td>
                    <td>
                        <div class="cluster">
                            <a class="button button--ghost button--small" href="<?= $this->url('/admin/backups/' . $backup['name']) ?>">
                                <?= $this->icon('arrow-down-tray', 'icon icon--sm') ?> <?= $this->t('Download') ?></a>
                            <form method="post" action="<?= $this->url('/admin/backups/' . $backup['name'] . '/restore') ?>"
                                data-confirm="<?= $this->t('Restore this backup? Everything made since is replaced; the site as it is now is backed up first.') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--ghost button--small" type="submit"><?= $this->icon('arrow-uturn-left', 'icon icon--sm') ?> <?= $this->t('Restore') ?></button>
                            </form>
                            <form method="post" action="<?= $this->url('/admin/backups/' . $backup['name'] . '/delete') ?>"
                                data-confirm="<?= $this->t('Delete this backup? This cannot be undone.') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Delete') ?>"
                                    title="<?= $this->t('Delete') ?>"><?= $this->icon('trash') ?></button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <form method="post" action="<?= $this->url('/admin/backups/upload') ?>" enctype="multipart/form-data">
        <?= $this->insert('partials/csrf') ?>
        <label class="visually-hidden" for="backup"><?= $this->t('Choose a backup') ?></label>
        <div class="input-group">
            <input class="input" id="backup" name="backup" type="file" required accept=".zip,application/zip">
            <button class="button button--secondary" type="submit"><?= $this->icon('arrow-up-tray', 'icon icon--sm') ?> <?= $this->t('Upload') ?></button>
        </div>
    </form>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/backups/remote') ?>">
            <?= $this->insert('partials/csrf') ?>
            <input type="hidden" name="daily" value="">
            <label class="check">
                <input class="switch" type="checkbox" name="daily" value="1"<?= $value('daily') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Back up every day') ?></span>
            </label>
            <div class="field">
                <label class="field__label" for="target"><?= $this->t('Copy each backup to') ?></label>
                <select class="select" id="target" name="target"<?= $invalid('target') ?>>
                    <?php foreach (['' => $t->t('Nowhere: keep it on this host only'), 's3' => 'S3', 'sftp' => 'SFTP', 'webdav' => 'WebDAV'] as $target => $label) : ?>
                    <?php $off = $target === 'sftp' && !$sftp; ?>
                    <option value="<?= $target ?>"<?= $value('target') === $target ? ' selected' : '' ?><?= $off ? ' disabled title="' . $this->e($t->t('Needs the PHP ssh2 extension')) . '"' : '' ?>><?= $this->e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <h2 class="card__title">S3</h2>
            <div class="grid grid--2">
                <?= $field('s3_endpoint', $t->t('Address'), 'url', 'https://s3.eu-central-1.amazonaws.com') ?>
                <?= $field('s3_region', $t->t('Region'), 'text', 'eu-central-1') ?>
                <?= $field('s3_bucket', $t->t('Bucket')) ?>
                <?= $field('s3_prefix', $t->t('Folder in the bucket')) ?>
                <?= $field('s3_key', $t->t('Access key')) ?>
                <?= $field('s3_secret', $t->t('Secret key'), 'password', $secrets['s3_secret'] ?? false ? '••••••••' : '') ?>
            </div>
            <h2 class="card__title">SFTP</h2>
            <div class="grid grid--2">
                <?= $field('sftp_host', $t->t('Server'), 'text', 'sftp.example.com') ?>
                <?= $field('sftp_port', $t->t('Port'), 'number', '22') ?>
                <?= $field('sftp_user', $t->t('User')) ?>
                <?= $field('sftp_password', $t->t('Password'), 'password', $secrets['sftp_password'] ?? false ? '••••••••' : '') ?>
                <?= $field('sftp_folder', $t->t('Folder')) ?>
                <?= $field('sftp_fingerprint', $t->t('Server key (SHA-1)')) ?>
            </div>
            <h2 class="card__title">WebDAV</h2>
            <div class="grid grid--2">
                <?= $field('webdav_url', $t->t('Folder address'), 'url', 'https://') ?>
                <?= $field('webdav_user', $t->t('User')) ?>
                <?= $field('webdav_password', $t->t('Password'), 'password', $secrets['webdav_password'] ?? false ? '••••••••' : '') ?>
            </div>
            <?= $field('keep', $t->t('Copies to keep'), 'number', '7') ?>
            <?php if ($copy !== null && $copy['ok']) : ?>
            <p class="muted"><?= $this->t('Last copy: %s', $this->date(gmdate('Y-m-d H:i:s', $copy['at']))) ?></p>
            <?php endif; ?>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
</div>
