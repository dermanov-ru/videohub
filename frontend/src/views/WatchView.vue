<template>
  <section class="feed-section">
    <div v-if="loadError" class="alert error">
      <p>{{ loadError }}</p>
    </div>
    <div v-else-if="!detail" class="muted">Загрузка…</div>
    <template v-else>
      <RouterLink class="category-pill" :to="`/category/${detail.category_slug}`">{{ detail.category_name }}</RouterLink>
      <section class="card">
        <h1 class="watch-title">{{ detail.title }}</h1>

        <div v-if="!detail.is_ready" class="alert warning status-panel">
          <span>Видео сейчас имеет статус: <strong>{{ statusLabel }}</strong>.</span>
          <span class="muted">Страница обновится автоматически, когда HLS будет готов.</span>
        </div>

        <div v-if="!detail.is_ready" class="processing-progress">
          <div class="upload-progress-header">
            <span>Прогресс обработки</span>
            <strong>{{ poll?.progress_percent ?? detail.progress_percent }}%</strong>
          </div>
          <progress :value="poll?.progress_percent ?? detail.progress_percent" max="100" />
          <p class="muted" id="processing-progress-details">
            {{
              poll?.status === 'failed'
                ? 'Обработка завершилась ошибкой.'
                : 'Worker обновляет прогресс по мере обработки видео.'
            }}
          </p>
          <p v-if="etaText" class="processing-eta muted" id="processing-eta">{{ etaText }}</p>
        </div>

        <div v-if="detail.is_ready && playlistSrc" class="watch-player-card">
          <video
            ref="videoRef"
            id="player"
            controls
            playsinline
            preload="metadata"
            class="watch-video"
            @play="onPlay"
          />
        </div>

        <div class="watch-actions">
          <div class="watch-action">
            <span class="watch-action-icon" aria-hidden="true">👁</span>
            <span>Просмотры</span>
            <strong id="views-count">{{ viewsCount ?? detail.views_count }}</strong>
          </div>
          <button
            v-if="detail.is_ready && playlistSrc"
            type="button"
            class="watch-action"
            :disabled="prefetchBusy"
            @click="onPrefetchClick"
          >
            <span class="watch-action-icon" aria-hidden="true">⬇</span>
            <span>{{ prefetchBusy ? 'Скачивание' : 'Чанки' }}</span>
            <strong>
              <template v-if="prefetchBusy">{{ prefetchPercent }}%</template>
              <template v-else-if="prefetchDone">Готово</template>
              <template v-else>Скачать все</template>
            </strong>
          </button>
          <a
            v-if="detail.original_path"
            class="watch-action"
            :href="storageUrl(detail.original_path)"
            :download="detail.original_filename"
          >
            <span class="watch-action-icon" aria-hidden="true">↓</span>
            <span>Оригинал</span>
            <strong>Скачать</strong>
          </a>
        </div>
        <p v-if="prefetchHint" class="muted" id="prefetch-hint">{{ prefetchHint }}</p>

        <p class="watch-detail-stats muted">
          Оригинал: {{ detail.original_size_label ?? '—' }}<br />
          Обработка: {{ detail.processing_duration_label ?? '—' }}<br />
          Сегментов HLS: {{ detail.hls_segment_count_label ?? '—' }}
        </p>

        <details v-if="ffmpegLogShown" open>
          <summary>FFmpeg log</summary>
          <pre class="feed-log">{{ ffmpegLog }}</pre>
        </details>

        <p v-if="playerMessage" id="player-message" class="muted">{{ playerMessage }}</p>
      </section>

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
import { prefetchHlsVod, type HlsPrefetchProgress } from '@/lib/hlsPrefetch';
import FeedCard from '@/components/FeedCard.vue';

const props = defineProps<{ id: string }>();

const detail = ref<DetailVideo | null>(null);
const loadError = ref('');
const poll = ref<VideoStatusJson | null>(null);
const videoRef = ref<HTMLVideoElement | null>(null);
const viewsCount = ref<number | null>(null);
const playerMessage = ref('');
let pollTimer: ReturnType<typeof setInterval> | null = null;
let hls: Hls | null = null;
let recorded = false;
const prefetchBusy = ref(false);
const prefetchDone = ref(false);
const prefetchProgress = ref<HlsPrefetchProgress | null>(null);
const prefetchError = ref('');
let prefetchAbort: AbortController | null = null;

const playlistSrc = computed(() => {
  const d = detail.value;
  if (!d?.hls_playlist_path) return '';
  return storageUrl(d.hls_playlist_path);
});

const prefetchPercent = computed(() => {
  const p = prefetchProgress.value;
  if (!p || p.totalSegments <= 0) return 0;
  return Math.max(0, Math.min(100, Math.round((p.doneSegments / p.totalSegments) * 100)));
});

