<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Visitors' accounts on the site (users.manage): whether visitors may register, and the accounts, newest first,
 * each of which can be deleted.
 */
final class MembersController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->page('admin/members', [
            'members' => $this->app->members()->all(),
            'open' => $this->app->settings()->bool('members.registration'),
        ]);
    }

    public function update(Request $request): Response
    {
        $open = $request->input('open') === '1';
        $this->app->settings()->set('members.registration', $open);
        $this->audit('members.updated', 'settings', ['registration' => $open]);

        return $this->redirectWith('/admin/members', 'success', $this->t('Settings saved.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $member = $this->app->members()->find((int) $params['id']);
        if ($member !== null) {
            $this->app->members()->delete($member['id']);
            $this->audit('member.deleted', 'member:' . $member['id']);
        }

        return $this->redirectWith('/admin/members', 'success', $this->t('The account is deleted.'));
    }
}
