<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $quickKeys = [
        'attendance', 'shift', 'schedule', 'visitor', 'work-record',
        'leave', 'leavebalance', 'room', 'safety', 'volunteer', 'training',
        'accommodation', 'card', 'repair', 'material', 'inbound', 'outbound',
        'assess', 'assess-appeal', 'peer-review', 'user',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('menus', 'is_quick_entry')) {
            Schema::table('menus', function (Blueprint $table) {
                $table->boolean('is_quick_entry')->default(false)->after('sort')->comment('是否在工作台展示为快捷入口');
            });
        }

        // 保持原有快捷入口，并补上本次新增菜单；全部由表字段控制。
        DB::table('menus')->whereIn('key', $this->quickKeys)->update(['is_quick_entry' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('menus', 'is_quick_entry')) {
            Schema::table('menus', function (Blueprint $table) {
                $table->dropColumn('is_quick_entry');
            });
        }
    }
};
