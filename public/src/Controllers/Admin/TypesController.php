<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The content types admins add beside pages and posts (Types): the list with a
 * form for a new one, and each one's own form. A type with entries keeps its
 * address and cannot be deleted.
 *
 * @phpstan-import-type Type from Types
 */
final class TypesController extends Controller
{
    public function index(): Response
    {
        return $this->form(null, [], []);
    }

    public function store(Request $request): Response
    {
        return $this->save(null, $request);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        return $this->form($this->type($params), [], []);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->save($this->type($params), $request);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $type = $this->type($params);
        if (in_array($type['key'], ['page', 'post'], true)) {
            throw HttpException::notFound();
        }
        if ($this->count($type['key']) > 0) {
            return $this->form($type, [], ['form' => $this->t('Delete its entries first.')], 422);
        }
        Types::delete($this->app->settings(), $type['key']);
        $this->audit('type.deleted', 'type:' . $type['key']);

        return $this->redirectWith('/admin/types', 'success', $this->t('%s is deleted.', $type['plural']));
    }

    /** @param Type|null $type */
    private function save(?array $type, Request $request): Response
    {
        $input = [
            'name' => $request->input('name'),
            'plural' => $request->input('plural'),
            'base' => $request->input('base'),
            'public' => $request->input('public') === '1',
            'fields' => array_values(array_map(static fn (mixed $row): array => is_array($row) ? [
                'key' => is_string($row['key'] ?? null) ? $row['key'] : '',
                'label' => is_string($row['label'] ?? null) ? $row['label'] : '',
                'kind' => is_string($row['kind'] ?? null) ? $row['kind'] : '',
                'options' => is_string($row['options'] ?? null) ? $row['options'] : '',
                'required' => ($row['required'] ?? null) === '1',
                'inside' => ($row['inside'] ?? null) === '1',
            ] : [], is_array($request->body['fields'] ?? null) ? $request->body['fields'] : [])),
        ];
        try {
            if ($type !== null && in_array($type['key'], ['page', 'post'], true)) {
                Types::saveFields($this->app->settings(), $type['key'], $input['fields']);
                $this->audit('type.saved', 'type:' . $type['key']);

                return $this->redirectWith('/admin/types/' . $type['key'], 'success', $this->t('%s is saved.', $type['plural']));
            }
            $saved = Types::save(
                $this->app->settings(),
                $type['key'] ?? null,
                $input,
                $type !== null && $this->count($type['key']) > 0,
                $this->app->contentLocales(),
            );
        } catch (ValidationException $exception) {
            return $this->form($type, $request->body, $this->translateErrors($exception->errors), 422);
        }
        $this->audit('type.saved', 'type:' . $saved['key'], ['base' => $saved['base'], 'public' => $saved['public']]);

        return $this->redirectWith('/admin/types/' . $saved['key'], 'success', $this->t('%s is saved.', $saved['plural']));
    }

    /**
     * @param array<string, string> $params
     * @return Type
     */
    private function type(array $params): array
    {
        $key = $params['key'] ?? '';
        // Posts and pages are not added types: only their fields are set here.
        if ($key === 'post' || $key === 'page') {
            return [
                'key' => $key, 'name' => '', 'plural' => $this->t($key === 'post' ? 'Posts' : 'Pages'),
                'base' => '', 'public' => true, 'fields' => Types::fieldsOf($this->app->settings(), $key),
            ];
        }

        return Types::find($this->app->settings(), $key) ?? throw HttpException::notFound();
    }

    /** How many entries a type has, in every language. */
    private function count(string $key): int
    {
        return (int) $this->app->db()->value('SELECT COUNT(*) FROM content WHERE type = :type', ['type' => $key]);
    }

    /**
     * @param Type|null $type the one edited
     * @param array<string, mixed>  $old
     * @param array<string, string> $errors already translated
     */
    private function form(?array $type, array $old, array $errors, int $status = 200): Response
    {
        $types = Types::all($this->app->settings());

        return $this->page('admin/types', [
            'type' => $type,
            'builtIn' => array_map(
                fn (string $key): array => [
                    'key' => $key, 'plural' => $this->t($key === 'post' ? 'Posts' : 'Pages'), 'base' => '', 'public' => true,
                    'count' => $this->count($key),
                ],
                ['post', 'page'],
            ),
            'types' => array_map(fn (array $one): array => $one + ['count' => $this->count($one['key'])], array_values($types)),
            'values' => [
                'name' => is_string($old['name'] ?? null) ? $old['name'] : $type['name'] ?? '',
                'plural' => is_string($old['plural'] ?? null) ? $old['plural'] : $type['plural'] ?? '',
                'base' => is_string($old['base'] ?? null) ? $old['base'] : $type['base'] ?? '',
                'public' => $old === [] ? $type['public'] ?? true : ($old['public'] ?? '') === '1',
                // As sent, after a refused save; else as stored, the choices joined.
                'fields' => is_array($old['fields'] ?? null) ? array_values(array_filter($old['fields'], is_array(...))) : array_map(
                    static fn (array $row): array
                        => ['required' => $row['required'] ? '1' : '', 'inside' => $row['inside'] ? '1' : ''] + $row,
                    Fields::rows($type['fields'] ?? []),
                ),
            ],
            'errors' => $errors,
        ], $status);
    }
}
