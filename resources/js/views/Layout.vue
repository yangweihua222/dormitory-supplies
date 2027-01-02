<template>
  <div class="qt-app">
    <aside class="qt-sidebar" :class="{ collapsed }">
      <div class="qt-sidebar-logo">
        <span style="font-size:17px;">🏠</span>
        <span v-show="!collapsed" class="qt-logo-text">国际学院公寓管理服务系统</span>
      </div>

      <nav class="qt-sidebar-menu">
        <template v-for="item in visibleMenu" :key="item.label">
          <!-- 单项菜单 -->
          <el-tooltip v-if="!item.children" :disabled="!collapsed" :content="item.label" placement="right">
            <router-link class="qt-menu-item"
              :class="{ active: activeKey === item.key }" :to="menuPath(item.key)">
              <QtIcon :name="item.icon" :size="16" /><span v-show="!collapsed">{{ item.label }}</span>
              <span v-if="badgeOf(item.key) > 0" class="qt-menu-badge">{{ badgeOf(item.key) > 99 ? '99+' : badgeOf(item.key) }}</span>
            </router-link>
          </el-tooltip>

          <!-- 分组菜单：标题可点击折叠/展开子项 -->
          <template v-else>
            <div v-show="!collapsed" class="qt-menu-group-title qt-menu-group-toggle"
              @click="toggleGroup(item.label)">
              <QtIcon :name="item.icon" :size="13" />&nbsp;{{ item.label }}
              <QtIcon class="qt-group-chevron" :class="{ closed: isGroupClosed(item.label) }"
                name="chevron" :size="12" />
            </div>
            <div v-show="collapsed || !isGroupClosed(item.label)" class="qt-menu-sub">
              <el-tooltip v-for="c in item.children" :key="c.key" :disabled="!collapsed" :content="c.label" placement="right">
                <router-link class="qt-menu-item"
                  :class="{ active: activeKey === c.key }" :to="menuPath(c.key)">
                  <QtIcon :name="c.icon" :size="15" /><span v-show="!collapsed">{{ c.label }}</span>
                  <span v-if="badgeOf(c.key) > 0" class="qt-menu-badge">{{ badgeOf(c.key) > 99 ? '99+' : badgeOf(c.key) }}</span>
                </router-link>
              </el-tooltip>
            </div>
          </template>
        </template>
      </nav>

      <!-- 收缩/展开开关 -->
      <div class="qt-sidebar-toggle" :title="collapsed ? '展开菜单' : '收起菜单'" @click="toggleCollapse">
        <QtIcon name="back" :size="15" :style="{ transform: collapsed ? 'rotate(180deg)' : 'none', transition: 'transform .2s' }" />
        <span v-show="!collapsed">收起菜单</span>
      </div>
    </aside>

    <div class="qt-main-area">
      <header class="qt-topbar">
        <div class="qt-topbar-left">
          <span class="qt-topbar-title">{{ pageTitle }}</span>
        </div>
        <div class="qt-topbar-right">
          <router-link class="qt-topbar-center" :class="{ active: route.name === 'personal-center' }" to="/personal-center">
            <QtIcon name="user" :size="14" /> 个人中心
          </router-link>
          <el-dropdown trigger="click" @command="handleCommand">
            <div class="qt-user-trigger">
              <div class="qt-user-avatar"><QtIcon name="user" :size="14" /></div>
              <span class="qt-user-name">{{ auth.user?.username }}</span>
              <span class="qt-user-role">{{ auth.user?.identity_label }}</span>
              <QtIcon name="chevron" :size="12" style="transform:rotate(180deg);opacity:.6;" />
            </div>
            <template #dropdown>
              <el-dropdown-menu>
                <el-dropdown-item command="change-password">
                  <QtIcon name="key" :size="13" />&nbsp;修改密码
                </el-dropdown-item>
                <el-dropdown-item command="logout">
                  <QtIcon name="back" :size="13" />&nbsp;退出登录
                </el-dropdown-item>
              </el-dropdown-menu>
            </template>
          </el-dropdown>
        </div>
      </header>

      <main class="qt-content">
        <router-view v-slot="{ Component, route }">
          <keep-alive :max="30">
            <component :is="Component" :key="route.path" />
          </keep-alive>
        </router-view>
      </main>
    </div>

    <el-dialog v-model="pwdDialog.visible" title="修改密码" width="420px"
      :close-on-click-modal="false" destroy-on-close>
      <el-form ref="pwdFormRef" :model="pwdForm" :rules="pwdRules" label-width="90px">
        <el-form-item label="原密码" prop="current_password">
          <el-input v-model.trim="pwdForm.current_password" type="password" show-password
            placeholder="请输入原密码" autocomplete="current-password" />
        </el-form-item>
        <el-form-item label="新密码" prop="new_password">
          <el-input v-model.trim="pwdForm.new_password" type="password" show-password
            placeholder="6-64 位" autocomplete="new-password" />
        </el-form-item>
        <el-form-item label="确认新密码" prop="new_password_confirmation">
          <el-input v-model.trim="pwdForm.new_password_confirmation" type="password" show-password
            placeholder="请再次输入新密码" autocomplete="new-password" @keyup.enter="submitPassword" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="pwdDialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="pwdDialog.saving" @click="submitPassword">确定修改</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import http, { setCsrfToken } from '../api';
