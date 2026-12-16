<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 切换账号全量验收。
 *
 * 账号快照取自当前 qiantai 库的 users + user_menu_permissions（2026-12-10）：
 * 8 个账号（admin / 1001~1007），逐个走真实登录（工号 + 密码），校验
 * /api/me 身份与菜单、菜单守卫矩阵、数据范围、会话切换与登出。
 */
class AccountSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'password-123456';

    private const ALL_MENU_KEYS = [
        'dashboard', 'user', 'attendance', 'shift', 'schedule', 'dutylog', 'dutyrecord',
        'leave', 'leavebalance', 'room', 'accommodation', 'card', 'repair', 'safety',
        'volunteer', 'training', 'public-order', 'material', 'inbound', 'outbound', 'work',
        'assess', 'assess-appeal', 'peer-review', 'visitor', 'work-record',
        'notice', 'notice-publish',
    ];

    /** 工号 => 真实库快照（username / identity / 授权菜单） */
    private const ACCOUNTS = [
        'admin' => [
            'username' => '系统管理员', 'identity' => 'admin', 'menus' => self::ALL_MENU_KEYS,
        ],
        '1001' => [
            'username' => '刘天骄', 'identity' => 'admin',
            'menus' => ['assess', 'assess-appeal', 'attendance', 'leave', 'leavebalance', 'notice', 'peer-review', 'shift', 'user', 'visitor', 'work', 'work-record'],
        ],
        '1002' => [
            'username' => '尹思雨', 'identity' => 'supervisor',
            'menus' => ['accommodation', 'assess-appeal', 'dutylog', 'leave', 'notice', 'safety', 'schedule', 'training', 'visitor', 'volunteer', 'work-record'],
        ],
        '1003' => [
            'username' => '徐长东', 'identity' => 'supervisor',
            'menus' => ['assess-appeal', 'dashboard', 'inbound', 'leave', 'material', 'notice', 'outbound', 'repair', 'visitor', 'work-record'],
        ],
        '1004' => [
            'username' => '郑涛', 'identity' => 'staff',
            'menus' => ['accommodation', 'assess-appeal', 'card', 'dutylog', 'leave', 'notice', 'repair', 'safety', 'visitor', 'work-record'],
        ],
        '1005' => [
            'username' => '许婷婷', 'identity' => 'staff',
            'menus' => ['accommodation', 'assess-appeal', 'card', 'dashboard', 'dutylog', 'leave', 'notice', 'repair', 'safety', 'visitor', 'work-record'],
        ],
        '1006' => [
            'username' => '张杨', 'identity' => 'staff',
            'menus' => ['accommodation', 'assess-appeal', 'card', 'dashboard', 'dutylog', 'leave', 'notice', 'repair', 'safety', 'visitor', 'work-record'],
        ],
        '1007' => [
            'username' => '巫昊', 'identity' => 'staff',
            'menus' => ['accommodation', 'assess-appeal', 'card', 'dashboard', 'dutylog', 'leave', 'notice', 'repair', 'safety', 'visitor', 'work-record'],
        ],
    ];

    /** 菜单 key => 代表性只读接口（用于逐账号权限矩阵） */
    private const GUARDED_ENDPOINTS = [
        'user' => '/api/users',
        'attendance' => '/api/attendance?start_date=2026-12-01&end_date=2026-12-31',
        'shift' => '/api/shifts',
        'schedule' => '/api/schedules?start_date=2026-12-01&end_date=2026-12-31',
        'visitor' => '/api/visitor-records',
        'work-record' => '/api/work-records',
        'leave' => '/api/leaves',
        'leavebalance' => '/api/leave-balances',
        'room' => '/api/rooms',
        'accommodation' => '/api/accommodations',
        'card' => '/api/room-cards',
        'repair' => '/api/repairs',
        'safety' => '/api/safety-checks',
        'volunteer' => '/api/fire-volunteers',
        'training' => '/api/fire-trainings',
        'material' => '/api/materials',
        'inbound' => '/api/material-stocks/in',
        'outbound' => '/api/material-stocks/out',
        'work' => '/api/work/stats',
        'assess' => '/api/assessments',
        'assess-appeal' => '/api/assessment-appeals',
        'peer-review' => '/api/peer-reviews',
        'notice' => '/api/notices',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMenus();
        // 真实库菜单字典含这两项（值班功能已下线但菜单字典仍保留），补齐以对齐 /api/me
        foreach (['dutylog', 'dutyrecord'] as $i => $key) {
            Menu::updateOrCreate(['key' => $key], [
                'label' => $key, 'sort' => 100 + $i, 'is_quick_entry' => false,
            ]);
        }

        foreach (self::ACCOUNTS as $employeeNo => $profile) {
            $factory = User::factory();
            if ($profile['identity'] === 'admin') {
                $factory = $factory->admin();
            } elseif ($profile['identity'] === 'supervisor') {
                $factory = $factory->supervisor();
            }
            $user = $factory->create([
                'username' => $profile['username'],
                'employee_no' => $employeeNo,
                'password' => self::PASSWORD,
            ]);
            if ($employeeNo !== 'admin') {
                $this->grantMenus($user, $profile['menus']);
            }
        }
    }

    private function loginAs(string $employeeNo): void
    {
        $res = $this->postJson('/api/login', [
            'employee_no' => $employeeNo,
            'password' => self::PASSWORD,
        ]);
        $res->assertOk()->assertJsonPath('code', 0, "账号 {$employeeNo} 登录失败");
    }

    private function sortedKeys(array $keys): array
    {
        $keys = array_values($keys);
        sort($keys);

        return $keys;
    }

    /** 8 个账号逐个真实登录：/api/me 的身份、超管标记、菜单与库快照一致 */
    public function test_every_account_login_and_me_matches_db_snapshot(): void
    {
        foreach (self::ACCOUNTS as $employeeNo => $profile) {
            $employeeNo = (string) $employeeNo; // PHP 数字字符串数组键会转 int
            $login = $this->postJson('/api/login', [
                'employee_no' => $employeeNo,
                'password' => self::PASSWORD,
            ]);
            $login->assertOk()->assertJsonPath('code', 0)
                ->assertJsonPath('data.employee_no', $employeeNo)
                ->assertJsonPath('data.username', $profile['username'])
                ->assertJsonPath('data.identity', $profile['identity'])
                ->assertJsonPath('data.is_super', $employeeNo === 'admin')
                ->assertJsonPath('data.is_admin', $profile['identity'] === 'admin');
            $this->assertNotEmpty($login->json('data.csrf_token'), "{$employeeNo} 登录未返回 csrf_token");

            $me = $this->getJson('/api/me');
            $me->assertOk()->assertJsonPath('code', 0)
                ->assertJsonPath('data.employee_no', $employeeNo)
                ->assertJsonPath('data.username', $profile['username']);
            $this->assertSame(
                $this->sortedKeys($profile['menus']),
                $this->sortedKeys(array_column($me->json('data.menus'), 'key')),
                "{$employeeNo} 可见菜单与库快照不一致"
            );
            $this->getJson('/api/dashboard')->assertOk("{$employeeNo} 工作台不可访问");
        }
    }

    /** 切账号后菜单守卫矩阵：有权限 200，无权限 403/1002，不出现 5xx */
    public function test_menu_guard_matrix_for_every_account(): void
    {
        foreach (self::ACCOUNTS as $employeeNo => $profile) {
            $this->loginAs($employeeNo);
            foreach (self::GUARDED_ENDPOINTS as $menuKey => $uri) {
                $res = $this->getJson($uri);
                if (in_array($menuKey, $profile['menus'], true)) {
                    $res->assertOk("{$employeeNo} 对 {$menuKey} 有权限却被拦截");
                    $this->assertNotSame(1002, $res->json('code'));
                } else {
                    $res->assertStatus(403, "{$employeeNo} 对 {$menuKey} 无权限却未被拦截")
                        ->assertJsonPath('code', 1002);
                }
            }
        }
    }

    /** 同一会话内连续切换账号：身份、维修字段权限、数据范围都随登录人变化 */
    public function test_switch_account_mid_session_updates_identity_and_scope(): void
    {
        $shift = Shift::factory()->create(['name' => '早班']);
        $users = User::whereIn('employee_no', ['1002', '1005', '1006'])->get()->keyBy('employee_no');
        // 本用例验证数据范围，临时授予两名员工排班菜单（真实库快照里他们没有该菜单）
        $this->grantMenus($users['1005'], 'schedule');
        $this->grantMenus($users['1006'], 'schedule');
        foreach (['1005', '1006'] as $no) {
            Schedule::factory()->create([
                'user_id' => $users[$no]->id, 'shift_id' => $shift->id, 'date' => '2026-12-10',
            ]);
        }
        // 用整月范围：date 列带 00:00:00 时间部分，单日闭区间边界会漏匹配
        $range = '/api/schedules?start_date=2026-12-01&end_date=2026-12-31';

        $this->loginAs('1005');
        $this->getJson('/api/me')->assertJsonPath('data.employee_no', '1005')
            ->assertJsonPath('data.can_edit_repair_status', false);
        $this->getJson($range)->assertOk()->assertJsonPath('data.total', 1);

        // 不登出，直接切换到另一个账号
        $this->loginAs('1006');
        $this->getJson('/api/me')->assertJsonPath('data.employee_no', '1006')
            ->assertJsonPath('data.identity', 'staff');
        $this->getJson($range)->assertOk()->assertJsonPath('data.total', 1);

        // 主管看全部
        $this->loginAs('1002');
        $this->getJson('/api/me')->assertJsonPath('data.employee_no', '1002')
            ->assertJsonPath('data.identity', 'supervisor');
        $this->getJson($range)->assertOk()->assertJsonPath('data.total', 2);

        // 维修负责人字段权限随账号切换
        $this->loginAs('1003');
        $this->getJson('/api/me')->assertJsonPath('data.employee_no', '1003')
            ->assertJsonPath('data.is_repair_follower', true)
            ->assertJsonPath('data.can_edit_repair_status', true);

        // 切回超管
        $this->loginAs('admin');
        $this->getJson('/api/me')->assertJsonPath('data.employee_no', 'admin')
            ->assertJsonPath('data.is_super', true);
        $this->getJson($range)->assertOk()->assertJsonPath('data.total', 2);
    }

    /** 写权限不随菜单放大：主管/员工不能建用户，管理员可以 */
    public function test_write_permission_after_switch(): void
    {
        $payload = [
            'username' => '切换测试用户', 'employee_no' => 'SWITCH001',
            'identity' => 'staff', 'password' => self::PASSWORD, 'menu_keys' => ['dashboard'],
        ];

        $this->loginAs('1005');
        $this->postJson('/api/users', $payload)->assertStatus(403)->assertJsonPath('code', 1002);

        $this->loginAs('1002');
        $this->postJson('/api/users', $payload)->assertStatus(403)->assertJsonPath('code', 1002);

        $this->loginAs('admin');
        $this->postJson('/api/users', $payload)->assertOk()->assertJsonPath('code', 0);
    }

    /** 8 个账号逐个真实写入：人员来访新增 → 编辑 → 删除闭环 */
    public function test_every_account_can_create_edit_delete_visitor_record(): void
    {
        foreach (self::ACCOUNTS as $employeeNo => $profile) {
            $employeeNo = (string) $employeeNo;
            $this->loginAs($employeeNo);
            $payload = [
                'visit_date' => '2026-12-10', 'visit_time' => '10:30',
                'visitor_name' => '切换验收-'.$employeeNo, 'id_number' => '11010119900101'.$employeeNo,
                'purpose' => '账号写入验收',
            ];

            $created = $this->postJson('/api/visitor-records', $payload);
            $created->assertOk()->assertJsonPath('code', 0, "{$employeeNo} 新增失败");
            $id = $created->json('data.id');
            $this->assertNotNull($id);

            $this->putJson('/api/visitor-records/'.$id, array_merge($payload, [
                'visitor_name' => '切换验收-'.$employeeNo.'-改',
            ]))->assertOk()->assertJsonPath('data.visitor_name', '切换验收-'.$employeeNo.'-改');

            $this->deleteJson('/api/visitor-records/'.$id)->assertOk()->assertJsonPath('code', 0);
            $this->assertSoftDeleted('visitor_records', ['id' => $id]);
        }
    }

    /** 登出后会话失效，再以另一账号登录成功 */
    public function test_logout_then_switch_to_another_account(): void
    {
        $this->loginAs('1005');
        $this->postJson('/api/logout')->assertOk()->assertJsonPath('code', 0);
        $this->getJson('/api/me')->assertStatus(401)->assertJsonPath('code', 1001);

        $this->loginAs('1007');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.employee_no', '1007');
    }
}
