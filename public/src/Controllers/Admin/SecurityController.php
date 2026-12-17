<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Utils\Ip;

/**
 * Security (owners): the addresses the admin answers to, and the proxies whose forwarded address is believed. A
 * list that leaves out the owner's own address is refused, so saving it cannot lock them out.
 */
final class SecurityController extends Controller
{
    /** Setting => form field. */
    private const LISTS = ['security.admin_addresses' => 'admin_addresses', 'security.trusted_proxies' => 'trusted_proxies'];

    public function edit(Request $request): Response
    {
        return $this->form($request, [], []);
    }

    public function update(Request $request): Response
    {
        $lists = [];
        $errors = [];
        foreach (self::LISTS as $field) {
            $lines = array_values(array_unique(preg_split('/[\s,]+/', $request->input($field), -1, PREG_SPLIT_NO_EMPTY) ?: []));
            $wrong = array_values(array_filter($lines, static fn (string $line): bool => !Ip::isValidRange($line)));
            if ($wrong !== []) {
                $errors[$field] = $this->t('%s is not an IP address or range.', $wrong[0]);
            } elseif (count($lines) > 100) {
                $errors[$field] = $this->t('List at most 100 addresses.');
            }
            $lists[$field] = $lines;
        }
        // The address this request comes from, as it will be read once the proxies are saved.
        if ($errors === []) {
            $probe = new Request('GET', '/', '', headers: $request->headers, remoteAddr: $request->remoteAddr);
            $probe->trustProxies($lists['trusted_proxies']);
            $ip = $probe->ip();
            if ($lists['admin_addresses'] !== [] && !Ip::matchesAny($ip, $lists['admin_addresses'])) {
                $errors['admin_addresses'] = $this->t('Your address, %s, is not on the list. Add it, or you would be locked out.', $ip);
            }
        }
        if ($errors !== []) {
            return $this->form($request, $errors, $request->body, 422);
        }

        foreach (self::LISTS as $setting => $field) {
            $this->app->settings()->set($setting, $lists[$field]);
        }
        $this->audit('security.updated', 'settings', [
            'admin_addresses' => implode(', ', $lists['admin_addresses']),
            'trusted_proxies' => implode(', ', $lists['trusted_proxies']),
        ]);

        return $this->redirectWith('/admin/security', 'success', $this->t('Settings saved.'));
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function form(Request $request, array $errors, array $old, int $status = 200): Response
    {
        $values = [];
        foreach (self::LISTS as $setting => $field) {
            $values[$field] = is_string($old[$field] ?? null) ? $old[$field] : implode("\n", $this->app->settings()->list($setting));
        }

        return $this->page('admin/security', ['values' => $values, 'ip' => $request->ip(), 'errors' => $errors], $status);
    }
}