const prefetchHint = computed(() => {
  if (prefetchError.value) return prefetchError.value;
  if (prefetchDone.value) return 'Чанки скачаны (best-effort). Не обновляйте страницу — тогда воспроизведение часто продолжится оффлайн.';
  const p = prefetchProgress.value;
  if (!prefetchBusy.value || !p) return '';
  const bytes = p.doneBytes;
  const total = p.totalBytes;
  const mb = (n: number) => `${(n / (1024 * 1024)).toFixed(1)} МиБ`;
  const tail = total && total > 0 ? `, ~${mb(total)}` : '';
  return `Скачано: ${p.doneSegments}/${p.totalSegments}${tail} (получено ${mb(bytes)}).`;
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
    playerMessage.value = 'Используется HLS.js playback.';
  } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
    el.src = src;
    playerMessage.value = '';
  } else {
    loadError.value = 'HLS не поддерживается в этом браузере.';
    playerMessage.value = 'Ваш браузер не поддерживает HLS playback.';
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

async function onPrefetchClick() {
  if (prefetchBusy.value) {
    prefetchAbort?.abort();
    return;
  }
  const src = playlistSrc.value;
  if (!src) return;
  prefetchError.value = '';
  prefetchDone.value = false;
  prefetchProgress.value = null;
  prefetchBusy.value = true;
  prefetchAbort = new AbortController();
  try {
    const res = await prefetchHlsVod(src, {
      concurrency: 4,
      signal: prefetchAbort.signal,
      onProgress: (p) => {
        prefetchProgress.value = p;
      },
    });
    if (res.failedSegments > 0) {
      prefetchError.value = `Скачано с ошибками: ${res.failedSegments} сегм. (часть может не открыться оффлайн).`;
    } else {
      prefetchDone.value = true;
    }
  } catch (e) {
    const msg = e instanceof Error ? e.message : String(e);
    if (msg.includes('AbortError')) {
      prefetchError.value = 'Скачивание отменено.';
    } else {
      prefetchError.value = `Ошибка скачивания чанков: ${msg}`;
    }
  } finally {
    prefetchBusy.value = false;
    prefetchAbort = null;
  }
}

function formatEtaRounded(seconds: number): string | null {
  if (!Number.isFinite(seconds) || seconds <= 0) return null;
  const s = Math.round(seconds);
  if (s < 45) return `~${Math.max(5, s)} с`;
  if (s < 90) return '~1 мин';
  const minutes = Math.round(s / 60);
  if (minutes < 60) return `~${minutes} мин`;
  const h = Math.floor(s / 3600);
  const restMin = Math.round((s % 3600) / 60);
  if (restMin === 0) return `~${h} ч`;
  return `~${h} ч ${restMin} мин`;
}

function heuristicTotalSeconds(durationSec: number, sizeBytes: number): number {
  const base = 25 + 0.22 * durationSec;
  let extra = 0;
  if (sizeBytes > 500 * 1024 * 1024) extra += 120;
  else if (sizeBytes > 100 * 1024 * 1024) extra += 40;
  return Math.max(30, base + extra);
}

const etaText = computed(() => {
  const data = poll.value;
  const st = data?.status ?? detail.value?.status;
  if (st === 'queued') {
    return 'В очереди: ориентировочное время появится после старта обработки (зависит от загрузки сервера и длины ролика).';
  }
  if (st !== 'processing' || !data) {
    return '';
  }

  const p = Number(data.progress_percent);
  const started = data.processing_started_at ? Date.parse(data.processing_started_at) : Number.NaN;
  const dur = data.duration_seconds != null ? Number(data.duration_seconds) : null;
  const sizeBytes = data.original_size_bytes != null ? Number(data.original_size_bytes) : 0;

  let linearEta: number | null = null;
  if (Number.isFinite(started) && p >= 8) {
    const elapsedSec = (Date.now() - started) / 1000;
    if (elapsedSec > 3) {
      const pEff = Math.max(p, 8);
      linearEta = (elapsedSec * (100 - p)) / pEff;
    }
  }

  let heuristicEta: number | null = null;
  if (dur != null && dur > 0 && p < 100) {
    const total = heuristicTotalSeconds(dur, sizeBytes);
    heuristicEta = (total * (100 - p)) / 100;
  }

  const etaSec =
    linearEta != null && heuristicEta != null ? Math.max(linearEta, heuristicEta) : (linearEta ?? heuristicEta);
  if (etaSec == null || !Number.isFinite(etaSec)) {
    if (p < 8) return 'Ориентировочное время станет понятнее, когда прогресс вырастет (кодирование только началось).';
    return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
  }

  const capped = Math.min(etaSec, 6 * 3600);
  const formatted = formatEtaRounded(capped);
  if (!formatted) return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
  return `Примерно осталось: ${formatted} (ориентировочно: прогресс распределён неравномерно).`;
});

const ffmpegLog = computed(() => poll.value?.ffmpeg_log || detail.value?.ffmpeg_log || '');
const ffmpegLogShown = computed(() => ffmpegLog.value.trim() !== '');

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
  prefetchAbort?.abort();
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
