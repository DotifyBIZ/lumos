<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** The site's brand: the fonts it serves itself (Fonts). */
final class BrandController extends Controller
{
    public function edit(): Response
    {
        return $this->form([]);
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
        return $this->page('admin/brand', ['fonts' => $this->app->fonts()->all(), 'errors' => $errors, 'typed' => $typed], $status);
    }
}
