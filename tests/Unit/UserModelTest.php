<?php

namespace Tests\Unit;

use App\Enums\Identity;
use App\Models\Repair;
use App\Models\User;
use PHPUnit\Framework\TestCase;

class UserModelTest extends TestCase
{
    private function makeUser(string $identity, string $username = '张三'): User
    {
        $user = new User;
        $user->username = $username;
        $user->identity = $identity;

        return $user;
    }

    public function test_is_admin(): void
    {
        $this->assertTrue($this->makeUser('admin')->isAdmin());
        $this->assertFalse($this->makeUser('supervisor')->isAdmin());
        $this->assertFalse($this->makeUser('staff')->isAdmin());
    }

    public function test_repair_follower_rules(): void
    {
        // 按单判定：跟修人本人可改自己是跟修人的单，改不了别人的单
        $follower = $this->makeUser('staff', '徐长东');
        $follower->id = 4;
        $ownRepair = new Repair(['follower_id' => 4]);
        $otherRepair = new Repair(['follower_id' => 5]);
        $noFollower = new Repair(['follower_id' => null]);

        $this->assertTrue($follower->canEditRepairStatus($ownRepair));
        $this->assertFalse($follower->canEditRepairStatus($otherRepair));
        $this->assertFalse($follower->canEditRepairStatus($noFollower));
        $this->assertFalse($follower->canEditRepairStatus());

        // 普通员工同理，只在自己是该条跟修人时可改
        $staff = $this->makeUser('staff', '普通员工');
        $staff->id = 5;
        $this->assertTrue($staff->canEditRepairStatus($otherRepair));
        $this->assertFalse($staff->canEditRepairStatus($ownRepair));

        // 管理员任意单均可改
        $admin = $this->makeUser('admin', '管理员');
        $admin->id = 1;
        $this->assertTrue($admin->canEditRepairStatus($ownRepair));
        $this->assertTrue($admin->canEditRepairStatus($otherRepair));
        $this->assertTrue($admin->canEditRepairStatus($noFollower));
    }

    public function test_identity_enum_values(): void
    {
        $this->assertSame(['admin', 'supervisor', 'staff', 'security'], array_column(Identity::cases(), 'value'));
    }
}
