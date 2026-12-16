<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** The site's brand: its icon, its colours (Palette) and the fonts it serves itself (Fonts). */
final class BrandController extends Controller
{
    public function edit(): Response
    {
        return $this->form([]);
    }

    public function update(Request $request): Response
    {
        $icon = (int) $request->input('favicon');
        $colors = [];
        foreach ($request->inputArray('color_name') as $index => $name) {
            $colors[] = [
                'key' => $request->inputArray('color_key')[$index] ?? null,
                'name' => $name,
                'value' => $request->inputArray('color_value')[$index] ?? null,
            ];
        }
        if ($icon > 0 && $this->app->media()->image($icon) === null) {
            return $this->form(['favicon' => $this->t('Choose an image from the media library.')], 422);
        }
        try {
            $this->app->palette()->save($colors);
        } catch (ValidationException $exception) {
            return $this->form($this->translateErrors($exception->errors), 422);
        }
        $this->app->settings()->set('site.favicon', $icon > 0 ? $icon : null);
        $this->audit('brand.updated', 'settings:brand');

        return $this->redirectWith('/admin/brand', 'success', $this->t('The brand is saved.'));
    }

    public function addFont(Request $request): Response
    {
        try {
            $family = $this->app->fonts()->add($request->input('family'));
        } catch (ValidationException $exception) {
            return $this->form($this->translateErrors($exception->errors), 422, $request->input('family'));
        }
        $this->audit('brand.font_added', 'font:' . $family);

        return $this->redirectWith('/admin/brand', 'success', $this->t('%s is added.', $family));
    }

    public function removeFont(Request $request): Response
    {
        $family = $request->input('family');
        $this->app->fonts()->remove($family);
        $this->audit('brand.font_removed', 'font:' . $family);

        return $this->redirectWith('/admin/brand', 'success', $this->t('%s is deleted.', $family));
    }

    /** @param array<string, string> $errors already translated */
    private function form(array $errors, int $status = 200, string $typed = ''): Response
    {
        $icon = $this->app->settings()->int('site.favicon');
        $image = $icon > 0 ? $this->app->media()->image($icon) : null;

        return $this->page('admin/brand', [
            'favicon' => $image === null ? null : $image + ['id' => $icon],
            'colors' => $this->app->palette()->all(),
            'fonts' => $this->app->fonts()->all(),
            'errors' => $errors,
            'typed' => $typed,
        ], $status);
    }
}
