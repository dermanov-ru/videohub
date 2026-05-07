<template>
  <section class="feed-section">
    <div class="section-heading">
      <div>
        <p class="eyebrow">Администрирование</p>
        <h2>Хранилище и очередь</h2>
      </div>
      <button type="button" class="button" :disabled="busy" @click="reload">Обновить</button>
    </div>
    <div v-if="error" class="alert error">
      <p>{{ error }}</p>
    </div>
    <div v-else-if="!overview" class="muted">Загрузка…</div>
    <template v-else>
      <div class="card" style="margin-bottom: 18px">
        <p>
          Застряло в очереди / обработке:
          <strong>{{ overview.stuck_count }}</strong>
        </p>
        <p class="muted">Всего записей: {{ overview.total_count }}</p>
        <button type="button" class="button button-danger" :disabled="busy || overview.stuck_count === 0" @click="dropStuck">
          Сбросить застрявшие
        </button>
      </div>
      <div v-if="msg" class="alert" :class="msgOk ? 'status' : 'error'">
        <p>{{ msg }}</p>
      </div>
      <div class="card">
        <h3>Все видео</h3>
        <div class="video-list" style="gap: 10px">
          <div
            v-for="v in overview.all_videos"
            :key="v.id"
            class="video-card"
            style="flex-wrap: wrap; justify-content: space-between"
          >
            <div>
              <strong>{{ v.title }}</strong>
              <p class="muted">{{ v.id }} · {{ v.status_label }}</p>
            </div>
            <button type="button" class="button button-danger" :disabled="busy" @click="deleteOne(v.id)">Удалить</button>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import type { FeedVideo } from '@/types';
import { invalidateFeedListCache } from '@/lib/api';

interface Overview {
  stuck_count: number;
  total_count: number;
  stuck_videos: FeedVideo[];
  all_videos: FeedVideo[];
  storage: Record<string, unknown>;
}

const overview = ref<Overview | null>(null);
const error = ref('');
const busy = ref(false);
const msg = ref('');
const msgOk = ref(false);

async function reload() {
  error.value = '';
  try {
    const r = await fetch('/api/admin/overview');
    if (!r.ok) throw new Error(`HTTP ${r.status}`);
    overview.value = (await r.json()) as Overview;
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e);
    overview.value = null;
  }
}

async function postAction(body: object) {
  busy.value = true;
  msg.value = '';
  try {
    const r = await fetch('/api/admin/actions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    });
    const data = (await r.json()) as { ok?: boolean; error?: string; dropped?: number };
    if (!r.ok || data.ok === false) {
      throw new Error(data.error || `HTTP ${r.status}`);
    }
    msgOk.value = true;
    msg.value = typeof data.dropped === 'number' ? `Удалено записей: ${data.dropped}` : 'Готово.';
    invalidateFeedListCache();
    await reload();
  } catch (e) {
    msgOk.value = false;
    msg.value = e instanceof Error ? e.message : String(e);
  } finally {
    busy.value = false;
  }
}

function dropStuck() {
  void postAction({ action: 'drop_stuck' });
}

function deleteOne(videoId: string) {
  if (!confirm(`Удалить видео ${videoId}?`)) return;
  void postAction({ action: 'delete_one', video_id: videoId });
}

onMounted(reload);
</script>
