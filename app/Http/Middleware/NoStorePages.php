<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 页面 HTML 禁止浏览器缓存。
 *
 * 前端构建产物（public/build）是带 hash 的文件名，本身不会读到旧版本；
 * 但 SPA 入口 HTML 若被浏览器缓存，会一直引用旧的 chunk 文件名，
 * 导致「改了代码刷新后还是旧界面」。这里只针对页面响应禁用缓存，
 * 静态资源（/build/*、图片、导出文件）不受影响。
 */
class NoStorePages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $isPage = $request->isMethodCacheable() // GET / HEAD
            && ! $request->is('api/*')
            && ! $request->is('build/*')
            && ! $request->is('storage/*');

        if ($isPage) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
