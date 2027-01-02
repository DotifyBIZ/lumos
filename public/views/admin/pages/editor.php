<?php

declare(strict_types=1);

/**
 * The page editor: the settings on the left, the page in a frame on the
 * right. assets/editor.js draws the panel from the JSON below and keeps the
 * page's layout; the server draws the page.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var array<string, mixed> $config
 * @var string $language the page's language code, when the site has more than one
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$t = $this->translator();
$isTemplate = $entry->type === 'template';
$theme = $app->request()->cookies['lumos_theme'] ?? '';
$strings = [
    'types' => [
        'section' => $t->t('Section'),
        'inner' => $t->t('Inner section'),
        'column' => $t->t('Column'),
        'container' => $t->t('Container'),
        'heading' => $t->t('Heading'),
        'text' => $t->t('Text'),
        'image' => $t->t('Image'),
        'button' => $t->t('Button'),
        'spacer' => $t->t('Spacer'),
        'divider' => $t->t('Divider'),
        'counter' => $t->t('Counter'),
        'html' => $t->t('HTML code'),
        'posts' => $t->t('Posts'),
        'menu' => $t->t('Menu'),
        'site-logo' => $t->t('Site logo'),
        'languages' => $t->t('Language switcher'),
        'account' => $t->t('Visitor account'),
        'anchor' => $t->t('Anchor'),
        'social' => $t->t('Social icons'),
        'contact' => $t->t('Contact detail'),
        'icon' => $t->t('Icon'),
        'icon-box' => $t->t('Icon box'),
        'image-box' => $t->t('Image box'),
        'icon-list' => $t->t('Icon list'),
        'call-to-action' => $t->t('Call to action'),
        'gallery' => $t->t('Gallery'),
        'carousel' => $t->t('Carousel'),
        'video' => $t->t('Video'),
        'lottie' => $t->t('Animation'),
        'share' => $t->t('Share buttons'),
        'map' => $t->t('Map'),
        'pricing' => $t->t('Pricing table'),
        'calendar' => $t->t('Calendar'),
        'headline' => $t->t('Animated headline'),
        'accordion' => $t->t('Accordion'),
        'tabs' => $t->t('Tabs'),
        'form' => $t->t('Form'),
        'search' => $t->t('Search'),
        'toc' => $t->t('Table of contents'),
        'sitemap' => $t->t('Sitemap'),
        'post-title' => $t->t('Post title'),
        'post-content' => $t->t('Post text'),
        'post-image' => $t->t('Main image'),
        'post-excerpt' => $t->t('Summary'),
        'post-date' => $t->t('Date'),
        'post-terms' => $t->t('Categories and tags'),
        'post-author' => $t->t('Author'),
        'post-comments' => $t->t('Comments'),
        'post-info' => $t->t('Post details'),
        'post-navigation' => $t->t('Previous and next post'),
        'module' => $t->t('Module'),
        'missing' => $t->t('Not converted yet'),
        'synced' => $t->t('Synced section'),
    ],
    'layouts' => array_map(static fn (int $count): string => $t->plural('A section with %d column', 'A section with %d columns', $count, $count), [1, 2, 3, 4]),
    'containers' => [
        $t->t('A container'),
        ...array_map(static fn (int $count): string => $t->plural('A row of %d container', 'A row of %d containers', $count, $count), [2, 3, 4]),
    ],
    'devices' => ['desktop' => $t->t('Desktop'), 'tablet' => $t->t('Tablet'), 'mobile' => $t->t('Mobile')],
    'props' => [
        'align' => $t->t('Alignment'),
        'backgroundColor' => $t->t('Background colour'),
        'backgroundImage' => $t->t('Background image'),
        'backgroundPosition' => $t->t('Background position'),
        'backgroundSize' => $t->t('Background size'),
        'color' => $t->t('Colour'),
        'dropdownBackground' => $t->t('Dropdown background'),
        'columnGap' => $t->t('Space between columns'),
        'contentWidth' => $t->t('Content width'),
        'fontSize' => $t->t('Font size'),
        'fontWeight' => $t->t('Font weight'),
        'gap' => $t->t('Space around'),
        'height' => $t->t('Height'),
        'hoverBackgroundColor' => $t->t('Background colour on hover'),
        'hoverIconColor' => $t->t('Icon colour on hover'),
        'hoverTextColor' => $t->t('Text colour on hover'),
        'iconColor' => $t->t('Icon colour'),
        'iconSize' => $t->t('Icon size'),
        'imageWidth' => $t->t('Image width'),
        'letterSpacing' => $t->t('Letter spacing'),
        'lineHeight' => $t->t('Line height'),
        'lineStyle' => $t->t('Line style'),
        'lineWidth' => $t->t('Line thickness'),
        'margin' => $t->t('Margin'),
        'maxWidth' => $t->t('Maximum width'),
        'minHeight' => $t->t('Minimum height'),
        'numberColor' => $t->t('Number colour'),
        'numberSize' => $t->t('Number size'),
        'numberWeight' => $t->t('Number weight'),
        'opacity' => $t->t('Opacity'),
        'padding' => $t->t('Padding'),
        'radius' => $t->t('Corner rounding'),
        'spacing' => $t->t('Space between icons'),
        'textColor' => $t->t('Text colour'),
        'bioColor' => $t->t('Bio colour'),
        'currentColor' => $t->t('Current language colour'),
        'linkColor' => $t->t('Link colour'),
        'textGap' => $t->t('Space to the text'),
        'itemGap' => $t->t('Space between items'),
        'imageHeight' => $t->t('Image height'),
        'buttonColor' => $t->t('Button colour'),
        'buttonTextColor' => $t->t('Button text colour'),
        'priceColor' => $t->t('Price colour'),
        'ribbonColor' => $t->t('Ribbon colour'),
        'columns' => $t->t('Columns'),
        'borderColor' => $t->t('Border colour'),
        'activeColor' => $t->t('Chosen tab colour'),
        'imageShape' => $t->t('Image shape'),
        'aspectRatio' => $t->t('Aspect ratio'),
        'arrowSize' => $t->t('Arrow size'),
        'arrowColor' => $t->t('Arrow colour'),
        'slidesShown' => $t->t('Images in view'),
        'dotColor' => $t->t('Dot colour'),
        'hoverArrowColor' => $t->t('Arrow colour on hover'),
        'labelColor' => $t->t('Label colour'),
        'lineColor' => $t->t('Line colour'),
        'textSize' => $t->t('Text size'),
        'textTransform' => $t->t('Letter case'),
        'titleColor' => $t->t('Title colour'),
        'badgeColor' => $t->t('Category colour'),
        'titleSize' => $t->t('Title size'),
        'toggleColor' => $t->t('Menu button colour'),
        'verticalAlign' => $t->t('Vertical alignment'),
        'width' => $t->t('Width'),
        'zIndex' => $t->t('Stacking order (z-index)'),
        'animation' => $t->t('Entrance animation'),
        'direction' => $t->t('Direction'),
        'wrap' => $t->t('Wrapping'),
        'justify' => $t->t('Spread along'),
        'alignItems' => $t->t('Align across'),
        'gridColumns' => $t->t('Grid columns'),
        'flexSize' => $t->t('Size in a row'),
        'animationSpeed' => $t->t('Animation speed'),
        'animationDelay' => $t->t('Animation delay'),
    ],
    'values' => [
        'left' => $t->t('Left'),
        'center' => $t->t('Centre'),
        'right' => $t->t('Right'),
        'justify' => $t->t('Justified'),
        'row' => $t->t('Side by side'),
        'column' => $t->t('Stacked'),
        'rowReverse' => $t->t('Side by side, reversed'),
        'columnReverse' => $t->t('Stacked, reversed'),
        'noWrap' => $t->t('One line'),
        'wrap' => $t->t('Wrap onto more lines'),
        'start' => $t->t('Start'),
        'end' => $t->t('End'),
        'spaceBetween' => $t->t('Space between'),
        'spaceAround' => $t->t('Space around each'),
        'spaceEvenly' => $t->t('Space evenly'),
        'keep' => $t->t('Keep its width'),
        'grow' => $t->t('Fill the space'),
        'top' => $t->t('Top'),
        'middle' => $t->t('Middle'),
        'bottom' => $t->t('Bottom'),
        'stretch' => $t->t('Stretch'),
        'auto' => $t->t('Original size'),
        'cover' => $t->t('Fill'),
        'contain' => $t->t('Fit'),
        'normal' => $t->t('Normal'),
        'bold' => $t->t('Bold'),
        'none' => $t->t('None'),
        'slow' => $t->t('Slow'),
        'fast' => $t->t('Fast'),
        'l-fade-in' => $t->t('Fade in'),
        'l-fade-in-up' => $t->t('Fade in from below'),
        'l-fade-in-down' => $t->t('Fade in from above'),
        'l-fade-in-left' => $t->t('Fade in from the left'),
        'l-fade-in-right' => $t->t('Fade in from the right'),
        'l-zoom-in' => $t->t('Zoom in'),
        'l-slide-in-up' => $t->t('Slide in from below'),
        'l-slide-in-down' => $t->t('Slide in from above'),
        'l-slide-in-left' => $t->t('Slide in from the left'),
        'l-slide-in-right' => $t->t('Slide in from the right'),
        'l-bounce-in' => $t->t('Bounce in'),
        'uppercase' => $t->t('Upper case'),
        'lowercase' => $t->t('Lower case'),
        'capitalize' => $t->t('Capitalised words'),
        'solid' => $t->t('Solid'),
        'double' => $t->t('Double'),
        'dotted' => $t->t('Dotted'),
        'dashed' => $t->t('Dashed'),
        'groove' => $t->t('Grooved'),
        'top left' => $t->t('Top left'),
        'top center' => $t->t('Top centre'),
        'top right' => $t->t('Top right'),
        'center left' => $t->t('Centre left'),
        'center center' => $t->t('Centre'),
        'center right' => $t->t('Centre right'),
        'bottom left' => $t->t('Bottom left'),
        'bottom center' => $t->t('Bottom centre'),
        'bottom right' => $t->t('Bottom right'),
    ],
    'sides' => [$t->t('Top'), $t->t('Right'), $t->t('Bottom'), $t->t('Left')],
    'separators' => [$t->t('None'), $t->t('Comma'), $t->t('Full stop'), $t->t('Space'), $t->t('Apostrophe')],
    'addColumn' => $t->t('Add a column'),
    'addHere' => $t->t('Add a widget here'),
    'addSection' => $t->t('Add a section'),
    'addContainer' => $t->t('Add a container'),
    'syncedSections' => $t->t('Synced sections'),
    'readySections' => $t->t('Ready sections'),
    'saveSynced' => $t->t('Save as synced section'),
    'syncedSaved' => $t->t('Saved as a synced section.'),
    'editSynced' => $t->t('Edit synced section'),
    'detach' => $t->t('Detach'),
    'detachHint' => $t->t('Keep a plain copy that no longer changes with it'),
    'address' => $t->t('Address'),
    'frame' => $t->t('Layout'),
    'frameTheme' => $t->t('In the theme\'s column'),
    'frameFull' => $t->t('Full width'),
    'frameCanvas' => $t->t('Full width, without header and footer'),
    'showTitle' => $t->t('Show the title'),
    'membersOnly' => $t->t('Only for signed-in visitors'),
    'publishOn' => $t->t('Publish on'),
    'publishOnHint' => $t->t('A draft goes live at this time'),
    'unpublishOn' => $t->t('Unpublish on'),
    'unpublishOnHint' => $t->t('A live entry goes back to draft at this time'),
    'search' => $t->t('Search engines'),
    'searchTitle' => $t->t('Search title'),
    'searchDescription' => $t->t('Description'),
    'socialImage' => $t->t('Image for link previews'),
    'noindex' => $t->t('Hide from search engines'),
    'keyword' => $t->t('Focus keyword'),
    'checks' => [
        'title' => $t->t('In the search title'),
        'description' => $t->t('In the description'),
        'address' => $t->t('In the address'),
        'intro' => $t->t('In the first paragraph'),
        'headings' => $t->t('In a subheading'),
        'density' => $t->t('Used often enough, not too often'),
        'length' => $t->t('At least 300 words of text'),
    ],
    'addressHint' => $t->t('Letters, digits and hyphens; empty: made from the title'),
    'alt' => $t->t('Description for people who cannot see the image'),
    'bold' => $t->t('Bold'),
    'bulletList' => $t->t('Bulleted list'),
    'change' => $t->t('Change'),
    'choose' => $t->t('Choose an image'),
    'chooseAnimation' => $t->t('Choose an animation'),
    'noAnimations' => $t->t('No animations yet. Upload them in the media library.'),
    'animationAlt' => $t->t('Description for people who cannot see the animation'),
    'repeat' => $t->t('Repeat'),
    'clear' => $t->t('Clear'),
    'close' => $t->t('Close'),
    'containerHint' => $t->t('Add widgets and containers from the Widgets tab: they go into the selected container.'),
    'columnHint' => $t->t('Add widgets from the Widgets tab: they go into the selected column.'),
    'counterTitle' => $t->t('Title'),
    'current' => $t->t('current'),
    'default' => $t->t('Default'),
    'designNote' => $t->t('Styles and layout settings need the Design permission.'),
    'draft' => $t->t('Draft'),
    'editing' => $t->t('Editing: %s'),
    'clash' => $t->t('Changed on both sides: theirs is kept'),
    'merged' => $t->t('Saved, together with changes someone else saved meanwhile.'),
    'yours' => $t->t('%s: you had “%s”.'),
    'alsoEditing' => $t->t('Also editing this page: %s. You see each other\'s changes as you make them.'),
    'duplicate' => $t->t('Duplicate'),
    'duration' => $t->t('Counting time in milliseconds'),
    'editOnPage' => $t->t('Click the text on the page to change it.'),
    'emptyPage' => $t->t('This page is empty. Click here to add a section.'),
    'end' => $t->t('Final number'),
    'failed' => $t->t('This did not work. Try again.'),
    'formatting' => $t->t('Formatting'),
    'hideOn' => $t->t('Hide on'),
    'html' => $t->t('HTML code'),
    'htmlLocked' => $t->t('Only people allowed to add raw HTML can change this block.'),
    'inherited' => $t->t('As on %s'),
    'italic' => $t->t('Italic'),
    'label' => $t->t('Label'),
    'link' => $t->t('Link'),
    'linkHint' => $t->t('https://… or /contact'),
    'linkPrompt' => $t->t('Link address'),
    'loading' => $t->t('Loading…'),
    'moveDown' => $t->t('Move down'),
    'moveUp' => $t->t('Move up'),
    'newButton' => $t->t('Click here'),
    'newCounter' => $t->t('Happy clients'),
    'newHeading' => $t->t('Your heading'),
    'newForm' => $t->t('Contact form'),
    'formName' => $t->t('Form name'),
    'formFields' => [
        'name' => $t->t('Your name'), 'email' => $t->t('Email'), 'message' => $t->t('Message'), 'new' => $t->t('New field'),
    ],
    'fieldTypes' => [
        'text' => $t->t('Text'), 'email' => $t->t('Email'), 'tel' => $t->t('Phone'), 'url' => $t->t('Web address'),
        'number' => $t->t('Number'), 'date' => $t->t('Date'), 'textarea' => $t->t('Message'), 'select' => $t->t('List'),
        'radio' => $t->t('One of the options'), 'checkbox' => $t->t('Any of the options'), 'acceptance' => $t->t('Consent'),
    ],
    'fieldLabel' => $t->t('Label'),
    'fieldType' => $t->t('Field type'),
    'placeholder' => $t->t('Placeholder'),
    'requiredField' => $t->t('Required'),
    'fieldOptions' => $t->t('Options, one per line'),
    'addField' => $t->t('Add a field'),
    'buttonLabel' => $t->t('Button label'),
    'headingLevels' => $t->t('Heading levels'),
    'liveResults' => $t->t('Show results while typing'),
    'successMessage' => $t->t('Message once sent'),
    'sendTo' => $t->t('Send to'),
    'sendToHint' => $t->t('Addresses separated by commas; empty: the site’s contact address'),
    'emailSubject' => $t->t('Email subject'),
    'showLabels' => $t->t('Show labels'),
    'markRequired' => $t->t('Mark required fields'),
    'redirectAfter' => $t->t('Go to once sent'),
    'newText' => $t->t('Write your text here.'),
    'noHistory' => $t->t('No saved versions yet.'),
    'awaitingReview' => $t->t('Awaiting review'),
    'sentBy' => $t->t('Sent by %s'),
    'sendForReview' => $t->t('Send for review'),
    'sentMessage' => $t->t('Sent for review.'),
    'approvedMessage' => $t->t('Approved: the change is saved.'),
    'rejectedMessage' => $t->t('Rejected: the page is as it was.'),
    'noDifferences' => $t->t('No differences.'),
    'now' => $t->t('Now'),
    'thatVersion' => $t->t('That version'),
    'styleChanged' => $t->t('Style changed'),
    'changes' => ['added' => $t->t('Added'), 'removed' => $t->t('Removed'), 'changed' => $t->t('Changed')],
    'noImages' => $t->t('No images yet. Upload them in the media library.'),
    'noNesting' => $t->t('An inner section cannot go inside another inner section.'),
    'noParent' => $t->t('None: a top-level page'),
    'numberList' => $t->t('Numbered list'),
    'postContentOnly' => $t->t('Post content only'),
    'offline' => $t->t('The server could not be reached. Check the connection and try again.'),
    'parent' => $t->t('Parent page'),
    'translations' => $t->t('Translations'),
    'translationSaved' => $t->t('The translation is linked.'),
    'path' => $t->t('Where the selected part is'),
    'postCount' => $t->t('Number of posts'),
    'postCategory' => $t->t('Category'),
    'leaveOut' => $t->t('Leave out'),
    'listOf' => $t->t('List'),
    'postsKind' => $t->t('Posts'),
    'postOrder' => $t->t('Order'),
    'postOrders' => ['newest' => $t->t('Newest first'), 'oldest' => $t->t('Oldest first'), 'title' => $t->t('By title'), 'random' => $t->t('Random')],
    'caption' => $t->t('Caption'),
    'allCategories' => $t->t('All categories'),
    'looks' => ['plain' => $t->t('Plain'), 'card' => $t->t('Card')],
    'layout' => $t->t('Layout'),
    'postLayouts' => ['grid' => $t->t('Grid'), 'featured' => $t->t('Featured')],
    'showImage' => $t->t('Show the image'),
    'showDate' => $t->t('Show the date'),
    'dateFormat' => $t->t('Date'),
    'dateFormats' => ['short' => '6.10.2025', 'long' => $t->t('6 October 2025'), 'iso' => '2025-10-06'],
    'showAuthor' => $t->t('Show the author'),
    'showBadge' => $t->t('Show the category on the image'),
    'showExcerpt' => $t->t('Show the summary'),
    'readMore' => $t->t('Read more label'),
    'anchorName' => $t->t('Anchor name'),
    'anchorHint' => $t->t('Letters, digits, _ and -; a link to #name scrolls here'),
    'network' => $t->t('Network'),
    'networks' => [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
        'email' => $t->t('Email'), 'phone' => $t->t('Phone'), 'link' => $t->t('Link'),
    ],
    'addIcon' => $t->t('Add an icon'),
    'addList' => $t->t('Add a list'),
    'columns' => $t->t('Columns'),
    'showEmpty' => $t->t('Show empty ones too'),
    'sitemapSources' => ['page' => $t->t('Pages'), 'post' => $t->t('Posts'), 'category' => $t->t('Categories'), 'tag' => $t->t('Tags')],
    'sitemapOrders' => ['newest' => $t->t('Newest first'), 'oldest' => $t->t('Oldest first'), 'az' => $t->t('A to Z'), 'za' => $t->t('Z to A')],
    'siteProfiles' => $t->t('The site’s profiles'),
    'siteProfilesHint' => $t->t('Set once in Settings, the same everywhere'),
    'detail' => $t->t('Detail'),
    'contactFields' => [
        'phone' => $t->t('Phone'), 'email' => $t->t('Email'), 'address' => $t->t('Address'),
        'company' => $t->t('Company name'), 'tax_id' => $t->t('Tax ID'),
    ],
    'addItem' => $t->t('Add an item'),
    'newItem' => $t->t('List item'),
    'addEvent' => $t->t('Add an event'),
    'newEvent' => $t->t('Event'),
    'allDay' => $t->t('All day'),
    'starts' => $t->t('Starts'),
    'ends' => $t->t('Ends'),
    'eventText' => $t->t('Description'),
    'clickable' => $t->t('Clickable'),
    'wholeBox' => $t->t('The whole box'),
    'look' => $t->t('Look'),
    'imageAndText' => $t->t('Image and text'),
    'textOnImage' => $t->t('Text on the image'),
    'ribbon' => $t->t('Ribbon'),
    'zoom' => $t->t('Zoom the image on hover'),
    'addImage' => $t->t('Add an image'),
    'oneOpen' => $t->t('One open at a time'),
    'firstOpen' => $t->t('First item open'),
    'iconClosed' => $t->t('Icon when closed'),
    'iconOpen' => $t->t('Icon when open'),
    'iconPosition' => $t->t('Icon position'),
    'plainTag' => $t->t('Plain text'),
    'sticky' => $t->t('Sticky'),
    'backgroundVideo' => $t->t('YouTube video in the background'),
    'youtubeLink' => $t->t('YouTube link'),
    'cover' => $t->t('Cover image'),
    'shareTo' => $t->t('Share to'),
    'shares' => ['facebook' => 'Facebook', 'x' => 'X', 'linkedin' => 'LinkedIn', 'email' => $t->t('Email'), 'print' => $t->t('Print')],
    'showNames' => $t->t('Show names'),
    'mapAddress' => $t->t('Address'),
    'mapZoom' => $t->t('Zoom'),
    'price' => $t->t('Price'),
    'salePrice' => $t->t('Sale price'),
    'currency' => $t->t('Currency'),
    'currencyAfter' => $t->t('Currency after the price'),
    'period' => $t->t('Period'),
    'notIncluded' => $t->t('Not included'),
    'textAfter' => $t->t('Text after'),
    'headlineWords' => $t->t('Words, one per line'),
    'effect' => $t->t('Effect'),
    'effects' => ['typing' => $t->t('Typing'), 'fade' => $t->t('Fade')],
    'pause' => $t->t('Pause in milliseconds'),
    'stickNone' => $t->t('No'),
    'stickTop' => $t->t('At the top of the window'),
    'stickBottom' => $t->t('At the bottom of the window'),
    'lightbox' => $t->t('Open images large on click'),
    'facts' => [
        'author' => $t->t('Author'), 'date' => $t->t('Date'), 'time' => $t->t('Time'), 'category' => $t->t('Categories'),
        'tag' => $t->t('Tags'), 'custom' => $t->t('Own text'),
    ],
    'shows' => $t->t('What it shows'),
    'textBefore' => $t->t('Text before'),
    'previousPost' => $t->t('Previous post'),
    'nextPost' => $t->t('Next post'),
    'showTitles' => $t->t('Show post titles'),
    'showArrows' => $t->t('Show arrows'),
    'showDots' => $t->t('Show dots'),
    'autoplay' => $t->t('Slide on its own'),
    'loop' => $t->t('Start again after the last'),
    'sameCategory' => $t->t('Only posts in the same category'),
    'chooseIcon' => $t->t('Choose an icon'),
    'noIcon' => $t->t('No icon'),
    'uploadedIcon' => $t->t('SVG from the media library'),
    'svgOnly' => $t->t('Choose an SVG file for an icon.'),
    'position' => $t->t('Position'),
    'chooseMenu' => $t->t('Choose a menu'),
    'noMenus' => $t->t('Add a menu in Menus first.'),
    'menuLayout' => $t->t('Direction'),
    'horizontal' => $t->t('Side by side'),
    'vertical' => $t->t('One below another'),
    'titlesAbove' => $t->t('Titles above'),
    'titlesBeside' => $t->t('Titles beside'),
    'fold' => $t->t('Fold into a button'),
    'foldTablet' => $t->t('On tablets and phones'),
    'foldMobile' => $t->t('On phones'),
    'foldNever' => $t->t('Never'),
    'prefix' => $t->t('Before the number'),
    'previewFailed' => $t->t('The preview could not be loaded. Save the page and reload the editor.'),
    'postImage' => $t->t('Post image'),
    'publish' => $t->t('Publish'),
    'published' => $t->t('Published'),
    'publishedMessage' => $isTemplate ? $t->t('The template is published: posts are drawn with it.') : $t->t('The page is published.'),
    'remove' => $t->t('Delete'),
    'restored' => $t->t('The saved version is in the editor. Save to keep it.'),
    'copyFrom' => $t->t('You have unsaved changes from %s.'),
    'copyChanged' => $t->t('Saved again since then: restoring merges your changes in.'),
    'copyRestored' => $t->t('Your unsaved changes are back. Save to keep them.'),
    'copyRestore' => $t->t('Restore'),
    'copyDiscard' => $t->t('Discard'),
    'save' => $t->t('Save'),
    'saved' => $t->t('Saved'),
    'savedMessage' => $isTemplate ? $t->t('The template is saved.') : $t->t('The page is saved.'),
    'separator' => $t->t('Thousands separator'),
    'someone' => $t->t('Someone'),
    'stale' => $t->t('Someone else saved this page since it was opened here. Saving merges your changes with theirs.'),
    'start' => $t->t('Starting number'),
    'suffix' => $t->t('After the number'),
    'tabAdvanced' => $t->t('Advanced'),
    'tabContent' => $t->t('Contents'),
    'tabHistory' => $t->t('History'),
    'tabPage' => $isTemplate ? $t->t('Template settings') : $t->t('Page settings'),
    'tabStyle' => $t->t('Style'),
    'tabWidgets' => $t->t('Widgets'),
    'tag' => $t->t('HTML tag'),
    'title' => $t->t('Title'),
    'tooManyColumns' => $t->t('A section has at most 10 columns.'),
    'treeEmpty' => $t->t('Nothing on the page yet.'),
    'unit' => $t->t('Unit'),
    'unpublish' => $t->t('Unpublish'),
    'unpublishedMessage' => $isTemplate ? $t->t('The template is a draft again: posts are drawn as before.')
        : $t->t('The page is a draft again: visitors no longer see it.'),
    'untitled' => $t->t('Untitled'),
    'widgets' => $t->t('Widgets'),
];
$data = $config + [
    'strings' => $strings,
    // The menus a menu block can show: the theme's places and the site's own.
    'menus' => (object) $app->menus()->all($app->root . '/themes/' . $app->theme(), $t->locale()),
    'icons' => html_entity_decode($this->asset('assets/icons.svg'), ENT_QUOTES | ENT_HTML5),
    // The icons blocks draw, and their names for the icon picker.
    'blockIcons' => html_entity_decode($this->asset('assets/blocks/icons.svg'), ENT_QUOTES | ENT_HTML5),
    'iconNames' => \Dotify\Lumos\Content\Icons::names(),
    // The categories a posts block can list, in the page's language.
    'categories' => array_map(static fn (array $term): array => [$term['id'], $term['name']], $app->terms()->all('category', $entry->locale)),
    // A posts block lists posts or a content type's entries.
    'contentTypes' => array_map(
        static fn (array $type): array => [$type['key'], $type['plural']],
        array_values(\Dotify\Lumos\Content\Types::all($app->settings())),
    ),
    'base' => $app->request()->basePath,
    // What the modules turned on can draw in a page: list<array{module: string, label: string, icon?: string, items: list<array{string, string}>}>.
    'moduleBlocks' => $app->events->filter('module.blocks', []),
];
?>
<!doctype html>
<html lang="<?= $this->e($t->locale()) ?>"<?= in_array($theme, ['light', 'dark'], true) ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= $this->e($app->csrf()->token()) ?>">
    <title><?= $this->e($entry->title) ?> · <?= $this->t('Page editor') ?></title>
    <link rel="stylesheet" href="<?= $this->asset('assets/lumos.css') ?>">
    <link rel="stylesheet" href="<?= $this->asset('assets/editor.css') ?>">
    <script src="<?= $this->asset('assets/editor.js') ?>" defer></script>
</head>
<body class="admin ed">
<header class="ed__bar">
    <?php if ($isTemplate) : ?>
    <a class="button button--ghost button--small" href="<?= $this->url('/admin/posts') ?>"><?= $this->icon('arrow-left') ?> <?= $this->t('Posts') ?></a>
    <?php else : ?>
    <a class="button button--ghost button--small" href="<?= $this->url('/admin/pages') ?>"><?= $this->icon('arrow-left') ?> <?= $this->t('Pages') ?></a>
    <?php endif; ?>
    <span class="ed__name" data-ed-name><?= $this->e($entry->title) ?></span>
    <span class="badge" data-ed-status></span>
    <?php if ($language !== '') : ?><span class="badge badge--neutral"><?= $this->e($language) ?></span><?php endif; ?>
    <span class="badge badge--warning" data-ed-editors hidden></span>
    <div class="ed__devices" role="group" aria-label="<?= $this->t('Device') ?>">
        <?php foreach (['desktop' => 'computer-desktop', 'tablet' => 'device-tablet', 'mobile' => 'device-phone-mobile'] as $device => $icon) : ?>
        <button class="button button--ghost button--small button--icon" type="button" data-ed-device="<?= $device ?>"
            aria-pressed="<?= $device === 'desktop' ? 'true' : 'false' ?>" aria-label="<?= $this->e($strings['devices'][$device]) ?>"
            title="<?= $this->e($strings['devices'][$device]) ?>"><?= $this->icon($icon) ?></button>
        <?php endforeach; ?>
    </div>
    <div class="ed__actions">
        <button class="button button--ghost button--small button--icon" type="button" data-ed-undo aria-label="<?= $this->t('Undo') ?>" title="<?= $this->t('Undo') ?>"><?= $this->icon('arrow-uturn-left') ?></button>
        <button class="button button--ghost button--small button--icon" type="button" data-ed-redo aria-label="<?= $this->t('Redo') ?>" title="<?= $this->t('Redo') ?>"><?= $this->icon('arrow-uturn-right') ?></button>
        <button class="button button--ghost button--small" type="button" data-ed-preview aria-pressed="false"><?= $this->icon('eye') ?> <span class="ed__label"><?= $this->t('Preview') ?></span></button>
        <button class="button button--secondary button--small" type="button" data-ed-save><?= $this->t('Save') ?></button>
        <?php if ($config['can']['publish'] ?? false) : ?>
        <button class="button button--secondary button--small" type="button" data-ed-reject hidden><?= $this->t('Reject') ?></button>
        <button class="button button--primary button--small" type="button" data-ed-approve hidden><?= $this->t('Approve') ?></button>
        <?php endif; ?>
        <?php if (($config['can']['publish'] ?? false) || ($config['review']['on'] ?? false)) : ?>
        <button class="button button--primary button--small" type="button" data-ed-publish><?= $this->t('Publish') ?></button>
        <?php endif; ?>
    </div>
</header>
<aside class="ed__panel" aria-label="<?= $this->t('Settings') ?>">
    <div class="ed__body" data-ed-panel></div>
    <details class="ed__structure" open>
        <summary class="ed__heading"><?= $this->t('Structure') ?></summary>
        <ul class="ed__tree" data-ed-tree></ul>
    </details>
</aside>
<main class="ed__stage" data-ed-stage>
    <div class="ed__wrap" data-ed-wrap>
        <iframe class="ed__frame" src="<?= $this->e((string) ($config['urls']['preview'] ?? '')) ?>" title="<?= $this->t('The page as visitors will see it') ?>" data-ed-frame></iframe>
    </div>
</main>
<dialog class="dialog ed__media" data-ed-media aria-labelledby="ed-media-title">
    <div class="dialog__header">
        <h2 class="dialog__title" id="ed-media-title"><?= $this->t('Choose an image') ?></h2>
        <form method="dialog" class="ed__dialog-close">
            <button class="button button--ghost button--icon" aria-label="<?= $this->t('Close') ?>"><?= $this->icon('x-mark') ?></button>
        </form>
    </div>
    <input class="input" type="search" data-ed-media-search placeholder="<?= $this->t('Search by name or description') ?>"
        aria-label="<?= $this->t('Search') ?>">
    <div class="media-grid ed__media-grid" data-ed-media-grid></div>
    <div class="dialog__actions">
        <a class="button button--ghost" href="<?= $this->url('/admin/media') ?>" target="_blank" rel="noopener"><?= $this->t('Upload in the media library') ?></a>
        <button class="button button--secondary" type="button" data-ed-media-more hidden><?= $this->t('Show more') ?></button>
    </div>
</dialog>
<dialog class="dialog ed__icons" data-ed-icons aria-labelledby="ed-icons-title">
    <div class="dialog__header">
        <h2 class="dialog__title" id="ed-icons-title"><?= $this->t('Choose an icon') ?></h2>
        <form method="dialog" class="ed__dialog-close">
            <button class="button button--ghost button--icon" aria-label="<?= $this->t('Close') ?>"><?= $this->icon('x-mark') ?></button>
        </form>
    </div>
    <input class="input" type="search" data-ed-icons-search placeholder="<?= $this->t('English name, such as phone') ?>" aria-label="<?= $this->t('Search') ?>">
    <div class="ed__icon-grid" data-ed-icons-grid></div>
    <div class="dialog__actions">
        <button class="button button--ghost" type="button" data-ed-icons-library><?= $this->t('SVG from the media library') ?></button>
    </div>
</dialog>
<dialog class="dialog ed__compare" data-ed-compare aria-labelledby="ed-compare-title">
    <div class="dialog__header">
        <h2 class="dialog__title" id="ed-compare-title"><?= $this->t('Compare versions') ?></h2>
        <form method="dialog" class="ed__dialog-close">
            <button class="button button--ghost button--icon" aria-label="<?= $this->t('Close') ?>"><?= $this->icon('x-mark') ?></button>
        </form>
    </div>
    <div class="ed__compare-body" data-ed-compare-body></div>
    <div class="dialog__actions">
        <button class="button button--primary" type="button" data-ed-compare-restore><?= $this->t('Restore') ?></button>
    </div>
</dialog>
<div class="toast-region" data-ed-toasts></div>
<script type="application/json" id="ed-config"><?= json_encode(
    $data,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
) ?></script>
</body>
</html>
