<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Managing other people's accounts. Nobody hands out or takes over more than
 * they can do themselves: a user is managed, and a role is given, only by
 * someone who holds every permission it carries, and owners only by owners.
 * Otherwise inviting an administrator, or making a sign-in link for one, would
 * make anyone with "users.manage" an administrator. Nobody changes their own
 * role here, and the last active owner always stays.
 */
final class UsersController extends Controller
{
    public function index(): Response
    {
        $twoFactor = $this->twoFactor();
        $users = $this->app->users()->all();

        return $this->page('admin/users/index', [
            'users' => $users,
            'secured' => array_map(static fn (User $user): bool => $twoFactor->isEnabled($user), $users),
            'manageable' => array_map($this->user()->mayManage(...), $users),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, [], []);
    }

    public function store(Request $request): Response
    {
        $roleId = (int) $request->input('role_id');
        if (!$this->mayAssign($roleId)) {
            return $this->form(null, ['role_id' => $this->t('Choose a role you are allowed to give.')], $request->body, 422);
        }
        try {
            $id = $this->app->users()->create($request->input('email'), $request->input('name'), $roleId);
        } catch (ValidationException $exception) {
            return $this->form(null, $this->translateErrors($exception->errors), $request->body, 422);
        }
        $user = $this->app->users()->find($id) ?? throw HttpException::notFound();
        $this->audit('user.created', 'user:' . $id, ['email' => $user->email, 'role' => $user->roleSlug]);

        return $this->invitePage($user, true);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        return $this->form($this->target($params), [], []);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $target = $this->target($params);
        $roleId = (int) $request->input('role_id', (string) $target->roleId);
        $active = $request->input('status', 'active') === 'active';
        $self = $target->id === $this->user()->id;
        $errors = [];
        if ($self && ($roleId !== $target->roleId || !$active)) {
            $errors['role_id'] = $this->t('You cannot change your own role or turn off your own account.');
        } elseif ($roleId !== $target->roleId && !$this->mayAssign($roleId)) {
            $errors['role_id'] = $this->t('Choose a role you are allowed to give.');
        }
        if ($errors !== []) {
            return $this->form($target, $errors, $request->body, 422);
        }

        $demotesOwner = $target->isOwner() && ($this->roleSlug($roleId) !== Roles::OWNER || !$active);
        try {
            $saved = $this->app->db()->transaction(function () use ($request, $target, $roleId, $active, $demotesOwner): bool {
                if ($demotesOwner && $this->isLastOwner($target)) {
                    return false;
                }
                $this->app->users()->updateProfile($target->id, $request->input('name'), $request->input('email'), $target->locale);
                $this->app->users()->setRoleAndStatus($target->id, $roleId, $active);

                return true;
            });
        } catch (ValidationException $exception) {
            return $this->form($target, $this->translateErrors($exception->errors), $request->body, 422);
        }
        if (!$saved) {
            return $this->form($target, ['role_id' => $this->t('The site needs at least one active owner.')], $request->body, 422);
        }
        if (!$active) {
            $this->app->auth()->revokeAll($target->id);
        }
        $this->audit('user.updated', 'user:' . $target->id, [
            'role' => $this->roleSlug($roleId),
            'status' => $active ? 'active' : 'disabled',
        ]);

        return $this->redirectWith('/admin/users', 'success', $this->t('The changes to %s are saved.', $target->name));
    }

    /** @param array<string, string> $params */
    public function invite(Request $request, array $params): Response
    {
        $target = $this->target($params);
        $this->audit('user.password_link_created', 'user:' . $target->id);

        return $this->invitePage($target, false);
    }

    /**
     * Lets the first Microsoft sign-in with their email take over the account of someone who has never signed in, as
     * an import does (EntraController), or stops it.
     *
     * @param array<string, string> $params
     */
    public function entraClaim(Request $request, array $params): Response
    {
        $target = $this->target($params);
        $claim = $request->input('claim') === '1';
        if ($claim && ($target->lastLoginAt !== null || $target->isOwner() || !in_array('entra', $this->app->modules()->enabled(), true))) {
            $refused = $this->t('Only someone who has never signed in can be connected this way.');

            return $this->redirectWith('/admin/users/' . $target->id, 'danger', $refused);
        }
        $this->app->users()->setEntraClaim($target->id, $claim);
        $this->audit($claim ? 'user.entra_claim_armed' : 'user.entra_claim_cleared', 'user:' . $target->id);

        return $this->redirectWith('/admin/users/' . $target->id, 'success', $this->t('The changes to %s are saved.', $target->name));
    }

    /** @param array<string, string> $params */
    public function resetTwoFactor(Request $request, array $params): Response
    {
        $target = $this->target($params);
        $this->twoFactor()->reset($target);
        $this->app->auth()->revokeAll($target->id);
        $this->audit('user.two_factor_reset', 'user:' . $target->id);

        return $this->redirectWith(
            '/admin/users/' . $target->id,
            'success',
            $this->t('%s can now sign in with their password alone and set up a second step again.', $target->name),
        );
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $target = $this->target($params);
        if ($target->id === $this->user()->id) {
            return $this->redirectWith('/admin/users/' . $target->id, 'danger', $this->t('You cannot delete your own account.'));
        }
        $deleted = $this->app->db()->transaction(function () use ($target): bool {
            if ($target->isOwner() && $this->isLastOwner($target)) {
                return false;
            }
            $this->app->users()->delete($target->id);

            return true;
        });
        if (!$deleted) {
            return $this->redirectWith('/admin/users/' . $target->id, 'danger', $this->t('The site needs at least one active owner.'));
        }
        $this->audit('user.deleted', 'user:' . $target->id, ['email' => $target->email]);

        return $this->redirectWith('/admin/users', 'success', $this->t('%s is deleted.', $target->name));
    }

    /** @param array<string, string> $params */
    private function target(array $params): User
    {
        $target = $this->app->users()->find((int) ($params['id'] ?? 0)) ?? throw HttpException::notFound();
        if (!$this->user()->mayManage($target)) {
            throw HttpException::forbidden('You can only manage people who cannot do more than you.');
        }

        return $target;
    }

    private function mayAssign(int $roleId): bool
    {
        $role = (new Roles($this->app->db()))->find($roleId);

        return $role !== null && $this->user()->mayGive($role);
    }

    private function roleSlug(int $roleId): ?string
    {
        return (new Roles($this->app->db()))->find($roleId)['slug'] ?? null;
    }

    /** Call it inside a transaction: the count locks the owners until the change is written. */
    private function isLastOwner(User $target): bool
    {
        return $target->isActive() && $this->app->users()->countActiveOwners() <= 1;
    }

    private function invitePage(User $user, bool $new): Response
    {
        $path = LoginController::passwordLink($this->app->crypto(), $user, $this->user());
        $base = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/');

        return $this->page('admin/users/invite', ['target' => $user, 'link' => $base . $path, 'new' => $new]);
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function form(?User $target, array $errors, array $old, int $status = 200): Response
    {
        $roles = array_values(array_filter((new Roles($this->app->db()))->all(), $this->user()->mayGive(...)));

        return $this->page('admin/users/form', [
            'target' => $target,
            'roles' => $roles,
            'errors' => $errors,
            'old' => $old,
            'secured' => $target !== null && $this->twoFactor()->isEnabled($target),
            'entra' => in_array('entra', $this->app->modules()->enabled(), true),
        ], $status);
    }
}
