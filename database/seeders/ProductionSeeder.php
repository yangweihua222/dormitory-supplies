<?php

namespace Database\Seeders;

use App\Enums\Identity;
use App\Models\Menu;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * 生产环境种子（甲方部署用）——只含系统运行的最小基础数据：
 *   1. 菜单字典（侧边栏 + 权限分配的数据源）
 *   2. 管理员账号（工号 1001 / 初始密码 123456，首次登录后应立即修改）
 *   3. 超级管理员（工号 admin / 密码 12345678，权限全开不依赖勾选；本人可改资料密码，他人不可编辑，不可删除；不在选人下拉/自动派发中出现）
 *   4. 四个标准班次（早班/午班/晚班/值班，需求文档 §4）
 *
 * 不含任何演示业务数据：人员、房间、排班、待办等全部由甲方在系统内自行录入。
 * 用法：php artisan db:seed --class=ProductionSeeder
 */
class ProductionSeeder extends Seeder
{
    /** 菜单（与开发版 DatabaseSeeder::MENUS 保持一致） */
    private const MENUS = [
        ['key' => 'dashboard',     'label' => '工作台',       'icon' => 'dashboard', 'sort' => 1],
        ['key' => 'user',          'label' => '用户管理',     'icon' => 'users',     'sort' => 2],
        ['key' => 'attendance',    'label' => '考勤统计',     'icon' => 'clock',     'sort' => 3],
        ['key' => 'shift',         'label' => '班次管理',     'icon' => 'shift',     'sort' => 4],
        ['key' => 'schedule',      'label' => '值班日历',     'icon' => 'schedule',  'sort' => 5],
        ['key' => 'visitor',       'label' => '人员来访',     'icon' => 'users',     'sort' => 6],
        ['key' => 'work-record',   'label' => '工作记录',     'icon' => 'list',      'sort' => 7],
        ['key' => 'leave',         'label' => '请假列表',     'icon' => 'leave',     'sort' => 8],
        ['key' => 'leavebalance',  'label' => '假勤管理',     'icon' => 'calendar',  'sort' => 9],
        ['key' => 'room',          'label' => '房源管理',     'icon' => 'bed',       'sort' => 10],
        ['key' => 'accommodation', 'label' => '住宿办理',     'icon' => 'home',      'sort' => 11],
        ['key' => 'card',          'label' => '房卡借售',     'icon' => 'card',      'sort' => 12],
        ['key' => 'repair',        'label' => '设施报修',     'icon' => 'tool',      'sort' => 13],
        ['key' => 'follow-work',   'label' => '跟修工作',     'icon' => 'tool',      'sort' => 30],
        ['key' => 'lost-found',    'label' => '失物招领',     'icon' => 'box',       'sort' => 24],
        ['key' => 'environment',   'label' => '环境卫生',     'icon' => 'home',      'sort' => 25],
        ['key' => 'room-cleaning', 'label' => '房间保洁',     'icon' => 'bed',       'sort' => 26],
        ['key' => 'repair-follow', 'label' => '维修跟修',     'icon' => 'tool',      'sort' => 27],
        ['key' => 'facility-maintenance', 'label' => '设施维护', 'icon' => 'tool',   'sort' => 31],
        ['key' => 'material',      'label' => '物资管理',     'icon' => 'box',       'sort' => 28],
        ['key' => 'safety',        'label' => '入室安全检查', 'icon' => 'shield',    'sort' => 14],
        ['key' => 'inspection-rectify', 'label' => '检查问题清单及整改', 'icon' => 'list', 'sort' => 29],
        ['key' => 'public-order',  'label' => '公共秩序',     'icon' => 'shield',    'sort' => 15],
        ['key' => 'volunteer',     'label' => '消防志愿服务', 'icon' => 'users',     'sort' => 16],
        ['key' => 'training',      'label' => '消防培训',     'icon' => 'list',      'sort' => 16],
        ['key' => 'assess',        'label' => '月度考核',     'icon' => 'list',      'sort' => 20],
        ['key' => 'assess-appeal', 'label' => '考核申诉',     'icon' => 'edit',      'sort' => 21],
        ['key' => 'peer-review',   'label' => '同行评议',     'icon' => 'users',     'sort' => 22],
        ['key' => 'work',          'label' => '工作管理',     'icon' => 'chart',     'sort' => 23],
    ];

    public function run(): void
    {
        // 1. 菜单字典
        $menuIds = [];
        foreach (self::MENUS as $m) {
            $menu = Menu::updateOrCreate(['key' => $m['key']], $m);
            $menuIds[$m['key']] = $menu->id;
        }

        // 2. 管理员账号（全部菜单权限）
        $admin = User::updateOrCreate(
            ['employee_no' => '1001'],
            [
                'username' => '系统管理员',
                'phone' => null,
                'identity' => Identity::Admin,
                'password' => Hash::make('123456'),
            ]
        );
        $admin->menus()->sync(array_values($menuIds));

        // 3. 超级管理员（工号 admin / 密码 12345678）
        //    权限全开（不依赖勾选，见 User::hasMenu/menuKeys）；本人可改资料密码，他人不可编辑，不可删除；
        //    不在任何选人下拉显示、不接收自动派发
        $builtin = User::updateOrCreate(
            ['employee_no' => User::BUILTIN_EMPLOYEE_NO],
            [
                'username' => '系统管理员',
                'phone' => null,
                'identity' => Identity::Admin,
                'password' => Hash::make('12345678'),
            ]
        );
        $builtin->menus()->sync(array_values($menuIds));

        // 4. 标准班次（需求文档 §4；班次类型已取消）
        $shifts = [
            ['name' => '早班', 'check_in_time' => '08:00:00', 'check_out_time' => '12:00:00'],
            ['name' => '午班', 'check_in_time' => '12:00:00', 'check_out_time' => '18:00:00'],
            ['name' => '晚班', 'check_in_time' => '18:00:00', 'check_out_time' => '22:00:00'],
            ['name' => '值班', 'check_in_time' => '22:00:00', 'check_out_time' => '08:00:00'],
        ];
        foreach ($shifts as $s) {
            Shift::updateOrCreate(['name' => $s['name']], $s);
        }
    }
}