import { useAuthStore } from '../stores/auth';
import { MENU_TREE, isMenuDisabled } from '../config/menus';
import { menuPath } from '../router';
import QtIcon from '../components/QtIcon.vue';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

/** 侧边栏收缩状态，记住用户上次选择 */
const collapsed = ref(localStorage.getItem('qt.sidebar.collapsed') === '1');

function toggleCollapse() {
    collapsed.value = !collapsed.value;
    localStorage.setItem('qt.sidebar.collapsed', collapsed.value ? '1' : '0');
}

/** 菜单分组折叠状态（默认全部展开，记录被收起的分组名），记住用户选择 */
const closedGroups = ref(new Set(JSON.parse(localStorage.getItem('qt.sidebar.closedGroups') || '[]')));
function isGroupClosed(label) {
    return closedGroups.value.has(label);
}
function toggleGroup(label) {
    const next = new Set(closedGroups.value);
    next.has(label) ? next.delete(label) : next.add(label);
    closedGroups.value = next;
    localStorage.setItem('qt.sidebar.closedGroups', JSON.stringify([...next]));
}

/** 菜单展示信息以 menus 表为唯一真源：按 key 取表下发的 label/icon，表里没有则回退写死值 */
function metaOf(item) {
    const key = item.perm || item.key;
    const m = auth.menuMap[key];
    return { ...item, label: m?.label || item.label, icon: m?.icon || item.icon };
}

/** 按权限过滤菜单：单项看自身 key，分组过滤子项、空组隐藏（需求 §3.1）；暂不开放的模块一并隐藏 */
const visibleMenu = computed(() =>
    MENU_TREE
        .filter((item) => !item.children ? !isMenuDisabled(item.perm || item.key) : true)
        .map((item) => {
            if (!item.children) return auth.hasMenu(item.perm || item.key) ? metaOf(item) : null;
            const children = item.children
                .filter((c) => !isMenuDisabled(c.perm || c.key) && auth.hasMenu(c.perm || c.key))
                .map(metaOf);
            return children.length ? { ...metaOf(item), children } : null;
        })
        .filter(Boolean)
);

/** 当前激活菜单 key（/users → user；/m/:key → key） */
const activeKey = computed(() => route.meta.menu || route.params.key || '');

/** 菜单项角标数：住宿办理/房卡借售/设施报修/请假列表（仅主管管理员）挂待办数（来自 /api/me，全局共享） */
function badgeOf(key) {
    return Number(auth.pendingCounts?.[key] || 0);
}

/** 顶部栏页面标题（/m/:key 占位页从 MENU_TREE 取 label） */
const pageTitle = computed(() => {
    if (route.meta.title) return route.meta.title;
    const key = route.params.key;
    if (!key) return '';
    const all = MENU_TREE.flatMap((g) => (g.children ? g.children : [g]));
    return all.find((m) => m.key === key)?.label || '模块';
});

