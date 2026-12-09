<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The permission matrix. Nobody can give or take away a permission they do
 * not hold themselves, so managing roles never raises anyone above the person
 * doing it. The owner role is not editable: it has everything.
 */
final class RolesController extends Controller
{
    public function index(): Response
    {
        return $this->matrix([]);
    }

    public function save(Request $request): Response
    {
        $roles = new Roles($this->app->db());
        $known = Permissions::keys($this->app->events);
        $grantable = $this->grantable($known);
        $submitted = $request->inputArray('permissions');
        foreach ($roles->all() as $role) {
            if ($role['slug'] === Roles::OWNER) {
                continue;
            }
            $ticked = $submitted[(string) $role['id']] ?? [];
            $ticked = is_array($ticked) ? array_values(array_filter($ticked, 'is_string')) : [];
            $new = Roles::bound($role['slug'] === Roles::ADMIN, [
                ...array_intersect($ticked, $grantable),
                ...array_diff($role['permissions'], $grantable),
            ]);
            $added = array_values(array_diff($new, $role['permissions']));
            $removed = array_values(array_diff($role['permissions'], $new));
            if ($added === [] && $removed === []) {
                continue;
            }
            $roles->setPermissions($role['id'], $new, $known);
            $this->audit('role.permissions_changed', 'role:' . $role['slug'], [
                'added' => implode(', ', $added),
                'removed' => implode(', ', $removed),
            ]);
        }

        return $this->redirectWith('/admin/roles', 'success', $this->t('The permissions are saved.'));
    }

    public function store(Request $request): Response
    {
        $roles = new Roles($this->app->db());
        $copy = $roles->find((int) $request->input('copy_from'));
        $permissions = $copy === null ? [] : array_values(array_intersect(
            $copy['permissions'],
            $this->grantable(Permissions::keys($this->app->events)),
        ));
        try {
            $id = $roles->create($request->input('name'), $request->input('description'), $permissions);
        } catch (ValidationException $exception) {
            return $this->matrix($this->translateErrors($exception->errors), 422);
        }
        $this->audit('role.created', 'role:' . $id, ['name' => $request->input('name')]);

        return $this->redirectWith('/admin/roles', 'success', $this->t('The role is added. Tick what it may do, then save.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $roles = new Roles($this->app->db());
        $role = $roles->find((int) $params['id']);
        try {
            $roles->delete((int) $params['id']);
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/roles', 'danger', $this->t($exception->first()));
        }
        if ($role !== null) {
            $this->audit('role.deleted', 'role:' . $role['slug']);
        }

        return $this->redirectWith('/admin/roles', 'success', $this->t('The role is deleted.'));
    }

    /**
     * @param list<string> $known
     * @return list<string>
     */
    private function grantable(array $known): array
    {
        $user = $this->user();

        return $user->isOwner() ? $known : array_values(array_intersect($known, $user->permissions));
    }

    /** @param array<string, string> $errors already translated */
    private function matrix(array $errors, int $status = 200): Response
    {
        $known = Permissions::keys($this->app->events);

        return $this->page('admin/roles', [
            'roles' => (new Roles($this->app->db()))->all(),
            'groups' => Permissions::groups($this->app->events),
            'grantable' => $this->grantable($known),
            'errors' => $errors,
        ], $status);
    }
}
