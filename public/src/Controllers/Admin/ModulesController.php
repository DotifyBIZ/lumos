<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** The modules found in modules/, turned on and off (Modules). */
final class ModulesController extends Controller
{
    public function index(): Response
    {
        return $this->page('admin/modules', ['modules' => $this->app->modules()->all()]);
    }

    /** @param array<string, string> $params */
    public function enable(Request $request, array $params): Response
    {
        try {
            $this->app->modules()->enable($params['key']);
        } catch (LumosException $exception) {
            return $this->redirectWith('/admin/modules', 'danger', $this->t($exception->getMessage()));
        } catch (\Throwable $exception) {
            $this->app->log->error('A module\'s migration failed', ['module' => $params['key'], 'message' => $exception->getMessage()]);

            return $this->redirectWith(
                '/admin/modules',
                'danger',
                $this->t('The module could not set up its data; the details are in the log.'),
            );
        }
        $this->audit('module.enabled', 'module:' . $params['key']);

        return $this->redirectWith('/admin/modules', 'success', $this->t('The module is on.'));
    }

    /** @param array<string, string> $params */
    public function disable(Request $request, array $params): Response
    {
        $this->app->modules()->disable($params['key']);
        $this->audit('module.disabled', 'module:' . $params['key']);

        return $this->redirectWith('/admin/modules', 'success', $this->t('The module is off.'));
    }
}