/** 修改密码弹窗：校验原密码、新密码两次一致，成功后保持登录并同步轮换后的 CSRF token */
const pwdDialog = reactive({ visible: false, saving: false });
const pwdFormRef = ref(null);
const pwdForm = reactive({
    current_password: '',
    new_password: '',
    new_password_confirmation: '',
});
const pwdRules = {
    current_password: [{ required: true, message: '请输入原密码', trigger: 'blur' }],
    new_password: [
        { required: true, message: '请输入新密码', trigger: 'blur' },
        { min: 6, max: 64, message: '新密码需 6-64 位', trigger: 'blur' },
    ],
    new_password_confirmation: [
        { required: true, message: '请再次输入新密码', trigger: 'blur' },
        {
            validator: (_rule, value, callback) => {
                if (value !== pwdForm.new_password) callback(new Error('两次输入的新密码不一致'));
                else callback();
            },
            trigger: 'blur',
        },
    ],
};

function openPasswordDialog() {
    Object.assign(pwdForm, { current_password: '', new_password: '', new_password_confirmation: '' });
    pwdDialog.visible = true;
}

async function submitPassword() {
    if (! await pwdFormRef.value?.validate().catch(() => false)) return;
    pwdDialog.saving = true;
    try {
        const res = await http.post('/me/password', { ...pwdForm });
        setCsrfToken(res?.data?.csrf_token);
        ElMessage.success(res?.message || '密码修改成功');
        pwdDialog.visible = false;
    } finally {
        pwdDialog.saving = false;
    }
}

async function handleCommand(cmd) {
    if (cmd === 'change-password') {
        openPasswordDialog();
        return;
    }
    if (cmd !== 'logout') return;
    await ElMessageBox.confirm('确定退出登录吗？', '提示', { type: 'warning' });
    try {
        await auth.logout();
    } finally {
        // 无论后端请求成功与否（session 过期会 401/419），都强制回登录页
        router.push({ name: 'login' });
    }
}
</script>

<style scoped>
/* 菜单数字角标（挂在菜单项右侧；折叠态定位到图标右上角） */
.qt-menu-item { position: relative; }
.qt-menu-badge {
  position: absolute; top: 4px; right: 8px;
  min-width: 17px; height: 17px; padding: 0 4px;
  display: inline-flex; align-items: center; justify-content: center;
  border-radius: 9px; background: #f56c6c; color: #fff;
  font-size: 11px; line-height: 1; font-weight: 600;
}
.qt-sidebar.collapsed .qt-menu-badge { top: 2px; right: 2px; min-width: 15px; height: 15px; font-size: 10px; }

/* 顶部栏右侧：个人中心入口 + 账号下拉 */
.qt-topbar-right { display: flex; align-items: center; }

/* 顶部栏个人中心入口 */
.qt-topbar-center {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 6px 10px; margin-right: 6px;
  border-radius: 4px; font-size: 14px; color: var(--text);
  text-decoration: none;
  transition: background .15s, color .15s;
}
.qt-topbar-center:hover { background: #f5f7fa; color: var(--primary); }
.qt-topbar-center.active { color: var(--primary); background: var(--primary-bg); }

/* 顶部栏账号下拉触发 */
.qt-user-trigger {
  display: flex; align-items: center; gap: 8px; cursor: pointer;
  padding: 6px 10px; border-radius: 4px; transition: background .15s;
  font-size: 14px; color: var(--text);
}
.qt-user-trigger:hover { background: #f5f7fa; }
.qt-user-avatar {
  width: 30px; height: 30px; border-radius: 50%; background: var(--primary);
  color: #fff; display: inline-flex; align-items: center; justify-content: center;
  flex-shrink: 0;
}
.qt-user-name { font-weight: 500; }
.qt-user-role {
  font-size: 12px; color: var(--text-muted); background: #f0f2f5;
  padding: 2px 6px; border-radius: 3px;
}
</style>
