<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\LinkCheck;

/**
 * What the link check found in published entries (LinkCheck): a redirect from the old address to the one suggested,
 * or a finding dismissed. Needs content.publish, as redirects do.
 */
final class LinkCheckController extends Controller
{
    /** How long a check started here runs, in seconds, before it asks to be started again. */
    private const SECONDS = 10;

    public function index(): Response
    {
        return $this->page('admin/links', ['findings' => (new LinkCheck($this->app))->findings()]);
    }

    public function run(): Response
    {
        $check = new LinkCheck($this->app);
        $until = time() + self::SECONDS;
        do {
            $done = $check->scan(100);
        } while (!$done && time() < $until);

        return $done
            ? $this->redirectWith('/admin/import/links', 'success', $this->t('Every published entry is checked.'))
            : $this->redirectWith('/admin/import/links', 'warning', $this->t('The check is not done. Run it again to go on.'));
    }

    /** @param array<string, string> $params */
    public function makeRedirect(Request $request, array $params): Response
    {
        try {
            (new LinkCheck($this->app))->redirect((int) $params['id']);
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/import/links', 'warning', $this->t($exception->first()));
        }
        $this->audit('redirect.added', 'link-finding:' . $params['id']);

        return $this->redirectWith('/admin/import/links', 'success', $this->t('The redirect is added.'));
    }

    /** @param array<string, string> $params */
    public function dismiss(Request $request, array $params): Response
    {
        (new LinkCheck($this->app))->dismiss((int) $params['id']);

        return $this->redirectWith('/admin/import/links', 'success', $this->t('The finding is dismissed.'));
    }
}
