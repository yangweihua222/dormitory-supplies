<?php

namespace App\Models;

use App\Enums\Identity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes;

    /** 内置系统管理员工号：初始化数据，不可删改、不参与业务（选人/派发均排除） */
    public const BUILTIN_EMPLOYEE_NO = 'admin';

    protected $fillable = [
        'username',
        'employee_no',
        'phone',
        'identity',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'identity' => Identity::class,
            'password' => 'hashed',
        ];
    }

    /** 该用户被勾选的菜单 */
    public function menus(): BelongsToMany
    {
        return $this->belongsToMany(Menu::class, 'user_menu_permissions')
            ->withTimestamps();
    }

    public function isAdmin(): bool
    {
        return $this->identity === Identity::Admin;
    }

    /** 能否查看全部历史数据：管理员、主管看全部；工作人员、内保仅看限定时间范围内的数据 */
    public function canSeeFullHistory(): bool
    {
        return in_array($this->identity, [Identity::Admin, Identity::Supervisor], true);
    }

    /** 是否为内置系统账号（工号 admin）——不出现在选人下拉、不接收自动派发、不可删除 */
    public function isBuiltin(): bool
    {
        return $this->employee_no === self::BUILTIN_EMPLOYEE_NO;
    }

    /** 是否为超级管理员（内置工号 admin）：权限永远全开，不依赖菜单勾选 */
    public function isSuperAdmin(): bool
    {
        return $this->employee_no === self::BUILTIN_EMPLOYEE_NO;
    }

    /** 查询作用域：排除内置系统账号（所有选人下拉/自动派发共用） */
    public function scopeWithoutBuiltin($query)
    {
        return $query->where('employee_no', '!=', self::BUILTIN_EMPLOYEE_NO);
    }

    /**
     * 是否拥有某个菜单 key 的权限。
     * 超级管理员永远放行（不依赖菜单勾选）；其余用户以勾选为准。
     */
    public function hasMenu(string $key): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->menus()->where('key', $key)->exists();
    }

    /** 已授权菜单 key 列表（超级管理员返回全部菜单，不依赖勾选） */
    public function menuKeys(): array
    {
        if ($this->isSuperAdmin()) {
            return Menu::query()->pluck('key')->all();
        }

        return $this->menus()->pluck('key')->all();
    }

    /**
     * 默认跟修人 / 维修待办固定接收人名单（需求 §6）。
     * 仅用于默认预填跟修人与待办通知，不再作为「维修情况」字段的权限依据。
     */
    public const REPAIR_FOLLOWERS = ['徐长东'];

    /**
     * 能否修改某条报修的「维修情况」：管理员（任意单）或该条报修的跟修人本人。
     * 按单判定，不按账号名单判定。
     */
    public function canEditRepairStatus(?\App\Models\Repair $repair = null): bool
    {
        return $this->canEditRepairStatusForFollower($repair?->follower_id);
    }

    /** 按跟修人 id 判定：管理员任意单可改，其余人仅当跟修人是自己时可改 */
    public function canEditRepairStatusForFollower(int|string|null $followerId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $followerId !== null && $this->id !== null
            && (int) $followerId === (int) $this->id;
    }

    /**
     * 维修待办的固定接收人（需求 §6）：维修负责人 + 全部管理员。
     * 与报修单上所选的「跟修人」无关——跟修人只作记录/分工用，不承担待办。
     */
    public static function repairTodoRecipients()
    {
        return static::query()
            ->withoutBuiltin()
            ->where(function ($q) {
                $q->whereIn('username', self::REPAIR_FOLLOWERS)
                    ->orWhere('identity', Identity::Admin->value);
            })
            ->pluck('id');
    }

    /** 维修待办接收人：徐长东 + 当前跟修人；跟修人就是徐长东时去重。 */
    public static function repairTodoRecipientsForFollower(?int $followerId)
    {
        return static::query()->withoutBuiltin()
            ->where(function ($q) use ($followerId) {
                $q->whereIn('username', self::REPAIR_FOLLOWERS);
                if ($followerId) {
                    $q->orWhere('id', $followerId);
                }
            })->pluck('id');
    }

}
