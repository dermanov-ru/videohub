<template>
  <div v-if="state === 'loading'" class="alert status"><p>Проверяем вход…</p></div>
  <div v-else-if="state === 'off'" class="alert error"><p>Вход не настроен: загрузка закрыта.</p></div>
  <template v-else-if="user && (!requireOwner || user.owner)">
    <p class="muted login-line">
      Вы вошли как <strong>{{ user.name }}</strong>
      <a href="#" @click.prevent="onLogout">Выйти</a>
    </p>
    <slot :user="user" />
  </template>
  <div v-else-if="user" class="alert error">
    <p>Этот раздел только для владельца. Вы вошли как {{ user.name }}.</p>
    <p><a href="#" @click.prevent="onLogout">Выйти</a></p>
  </div>
  <div v-else class="login-card">
    <p>{{ requireOwner ? 'Раздел для владельца.' : 'Загружать видео можно после входа.' }} Вход через Telegram-бота, без пароля.</p>
    <div v-if="error" class="alert error"><p>{{ error }}</p></div>
    <template v-if="link">
      <p>
        Откройте бота и нажмите «Войти»:
        <a :href="link" target="_blank" rel="noopener">{{ link }}</a>
      </p>
      <p class="muted">Ждём подтверждения в Telegram…</p>
    </template>
    <button v-else type="button" :disabled="busy" @click="onLogin">Войти через Telegram</button>
  </div>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue';
import { getConfig } from '@/lib/api';
import { fetchMe, logout, pollLogin, startLogin, type AuthUser } from '@/lib/auth';

const props = defineProps<{ requireOwner?: boolean }>();
const emit = defineEmits<{ ready: [user: AuthUser] }>();

const state = ref<'loading' | 'off' | 'ready'>('loading');
const api = ref('');
const user = ref<AuthUser | null>(null);
const link = ref('');
const error = ref('');
const busy = ref(false);
let timer: ReturnType<typeof setTimeout> | null = null;

// Раздел открылся: сообщаем странице, чтобы она загрузила данные уже с токеном.
watch(user, (u) => {
  if (u && (!props.requireOwner || u.owner)) emit('ready', u);
});

onMounted(async () => {
  try {
    const cfg = await getConfig();
    if (!cfg.auth_api_url) {
      state.value = 'off';
      return;
    }
    api.value = cfg.auth_api_url;
    user.value = await fetchMe(api.value);
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e);
  }
  state.value = 'ready';
});

onUnmounted(() => {
  if (timer) clearTimeout(timer);
});

async function onLogin() {
  error.value = '';
  busy.value = true;
  try {
    const { nonce, link: url } = await startLogin(api.value);
    link.value = url;
    window.open(url, '_blank', 'noopener');
    const started = Date.now();
    const tick = async () => {
      try {
        if (await pollLogin(api.value, nonce)) {
          link.value = '';
          user.value = await fetchMe(api.value);
          return;
        }
        if (Date.now() - started > 10 * 60_000) throw new Error('Ссылка для входа устарела, начните заново');
        timer = setTimeout(tick, 2000);
      } catch (e) {
        link.value = '';
        error.value = e instanceof Error ? e.message : String(e);
      }
    };
    timer = setTimeout(tick, 2000);
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e);
  } finally {
    busy.value = false;
  }
}

async function onLogout() {
  await logout(api.value);
  user.value = null;
}
</script>

<style scoped>
.login-card {
  display: grid;
  gap: 12px;
}
.login-card a,
.login-line a {
  word-break: break-all;
}
.login-line a {
  margin-left: 8px;
}
</style>
