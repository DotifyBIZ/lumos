<?php

declare(strict_types=1);

/**
 * The addresses the admin answers to and the trusted proxies, one per line (SecurityController).
 *
 * @var \Dotify\Lumos\View $this
 * @var array{admin_addresses: string, trusted_proxies: string} $values
 * @var string $ip the address this request comes from
 * @var array<string, string> $errors
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Security')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Security') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/security') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="admin_addresses"><?= $this->t('Admin opens only from') ?></label>
                    <textarea class="input mono" id="admin_addresses" name="admin_addresses" rows="5" spellcheck="false"
                        placeholder="<?= $this->e($ip) ?>" title="<?= $this->t('IP addresses or ranges, one per line. Empty: any address.') ?>"<?=
                        $invalid('admin_addresses') ?>><?= $this->e($values['admin_addresses']) ?></textarea>
                    <?= $error('admin_addresses') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="trusted_proxies"><?= $this->t('Trusted proxies') ?></label>
                    <textarea class="input mono" id="trusted_proxies" name="trusted_proxies" rows="5" spellcheck="false"
                        placeholder="173.245.48.0/20" title="<?= $this->t('Proxies whose X-Forwarded-For is believed, one per line') ?>"<?=
                        $invalid('trusted_proxies') ?>><?= $this->e($values['trusted_proxies']) ?></textarea>
                    <?= $error('trusted_proxies') ?>
                </div>
            </div>
            <div class="cluster">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
</div>
