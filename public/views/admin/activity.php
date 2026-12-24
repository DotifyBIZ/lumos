<?php

declare(strict_types=1);

/**
 * The activity log. Modules name their own actions; those without a label
 * here show their code.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, created_at: string, action: string, subject: string, ip: string, user: string|null, details: array<string, mixed>}> $entries
 * @var int $page
 * @var bool $hasMore
 * @var string $action the filter, an action or a prefix such as "user."
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Activity')]);
$t = $this->translator();
$labels = [
    'auth.signed_in' => $t->t('Signed in'),
    'auth.signed_out' => $t->t('Signed out'),
    'user.created' => $t->t('Invited a user'),
    'user.updated' => $t->t('Changed a user'),
    'user.deleted' => $t->t('Deleted a user'),
    'user.password_link_created' => $t->t('Made a sign-in link'),
    'user.password_set' => $t->t('Chose a password'),
    'user.password_changed' => $t->t('Changed their password'),
    'user.profile_changed' => $t->t('Changed their profile'),
    'user.totp_enabled' => $t->t('Turned on the authenticator app'),
    'user.totp_disabled' => $t->t('Turned off the authenticator app'),
    'user.passkey_added' => $t->t('Added a passkey'),
    'user.passkey_removed' => $t->t('Removed a passkey'),
    'user.recovery_codes_created' => $t->t('Made new recovery codes'),
    'user.two_factor_reset' => $t->t('Removed someone’s sign-in protection'),
    'user.session_ended' => $t->t('Signed out another browser'),
    'media.uploaded' => $t->t('Uploaded a file'),
    'media.deleted' => $t->t('Deleted a file'),
    'page.created' => $t->t('Added a page'),
    'post.created' => $t->t('Added a post'),
    'post.updated' => $t->t('Changed a post'),
    'post.published' => $t->t('Published a post'),
    'post.unpublished' => $t->t('Unpublished a post'),
    'post.deleted' => $t->t('Deleted a post'),
    'entry.created' => $t->t('Added an entry'),
    'entry.updated' => $t->t('Changed an entry'),
    'entry.published' => $t->t('Published an entry'),
    'entry.unpublished' => $t->t('Unpublished an entry'),
    'entry.translated' => $t->t('Linked a translation'),
    'entry.deleted' => $t->t('Deleted an entry'),
    'entry.submitted' => $t->t('Sent an entry for review'),
    'entry.approved' => $t->t('Approved a change to an entry'),
    'entry.rejected' => $t->t('Rejected a change to an entry'),
    'post.submitted' => $t->t('Sent a post for review'),
    'post.approved' => $t->t('Approved a change to a post'),
    'post.rejected' => $t->t('Rejected a change to a post'),
    'type.saved' => $t->t('Saved a content type'),
    'comment.approved' => $t->t('Approved a comment'),
    'comment.deleted' => $t->t('Deleted a comment'),
    'submission.deleted' => $t->t('Deleted a form submission'),
    'import.compared' => $t->t('Compared an imported page'),
    'redirect.added' => $t->t('Added a redirect'),
    'token.created' => $t->t('Made an API token'),
    'token.revoked' => $t->t('Revoked an API token'),
    'members.updated' => $t->t('Changed who may register'),
    'member.deleted' => $t->t('Deleted a visitor account'),
    'security.updated' => $t->t('Changed the security settings'),
    'stats.updated' => $t->t('Turned counting visits on or off'),
    'privacy.updated' => $t->t('Changed how long data is kept'),
    'privacy.exported' => $t->t('Exported a person\'s data'),
    'privacy.erased' => $t->t('Erased a person\'s data'),
    'nox.connected' => $t->t('Connected the site to Nox'),
    'nox.disconnected' => $t->t('Disconnected the site from Nox'),
    'nox.support_signed_in' => $t->t('Signed in as Dotify support'),
    'nox.update_failed' => $t->t('An update from Nox failed and was taken back'),
    'nox.rolled_back' => $t->t('Took back an update from Nox'),
    'consent.updated' => $t->t('Changed the cookie banner'),
    'consent.again' => $t->t('Asked every visitor again about cookies'),
    'search.synonyms' => $t->t('Changed the search synonyms'),
    'search.pinned' => $t->t('Pinned a search result'),
    'search.unpinned' => $t->t('Unpinned a search result'),
    'redirect.deleted' => $t->t('Deleted a redirect'),
    'term.renamed' => $t->t('Renamed a category or tag'),
    'term.merged' => $t->t('Merged a category or tag into another'),
    'term.deleted' => $t->t('Deleted a category or tag'),
    'type.deleted' => $t->t('Deleted a content type'),
    'page.updated' => $t->t('Changed a page'),
    'page.published' => $t->t('Published a page'),
    'page.unpublished' => $t->t('Unpublished a page'),
    'page.submitted' => $t->t('Sent a page for review'),
    'page.approved' => $t->t('Approved a change to a page'),
    'page.rejected' => $t->t('Rejected a change to a page'),
    'page.deleted' => $t->t('Deleted a page'),
    'role.created' => $t->t('Added a role'),
    'role.deleted' => $t->t('Deleted a role'),
    'role.permissions_changed' => $t->t('Changed what a role may do'),
    'menu.updated' => $t->t('Changed a menu'),
    'menu.created' => $t->t('Added a menu'),
    'menu.deleted' => $t->t('Deleted a menu'),
    'system.database_updated' => $t->t('Updated the database'),
    'settings.updated' => $t->t('Changed the site settings'),
    'mail.updated' => $t->t('Changed how mail is sent'),
    'mail.tested' => $t->t('Sent a test message'),
];
$filters = ['' => $t->t('Everything'), 'auth.' => $t->t('Signing in'), 'user.' => $t->t('Users'), 'role.' => $t->t('Roles'), 'page.' => $t->t('Pages'), 'settings.' => $t->t('Settings')];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Activity') ?></h1>
    </div>
    <form class="page__actions" method="get" action="<?= $this->url('/admin/activity') ?>">
        <label class="visually-hidden" for="action"><?= $this->t('Show') ?></label>
        <select class="select" id="action" name="action" data-autosubmit>
            <?php foreach ($filters as $value => $label) : ?>
            <option value="<?= $this->e($value) ?>"<?= $value === $action ? ' selected' : '' ?>><?= $this->e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="button button--secondary" type="submit"><?= $this->t('Show') ?></button></noscript>
    </form>
</header>
<?php if ($entries === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('Nothing here yet') ?></p>
</div>
<?php else : ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col" title="<?= $this->t('Site time zone') ?>"><?= $this->t('When') ?></th>
                <th scope="col"><?= $this->t('Who') ?></th>
                <th scope="col"><?= $this->t('What') ?></th>
                <th scope="col"><?= $this->t('Details') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($entries as $entry) : ?>
            <tr>
                <td class="text-sm"><?= $this->date($entry['created_at']) ?></td>
                <td>
                    <?= $entry['user'] === null ? '<span class="muted">' . $this->t('Nobody signed in') . '</span>' : $this->e($entry['user']) ?>
                    <span class="text-xs muted mono"><?= $this->e($entry['ip']) ?></span>
                </td>
                <td><?= $this->e($labels[$entry['action']] ?? $entry['action']) ?></td>
                <td class="text-sm">
                    <span class="mono"><?= $this->e($entry['subject']) ?></span>
                    <?php foreach ($entry['details'] as $key => $detail) :
                        if (!is_scalar($detail) || (string) $detail === '') {
                            continue;
                        }
                        ?>
                    <span class="muted"><?= $this->e((string) $key) ?>: <?= $this->e((string) $detail) ?></span>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<nav class="pagination" aria-label="<?= $this->t('Pages') ?>">
    <?php if ($page > 1) : ?>
    <a href="<?= $this->url('/admin/activity', array_filter(['action' => $action, 'page' => $page - 1])) ?>"><?= $this->icon('chevron-left', 'icon icon--sm') ?> <?= $this->t('Newer') ?></a>
    <?php endif; ?>
    <span aria-current="page"><?= $page ?></span>
    <?php if ($hasMore) : ?>
    <a href="<?= $this->url('/admin/activity', array_filter(['action' => $action, 'page' => $page + 1])) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right', 'icon icon--sm') ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>
