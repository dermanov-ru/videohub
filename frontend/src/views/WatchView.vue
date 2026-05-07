<template>
  <section class="feed-section">
    <div v-if="loadError" class="alert error">
      <p>{{ loadError }}</p>
    </div>
    <div v-else-if="!detail" class="muted">Загрузка…</div>
    <template v-else>
      <div class="hero watch-hero">
        <div>
          <RouterLink class="category-pill" :to="`/category/${detail.category_slug}`">{{
            detail.category_name
          }}</RouterLink>
          <h1>{{ detail.title }}</h1>
          <p class="muted">{{ detail.original_filename }}</p>
        </div>
      </div>

      <div class="watch-layout">
        <div class="watch-player-card">
          <div v-if="detail.is_ready && playlistSrc" class="watch-player-shell">
            <video
              ref="videoRef"
              controls
              playsinline
              preload="metadata"
              class="watch-video"
              @play="onPlay"
            />
          </div>
          <div v-else class="watch-status-card">
            <span class="poster-label">{{ statusLabel }}</span>
            <p class="processing-eta">{{ statusHint }}</p>
            <div class="processing-progress">
              <progress :value="poll?.progress_percent ?? detail.progress_percent" max="100" />
            </div>
            <p v-if="detail.status === 'failed' && detail.ffmpeg_log" class="feed-log">{{ detail.ffmpeg_log }}</p>
          </div>
          <div v-if="detail.is_ready" class="watch-player-message muted">
            Просмотров: {{ viewsCount ?? detail.views_count }}
          </div>
        </div>
        <aside class="watch-info-card">
          <h2>Сведения</h2>
          <p class="muted">Статус: {{ statusLabel }}</p>
          <p v-if="detail.duration_compact_label" class="muted">Длительность: {{ detail.duration_compact_label }}</p>
          <p v-if="detail.original_size_label" class="muted">Размер исходника: {{ detail.original_size_label }}</p>
          <RouterLink class="button" to="/">← В ленту</RouterLink>
        </aside>
      </div>

      <div v-if="related.length" class="feed-section">
        <div class="section-heading">
          <h2>Ещё в категории</h2>
        </div>
        <div class="video-list related-feed">
          <FeedCard v-for="v in related" :key="v.id" :video="v" />
        </div>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Hls from 'hls.js';
import type { DetailVideo, FeedVideo, VideoStatusJson } from '@/types';
import { getVideo, getVideos, storageUrl } from '@/lib/api';
import { getViewerKey } from '@/lib/viewer';
import FeedCard from '@/components/FeedCard.vue';

const props = defineProps<{ id: string }>();

const detail = ref<DetailVideo | null>(null);
const loadError = ref('');
const poll = ref<VideoStatusJson | null>(null);
const videoRef = ref<HTMLVideoElement | null>(null);
const viewsCount = ref<number | null>(null);
let pollTimer: ReturnType<typeof setInterval> | null = null;
let hls: Hls | null = null;
let recorded = false;

const playlistSrc = computed(() => {
  const d = detail.value;
  if (!d?.hls_playlist_path) return '';
  return storageUrl(d.hls_playlist_path);
});

const statusLabel = computed(() => poll.value?.label ?? detail.value?.status_label ?? '…');

const statusHint = computed(() => {
  const st = poll.value?.status ?? detail.value?.status;
  if (st === 'failed') return 'Обработка завершилась с ошибкой.';
  if (st === 'ready') return '';
  return 'Идёт подготовка потока HLS…';
});

const related = ref<FeedVideo[]>([]);

async function loadDetail() {
  loadError.value = '';
  try {
    detail.value = await getVideo(props.id);
    const all = await getVideos(detail.value.category_slug);
    related.value = all.filter((v) => v.id !== props.id).slice(0, 6);
  } catch (e) {
    loadError.value = e instanceof Error ? e.message : String(e);
    detail.value = null;
  }
}

async function pollStatus() {
  try {
    const r = await fetch(`/status.php?id=${encodeURIComponent(props.id)}`);
    if (!r.ok) return;
    poll.value = (await r.json()) as VideoStatusJson;
    if (poll.value.status === 'ready' && detail.value) {
      detail.value = { ...detail.value, is_ready: true, status: 'ready', status_label: poll.value.label };
      stopPoll();
      attachHls();
    }
    if (poll.value.status === 'failed' && detail.value) {
      detail.value = {
        ...detail.value,
        is_ready: false,
        status: 'failed',
        status_label: poll.value.label,
        ffmpeg_log: poll.value.ffmpeg_log || detail.value.ffmpeg_log,
      };
      stopPoll();
    }
  } catch {
    /* ignore */
  }
}

function stopPoll() {
  if (pollTimer) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
}

function destroyHls() {
  if (hls) {
    hls.destroy();
    hls = null;
  }
}

function attachHls() {
  const el = videoRef.value;
  const src = playlistSrc.value;
  if (!el || !src) return;
  destroyHls();
  if (Hls.isSupported()) {
    hls = new Hls({ enableWorker: true });
    hls.loadSource(src);
    hls.attachMedia(el);
  } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
    el.src = src;
  } else {
    loadError.value = 'HLS не поддерживается в этом браузере.';
  }
}

function onPlay() {
  if (recorded) return;
  recorded = true;
  const fd = new FormData();
  fd.append('video_id', props.id);
  fd.append('viewer_key', getViewerKey());
  fetch('/view.php', { method: 'POST', body: fd })
    .then((r) => r.json())
    .then((j: { views_count?: number }) => {
      if (typeof j.views_count === 'number') viewsCount.value = j.views_count;
    })
    .catch(() => {});
}

watch([playlistSrc, () => detail.value?.is_ready], async () => {
  if (detail.value?.is_ready && playlistSrc.value) {
    await nextTick();
    attachHls();
  }
});

onMounted(async () => {
  await loadDetail();
  if (!detail.value) return;
  viewsCount.value = detail.value.views_count;
  if (detail.value.is_ready) {
    await nextTick();
    attachHls();
    return;
  }
  await pollStatus();
  pollTimer = setInterval(pollStatus, 2000);
});

watch(
  () => props.id,
  async () => {
    stopPoll();
    destroyHls();
    recorded = false;
    poll.value = null;
    await loadDetail();
    if (!detail.value) return;
    viewsCount.value = detail.value.views_count;
    if (detail.value.is_ready) {
      await nextTick();
      attachHls();
      return;
    }
    await pollStatus();
    pollTimer = setInterval(pollStatus, 2000);
  },
);

onBeforeUnmount(() => {
  stopPoll();
  destroyHls();
});
</script>

<style scoped>
.watch-player-shell {
  background: #000;
}
.watch-video {
  display: block;
  width: 100%;
  max-height: 76vh;
}
.feed-log {
  white-space: pre-wrap;
  font-size: 12px;
  max-height: 240px;
  overflow: auto;
}
</style>
