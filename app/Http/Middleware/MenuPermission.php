<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 菜单权限校验（技术方案 §4.2）：当前用户必须勾选了指定菜单 key。
 * 用法：->middleware('menu:user')；多个 key 用逗号分隔，任一通过即可，例：menu:room,accommodation
 * （Laravel 会把逗号拆分后作为多个参数传入，故用可变参数接收）
 */
class MenuPermission
{
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        $allowed = false;
        foreach ($keys as $k) {
            if ($request->user()->hasMenu(trim($k))) {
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
