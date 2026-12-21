<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 菜单权限校验（技术方案 §4.2）：当前用户必须勾选了指定菜单 key。
 * 用法：->middleware('menu:user')；多个 key 用逗号分隔，任一通过即可，例：menu:room,accommodation
 * （同时兼容逗号合并传入与可变参数传入，统一拆分后校验）
 */
class MenuPermission
{
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        $keys = collect($keys)
            ->flatMap(fn (string $value) => explode(',', $value))
            ->map(fn (string $value) => trim($value))
            ->filter()
            ->all();

        $allowed = false;
        foreach ($keys as $k) {
            if ($request->user()->hasMenu($k)) {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            return response()->json([
                'code' => 1002,
                'message' => '无该菜单权限',
                'data' => null,
            ], 403);
        }

        return $next($request);
    }
}
