<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\Client;
use Dotify\Lumos\Import\Importer;
use Dotify\Lumos\Import\ImportScripts;
use Dotify\Lumos\Import\ImportUsers;

/**
 * Importing a WordPress site (ADR 0004): the address and token of its Lumos
 * exporter start an import, which the browser then runs one step at a time
 * (assets/import.js), and the screen ends on a report of what came in. A
 * dry run takes the same steps, writes nothing, and reports what would.
 */
final class ImportController extends Controller
{
    public function show(): Response
    {
        return $this->form(Importer::state($this->app), '', []);
    }

    public function start(Request $request): Response
    {
        $running = Importer::state($this->app);
        if ($running !== null) {
            return $this->redirectWith('/admin/import', 'warning', $this->t('An import is open already. Clear it to start another.'));
        }
        $settings = $this->app->settings();
        try {
            $local = self::local($request);
            $address = Client::address($request->input('address'), $local);
            $token = trim($request->input('token'));
            if ($token === '') {
                throw new ValidationException(['token' => 'Paste the token from Tools → Lumos export on the WordPress site.']);
            }
            $settings->setSecret(Importer::TOKEN, $token);
            $dry = $request->input('dry') === '1';
            $state = (new Importer($this->app, new Client($address, $token, $local), $this->user()->id))->start($address, $dry);
            if (isset($state['roster']) && !$this->user()->can('users.manage')) {
                // Only someone who may manage users brings any over.
                Importer::choose($this->app, [], false);
            }
        } catch (ValidationException $exception) {
            $settings->setSecret(Importer::TOKEN, '');

            return $this->form(null, $request->input('address'), $this->translateErrors($exception->errors), 422);
        }
        if (!$dry) {
            $this->audit('import.started', 'import:' . $state['site']);
        }

        return $this->app->redirect('/admin/import');
    }

    /**
     * Who of the old site's people comes over, and as what, before the real import goes on: a role this user may give,
     * or a member of the site. Unticked, they stay behind.
     */
    public function users(Request $request): Response
    {
        $state = Importer::state($this->app);
        if ($state === null || !isset($state['roster']) || !$this->user()->can('users.manage')) {
            return $this->app->redirect('/admin/import');
        }
        $allowed = [...array_column($this->roles(), 'slug'), ImportUsers::MEMBER];
        $ticked = is_array($request->body['pick'] ?? null) ? array_map(intval(...), $request->body['pick']) : [];
        $chosen = is_array($request->body['role'] ?? null) ? $request->body['role'] : [];
        $picks = [];
        foreach ($state['roster'] as $person) {
            if (in_array($person['id'], $ticked, true)) {
                // One that is not theirs to give: the least, a member.
                $role = $chosen[$person['id']] ?? $person['pick'];
                $picks[$person['id']] = is_string($role) && in_array($role, $allowed, true) ? $role : ImportUsers::MEMBER;
            }
        }
        Importer::choose($this->app, $picks, $request->input('entra') === '1' && $this->entra());
        $this->audit('import.users_chosen', 'import:' . $state['site'], ['users' => count($picks)]);

        return $this->app->redirect('/admin/import');
    }

    /**
     * What to do with a script the old site had on every page: add its tool to the Cookies page, add it whole as the
     * site's own code (for someone who may add raw HTML), or leave it out.
     *
     * @param array<string, string> $params
     */
    public function script(Request $request, array $params): Response
    {
        $code = $request->input('do') === 'code' && $this->user()->can('content.html');
        $add = $request->input('do') === 'add' || $code;
        $error = ImportScripts::decide($this->app, (int) $params['index'], $add, $code);
        if ($error !== null) {
            return $this->redirectWith('/admin/import', 'danger', $this->t($error));
        }
        if ($add) {
            $this->audit('consent.updated', 'settings', ['import' => $params['index']]);
        }

        return $this->app->redirect('/admin/import');
    }

    /** One step of the running import, for assets/import.js: what it got to, or why it stopped. */
    public function step(Request $request): Response
    {
        $state = Importer::state($this->app);
        if ($state === null || $state['finished_at'] !== null) {
            return Response::json(['state' => $state]);
        }
        // A slow old site may take long; bounded, since a step must still end.
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        $db = $this->app->db();
        // One step at a time, even with the import open in two tabs.
        if (!$db->lock('lumos_import')) {
            return Response::jsonError(409, 'busy', $this->t('Another step is running. It goes on in a moment.'));
        }
        try {
            $client = new Client($state['address'], (string) $this->app->settings()->secret(Importer::TOKEN), self::local($request));
            $state = (new Importer($this->app, $client, $this->user()->id))->step();
        } catch (ValidationException $exception) {
            return Response::jsonError(502, 'import', $this->t($exception->first()));
        } finally {
            $db->unlock('lumos_import');
        }
        if ($state['finished_at'] !== null && !($state['dry'] ?? false)) {
            $this->audit('import.finished', 'import:' . $state['site']);
        }

        return Response::json(['state' => $state]);
    }

    /** Forgets the import and its token; what it brought in stays. */
    public function clear(): Response
    {
        Importer::clear($this->app);

        return $this->redirectWith('/admin/import', 'success', $this->t('The import is cleared. What it brought in stays.'));
    }

    /**
     * Whether the import may read a site on this computer (http, localhost): only under PHP's own development server,
     * asked from this computer. The Host header is the visitor's to choose, so it decides nothing.
     */
    public static function local(Request $request, string $sapi = PHP_SAPI): bool
    {
        return $sapi === 'cli-server' && in_array($request->ip(), ['127.0.0.1', '::1'], true);
    }

    /**
     * The roles an imported person may get: those this user may give, but the owner's, which is given by hand.
     *
     * @return list<array{id: int, slug: string, name: string, description: string, permissions: list<string>, system: bool, users: int}>
     */
    private function roles(): array
    {
        $roles = (new Roles($this->app->db()))->all();
        $user = $this->user();

        return array_values(array_filter($roles, static fn (array $role): bool => $role['slug'] !== Roles::OWNER && $user->mayGive($role)));
    }

    /** Whether Microsoft sign-in is on, so imported users may claim their accounts with it. */
    private function entra(): bool
    {
        return in_array('entra', $this->app->modules()->enabled(), true);
    }

    /**
     * @param array<string, mixed>|null $state
     * @param array<string, string>     $errors already translated
     */
    private function form(?array $state, string $address, array $errors, int $status = 200): Response
    {
        return $this->page('admin/import', [
            'state' => $state,
            'steps' => Importer::STEPS,
            'address' => $address,
            'errors' => $errors,
            'roles' => $this->roles(),
            'entra' => $this->entra(),
            'html' => $this->user()->can('content.html'),
        ], $status);
    }
}
