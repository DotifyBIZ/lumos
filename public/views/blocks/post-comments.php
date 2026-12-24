<?php

declare(strict_types=1);

/**
 * The comments of the post the view shares, in a post template, and the form for a new one: where the template puts
 * them, instead of below the text (SiteController). Nothing when the post takes none.
 *
 * @var \Dotify\Lumos\View $this
 */
$comments = $this->get('comments');
if ($comments instanceof \Closure) {
    echo $comments();
}
