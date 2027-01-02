<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>国际学院公寓管理服务系统</title>
    {{-- CSRF token：axios 每次请求带 X-CSRF-TOKEN 头（明文，Laravel 最优先校验）。
         不依赖 XSRF-TOKEN cookie —— 同泛域名下兄弟站点若污染同名 cookie 会导致 419 --}}
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @vite(['resources/js/main.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
