<?php

declare(strict_types=1);

namespace Dotify\Lumos\Auth;

use Dotify\Lumos\Events;

/**
 * Every permission a role can hold, grouped for the permission matrix. Keys
 * are stable identifiers; labels are English and translated where shown.
 * Modules add theirs through the "permissions" filter, in the same shape.
 */
final class Permissions
{
    public const CORE = [
        'Content' => [
            'content.view' => 'View content in the admin',
            'content.create' => 'Create content',
            'content.edit_own' => 'Edit their own content',
            'content.edit_any' => 'Edit anyone\'s content',
            'content.publish' => 'Publish and unpublish',
            'content.delete' => 'Move to trash and delete',
            'content.html' => 'Add raw HTML',
            'content.design' => 'Design: change styles',
        ],
        'Media' => [
            'media.upload' => 'Upload files',
            'media.manage' => 'Edit and delete any file',
        ],
        'Appearance' => [
            'menus.manage' => 'Manage menus',
            'themes.manage' => 'Change the theme',
        ],
        'People' => [
            'users.manage' => 'Add and manage users',
            'roles.manage' => 'Manage roles and permissions (administrators only)',
        ],
        'System' => [
            'settings.manage' => 'Change site settings',
            'modules.manage' => 'Turn modules on and off',
            'tokens.manage' => 'Manage API tokens',
            'audit.view' => 'See the activity log',
            'system.update' => 'Apply updates',
            'import.run' => 'Import a WordPress site',
        ],
    ];

    /**
     * The defaults the installer creates. The owner is not listed: it always
     * has every permission.
     */
    public const DEFAULT_ROLES = [
        'admin' => [
            'name' => 'Administrator',
            'description' => 'Everything except managing owners.',
            'permissions' => '*',
        ],
        'editor' => [
            'name' => 'Editor',
            'description' => 'Writes, edits and publishes all content.',
            'permissions' => [
                'content.view', 'content.create', 'content.edit_own', 'content.edit_any', 'content.publish',
                'content.delete', 'media.upload', 'media.manage', 'menus.manage',
            ],
        ],
        'author' => [
            'name' => 'Author',
            'description' => 'Writes their own content; an editor publishes it.',
            'permissions' => ['content.view', 'content.create', 'content.edit_own', 'media.upload'],
        ],
        'viewer' => [
            'name' => 'Viewer',
            'description' => 'Can look around the admin and change nothing.',
            'permissions' => ['content.view'],
        ],
    ];

    /** @return array<string, array<string, string>> group => [key => label] */
    public static function groups(Events $events): array
    {
        $groups = $events->filter('permissions', self::CORE);
        if (!is_array($groups)) {
            return self::CORE;
        }
        $clean = [];
        foreach ($groups as $group => $permissions) {
            if (!is_string($group) || !is_array($permissions)) {
                continue;
            }
            foreach ($permissions as $key => $label) {
                if (is_string($key) && is_string($label) && preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $key) === 1) {
                    $clean[$group][$key] = $label;
                }
            }
        }

        return $clean;
    }

    /** @return list<string> */
    public static function keys(Events $events): array
    {
        $keys = [];
        foreach (self::groups($events) as $permissions) {
            array_push($keys, ...array_keys($permissions));
        }

        return $keys;
    }
}
