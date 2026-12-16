<?php

namespace Tests;

use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** 可选：记录全量测试中的真实 HTTP 请求与响应，供逐接口验收报告使用。 */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->traceApiResponse($method, $uri, $parameters, $response);

        return $response;
    }

    private function traceApiResponse(string $method, string $uri, array $parameters, $response): void
    {
        $dir = getenv('API_TRACE_DIR');
        if (! $dir) {
            return;
        }
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('无法创建接口跟踪目录');
        }

        $normalize = function ($value) use (&$normalize) {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (in_array(strtolower((string) $key), ['password', 'password_confirmation', 'token', 'authorization'], true)) {
                        $value[$key] = '***';
                    } else {
                        $value[$key] = $normalize($item);
                    }
                }
            }
            if ($value instanceof \Illuminate\Http\UploadedFile) {
                return ['uploaded_file' => $value->getClientOriginalName(), 'mime' => $value->getClientMimeType(), 'size' => $value->getSize()];
            }

            return is_object($value) ? ['object' => get_class($value)] : $value;
        };

        $status = $response->getStatusCode();
        $contentType = $response->headers->get('Content-Type', '');
        $body = $response->getContent();
        $entry = [
            'seq' => 0,
            'test' => get_class($this).'::'.(method_exists($this, 'getName') ? $this->getName() : ($this->name() ?? 'unknown')),
            'method' => strtoupper($method),
            'uri' => '/'.ltrim($uri, '/'),
            'request' => $normalize($parameters),
            'http_status' => $status,
            'content_type' => $contentType,
            'response_bytes' => strlen($body),
        ];
        $decoded = json_decode($body, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $entry['response'] = $decoded;
        } else {
            $entry['response_sha256'] = hash('sha256', $body);
            $entry['response_file'] = null;
            if ($dir && $status >= 200 && $status < 300) {
                $file = sprintf('%04d-%s-%s.bin', $status, strtoupper($method), bin2hex(random_bytes(4)));
                file_put_contents(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$file, $body);
                $entry['response_file'] = $file;
            }
        }

        static $sequence = 0;
        $entry['seq'] = ++$sequence;
        $traceFile = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'api-responses.ndjson';
        $handle = fopen($traceFile, 'a');
        flock($handle, LOCK_EX);
        fwrite($handle, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** 与 ProductionSeeder 的菜单字典保持一致 */
    public const MENU_KEYS = [
        'dashboard', 'user', 'attendance', 'shift', 'schedule',
        'leave', 'leavebalance', 'room', 'accommodation', 'card', 'repair', 'safety',
        'visitor', 'work-record',
        'volunteer', 'training', 'public-order', 'material', 'inbound', 'outbound', 'work',
        'assess', 'assess-appeal', 'peer-review', 'notice', 'notice-publish',
    ];

    /** 建齐菜单字典（menu:xxx 中间件与工作台快速入口都依赖它） */
    protected function seedMenus(): void
    {
        $quickKeys = [
            'attendance', 'shift', 'schedule', 'visitor', 'work-record',
            'leave', 'leavebalance', 'room', 'safety', 'volunteer', 'training',
            'accommodation', 'card', 'repair', 'material', 'inbound', 'outbound',
            'assess', 'assess-appeal', 'peer-review', 'notice', 'user',
        ];
        foreach (self::MENU_KEYS as $i => $key) {
            Menu::updateOrCreate(['key' => $key], [
                'label' => $key,
                'sort' => $i + 1,
                'is_quick_entry' => in_array($key, $quickKeys, true),
            ]);
        }
    }

    /** 给用户勾选菜单权限（自动先建齐菜单字典，幂等） */
    protected function grantMenus(User $user, string|array $keys): User
    {
        $this->seedMenus();
        $keys = is_string($keys) ? [$keys] : $keys;
        $menuIds = Menu::whereIn('key', $keys)->pluck('id');
        $user->menus()->syncWithoutDetaching($menuIds);

        return $user->refresh();
    }

    /** 管理员（勾全部菜单） */
    protected function adminUser(): User
    {
        $this->seedMenus();

        return $this->grantMenus(User::factory()->admin()->create(), self::MENU_KEYS);
    }

    /** 普通工作人员（默认无任何菜单权限） */
    protected function staffUser(): User
    {
        $this->seedMenus();

        return User::factory()->create();
    }
}
