<?php

declare(strict_types=1);

/**
 * A headline whose words take turns; it shows the first until headline.js runs, and for visitors who ask for less
 * motion it stays so.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{before: string, words: list<string>, after: string, tag: string, effect: string, delay: int} $block
 */
$tag = in_array($block['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $block['tag'] : 'h2';
$words = $block['words'] === [] ? [''] : $block['words'];
$data = count($words) > 1
    ? ' data-l-words="' . $this->e((string) json_encode($words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '" data-l-effect="' . $this->e($block['effect'])
        . '" data-l-delay="' . $block['delay'] . '"'
    : '';
?>
<<?= $tag ?> class="l-headline__title"><?= $this->e($block['before']) ?> <span class="l-headline__words"<?= $data ?>><?= $this->e($words[0]) ?></span> <?= $this->e($block['after']) ?></<?= $tag ?>>
