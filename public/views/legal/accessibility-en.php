<?php

declare(strict_types=1);

/**
 * The accessibility statement in English, in the order the Polish act of 4 April 2019 on the digital accessibility
 * of public bodies' websites asks for, drafted by PrivacyController::policy(). Each <h2> starts a text block of the
 * page; square brackets mark what the owner fills in. Its facts are those of accessibility-pl.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $site
 * @var string $url
 * @var string $company
 * @var string $address
 * @var string $email
 * @var string $phone
 * @var string|null $published when the first page was published, UTC
 * @var string|null $today
 */
$or = fn (string $value, string $blank): string => $value !== '' ? $this->e($value) : $blank;
$company = $or($company, '[name of the body]');
$today = $this->date($today, 'Y-m-d');
?>
<p><?= $company ?> is committed to making its website accessible in accordance with the Act of 4 April 2019 on the digital accessibility of websites and mobile applications of public sector bodies. This accessibility statement applies to the website <?= $this->e($site) ?> (<?= $this->e($url) ?>).</p>
<ul>
    <li>Date the website was published: <?= $published !== null ? $this->date($published, 'Y-m-d') : '[YYYY-MM-DD]' ?>.</li>
    <li>Date of the last major update: [YYYY-MM-DD].</li>
</ul>

<h2>Compliance status</h2>
<p>This website is partially compliant with the Act of 4 April 2019 on the digital accessibility of websites and mobile applications of public sector bodies, due to the non-compliances or exemptions listed below.</p>
<p>Non-accessible content:</p>
<ul>
    <li>[content that does not meet the requirements, and why]</li>
</ul>
<p>Exemptions:</p>
<ul>
    <li>[for example, videos published before 23 September 2020, office files published before 23 September 2018, maps, third-party content]</li>
</ul>

<h2>Preparation of this statement</h2>
<ul>
    <li>Date the statement was prepared: <?= $today ?>.</li>
    <li>Date the statement was last reviewed: <?= $today ?>.</li>
</ul>
<p>This statement was prepared on the basis of a self-assessment by the public body.</p>

<h2>Keyboard shortcuts</h2>
<p>The website can be used with the standard keyboard shortcuts of your web browser.</p>

<h2>Feedback and contact information</h2>
<p>If you have trouble with the accessibility of this website, please contact us. The contact person is [full name]. You can also write to <?= $or($email, '[email address]') ?><?= $phone !== '' ? ' or call ' . $this->e($phone) : '' ?>. In the same way you can ask for information that is not accessible and request that the website be made accessible.</p>
<p>Everyone has the right to:</p>
<ul>
    <li>report a problem with the digital accessibility of the website or part of it,</li>
    <li>request that the website or part of it be made accessible,</li>
    <li>ask for information that is not accessible to be given in another, alternative form.</li>
</ul>
<p>A request must include:</p>
<ul>
    <li>the contact details of the person making it,</li>
    <li>the page or part of the page it concerns,</li>
    <li>a convenient form for the information, if the request is for information that is not accessible in an alternative form.</li>
</ul>
<p>We fulfil a request without delay, within 7 days of receiving it at the latest. If that is not possible, we say when it will be fulfilled, no later than 2 months from the request. If the website cannot be made accessible, we may offer another way to reach the information.</p>

<h2>Complaints</h2>
<p>If we refuse a request to make the website accessible or to give the information in an alternative form, you may complain about it. Once that procedure is over, you may also apply to the Commissioner for Human Rights (Rzecznik Praw Obywatelskich).</p>

<h2>Architectural accessibility</h2>
<p><?= $address !== '' ? nl2br($this->e($address), false) . ': ' : '' ?>[how accessible the building is: entrances, stairs and lifts, toilets, parking, induction loops, entry with an assistance dog, sign language interpreter].</p>
