<?php

declare(strict_types=1);

/**
 * The privacy policy in English, drafted by PrivacyController::policy() from what this site does. Each <h2> starts a
 * text block of the page; square brackets mark what the owner fills in. Its facts are those of privacy-pl.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $site
 * @var string $url
 * @var string $company
 * @var string $address
 * @var string $taxId
 * @var string $email
 * @var string $phone
 * @var bool $forms
 * @var bool $comments
 * @var bool $signedIn only people signed in may comment
 * @var bool $accounts
 * @var bool $stats the site's own statistics
 * @var bool $consent the cookie banner is shown
 * @var list<string> $statistics
 * @var list<string> $marketing
 * @var bool $background YouTube background videos
 * @var bool $videos
 * @var bool $maps
 * @var bool $backups
 * @var int $kept
 * @var bool $remote
 * @var int $months
 * @var int $days
 * @var string|null $today
 */
$or = fn (string $value, string $blank): string => $value !== '' ? $this->e($value) : $blank;
$after = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$email = $or($email, '[email address]');
?>
<p>This policy explains what personal data the website <?= $this->e($site) ?> (<?= $this->e($url) ?>) collects, why, how long we keep it and what your rights are. We follow Regulation (EU) 2016/679 of the European Parliament and of the Council (GDPR).</p>

<h2>Data controller</h2>
<p>The controller of your personal data is <?= $or($company, '[controller\'s name]') ?>, <?= $address !== '' ? nl2br($this->e($address), false) : '[address]' ?><?= $taxId !== '' ? ', tax ID ' . $this->e($taxId) : '' ?>.</p>
<p>For anything about your data, write to <?= $email ?><?= $phone !== '' ? ' or call ' . $this->e($phone) : '' ?>.</p>

<h2>Visiting the site</h2>
<p>When you open the site, the server reads your IP address and details of your browser. We record the IP address only when someone signs in and in the log of changes made in the admin, to protect the site from abuse (Article 6(1)(f) GDPR). IP addresses are deleted after <?= $after($days, 'day', 'days') ?>.</p>
<?php if ($stats) : ?>
<p>We count page visits without cookies. We do not record your IP address: for one day we tell visitors apart by a hash of the address and the browser, made with a key that changes every day, so no one can tell who it was. We keep only how many visits each page had on each day, and the name of the website a visitor came from.</p>
<?php endif; ?>
<?php if ($forms || $comments) : ?>
<p>To protect the site from spam, we keep a hash of the IP address of whoever sent <?= $forms && $comments ? 'a form or a comment' : ($forms ? 'a form' : 'a comment') ?> for one day, never the address itself.</p>
<?php endif; ?>

<?php if ($forms) : ?>
<h2>Forms</h2>
<p>When you send a form, we keep what you wrote in it and receive it by email. We use it to reply and to deal with your request (Article 6(1)(b) or (f) GDPR). Form messages are deleted from the site after <?= $after($months, 'month', 'months') ?>, and from our mailbox after [period].</p>
<?php endif; ?>

<?php if ($comments) : ?>
<h2>Comments</h2>
<p>When you comment, we keep your name, your email address and your comment. The comment and your name are shown once approved; your email address is never shown.<?= $signedIn ? ' Only people signed in may comment.' : '' ?> We keep it while it is on the site or until you ask us to remove it (Article 6(1)(f) GDPR).</p>
<?php endif; ?>

<?php if ($accounts) : ?>
<h2>Your account</h2>
<p>When you make an account, we keep your name, your email address, a hash of your password (we never know the password itself) and when you made the account and last signed in. We need them to run your account (Article 6(1)(b) GDPR) and keep them while you have it. An account not confirmed within 7 days is deleted.</p>
<?php endif; ?>

<?php if ($consent) : ?>
<h2>Cookie consent</h2>
<p>When you choose what you allow in the cookie banner, we keep a random number for your browser, your choice, the time and the version of the question. This is the proof of consent we must be able to show (Articles 7(1) and 6(1)(c) GDPR). We keep it for <?= $after($months, 'month', 'months') ?>.</p>
<?php endif; ?>

<?php if ($statistics !== [] || $marketing !== []) : ?>
<h2>Outside tools</h2>
<p>Only if you allow it, the site loads:</p>
<ul>
    <?php if ($statistics !== []) : ?><li>statistics tools: <?= $this->e(implode(', ', $statistics)) ?>, to see how the site is used;</li><?php endif; ?>
    <?php if ($marketing !== []) : ?><li>marketing tools: <?= $this->e(implode(', ', $marketing)) ?>, to measure how well our ads work and to show you ads that suit you.</li><?php endif; ?>
</ul>
<p>We rely on your consent (Article 6(1)(a) GDPR), which you may withdraw at any time. The providers of these tools may transfer data outside the European Economic Area, including to the USA, under the European Commission's decision on the EU-US Data Privacy Framework or standard contractual clauses.</p>
<?php endif; ?>

<?php if ($background || $videos || $maps) : ?>
<h2>Videos and maps</h2>
<?php if ($background) : ?>
<p>Some sections of the site have a YouTube video in the background, which loads with the page. Google then receives your IP address and details of your browser (Article 6(1)(f) GDPR).</p>
<?php endif; ?>
<?php if ($videos || $maps) : ?>
<p><?= $videos && $maps ? 'YouTube videos and Google maps load' : ($videos ? 'YouTube videos load' : 'Google maps load') ?> only when you click them. From then on, Google receives your IP address and details of your browser.</p>
<?php endif; ?>
<?php endif; ?>

<?php if ($backups) : ?>
<h2>Backups</h2>
<p>Once a day we back up the site, its database and uploaded files. The newest <?= $kept ?> backups are kept, so deleted data is gone from them after about <?= $kept ?> days.<?= $remote ? ' Backups are also copied to outside storage at [provider], where we keep them for [period].' : '' ?></p>
<?php endif; ?>

<h2>Who receives your data</h2>
<p>Only companies that help us run the site, and only on our instructions:</p>
<ul>
    <li>our hosting provider: [name];</li>
    <li>our email provider: [name]<?= $remote || $statistics !== [] || $marketing !== [] ? ';' : '.' ?></li>
    <?php if ($remote) : ?><li>our backup storage provider: [name]<?= $statistics !== [] || $marketing !== [] ? ';' : '.' ?></li><?php endif; ?>
    <?php if ($statistics !== [] || $marketing !== []) : ?><li>the providers of the tools above, if you allow them.</li><?php endif; ?>
</ul>
<p>We do not sell your data.</p>

<h2>Your rights</h2>
<p>You have the right:</p>
<ul>
    <li>to access your data and get a copy of it;</li>
    <li>to have it corrected;</li>
    <li>to have it erased;</li>
    <li>to restrict its processing;</li>
    <li>to data portability;</li>
    <li>to object to processing based on our legitimate interest;</li>
    <li>to withdraw consent at any time, without affecting what we did with it before.</li>
</ul>
<p>To use them, write to <?= $email ?>. We reply within a month. You may also complain to the President of the Personal Data Protection Office (Prezes Urzędu Ochrony Danych Osobowych, ul. Stawki 2, 00-193 Warszawa, Poland).</p>
<p>Giving us your data is voluntary, but without some of it we cannot, for example, reply to your message. We make no decisions about you based solely on automated processing.</p>

<h2>Cookies</h2>
<p>How the site uses cookies is described in the cookie policy.</p>
<p>Last updated: <?= $this->date($today, 'Y-m-d') ?>.</p>
