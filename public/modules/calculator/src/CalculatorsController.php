<?php

declare(strict_types=1);

namespace Dotify\Lumos\Calculator;

use Dotify\Lumos\Controllers\Admin\Controller;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The calculators in the admin: the list with a form for a new one, and each one's own form.
 *
 * @phpstan-import-type Calculator from Calculators
 */
final class CalculatorsController extends Controller
{
    public function index(): Response
    {
        return $this->screen('calculators', ['calculators' => $this->calculators()->all(), 'errors' => []]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->calculators()->create($request->input('name'));
        } catch (ValidationException $exception) {
            return $this->screen('calculators', [
                'calculators' => $this->calculators()->all(),
                'errors' => $this->translateErrors($exception->errors),
            ], 422);
        }
        $this->audit('calculator.created', 'calculator:' . $id);

        return $this->app->redirect('/admin/calculators/' . $id);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        $calculator = $this->calculator($params);

        return $this->form($calculator, self::input($calculator), []);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $calculator = $this->calculator($params);
        try {
            $definition = Calculators::clean($request->body);
            $this->calculators()->save($calculator['id'], $request->input('name'), $definition);
        } catch (ValidationException $exception) {
            return $this->form($calculator, $request->body, $this->translateErrors($exception->errors), 422);
        }
        $this->audit('calculator.saved', 'calculator:' . $calculator['id']);

        return $this->redirectWith('/admin/calculators/' . $calculator['id'], 'success', $this->t('The calculator is saved.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $calculator = $this->calculator($params);
        $this->calculators()->delete($calculator['id']);
        $this->audit('calculator.deleted', 'calculator:' . $calculator['id'], ['name' => $calculator['name']]);

        return $this->redirectWith('/admin/calculators', 'success', $this->t('The calculator is deleted.'));
    }

    /**
     * What the form shows of a saved calculator: as the form sends it.
     *
     * @param Calculator $calculator
     * @return array<string, mixed>
     */
    private static function input(array $calculator): array
    {
        $definition = $calculator['definition'];

        return [
            'name' => $calculator['name'],
            'fields' => array_map(static fn (array $field): array => [
                'label' => $field['label'],
                'kind' => $field['kind'],
                'name' => $field['name'],
                'choices' => implode("\n", array_map(
                    static fn (array $choice): string => $choice['label'] . ' = ' . $choice['value']
                        . ($choice['hint'] === '' ? '' : ' | ' . $choice['hint']),
                    $field['choices'],
                )),
            ], $definition['fields']),
            'formula' => $definition['formula'],
            'total' => $definition['total'],
            'currency' => $definition['format']['currency'],
            'after' => $definition['format']['after'] ? '1' : '',
            'decimals' => (string) $definition['format']['decimals'],
            'point' => $definition['format']['point'],
            'thousands' => $definition['format']['thousands'],
        ];
    }

    /**
     * @param Calculator            $calculator
     * @param array<mixed>          $values as the form sends them
     * @param array<string, string> $errors already translated
     */
    private function form(array $calculator, array $values, array $errors, int $status = 200): Response
    {
        return $this->screen('calculator', ['calculator' => $calculator, 'values' => $values, 'errors' => $errors], $status);
    }

    /** @param array<string, mixed> $data */
    private function screen(string $template, array $data, int $status = 200): Response
    {
        return Response::html($this->app->view([dirname(__DIR__) . '/views'])->render($template, $data), $status);
    }

    /**
     * @param array<string, string> $params
     * @return Calculator
     */
    private function calculator(array $params): array
    {
        return $this->calculators()->find((int) ($params['id'] ?? 0)) ?? throw HttpException::notFound();
    }

    private function calculators(): Calculators
    {
        return new Calculators($this->app->db());
    }
}
