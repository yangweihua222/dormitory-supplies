<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 公共秩序巡查记录：每天 06:00 统一为全部内保人员生成，与登录、页面访问无关。
Schedule::command('qiantai:generate-public-order-records')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->onOneServer();

// 人员来访：每天 22:00 把仍未完成且未填离开时间的记录兜底为 22:00 并锁定
Schedule::command('qiantai:finalize-visitor-leave-time')
    ->dailyAt('22:00')
    ->withoutOverlapping()
    ->onOneServer();
