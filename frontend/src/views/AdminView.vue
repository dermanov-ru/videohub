<template>
  <section class="feed-section">
    <LoginGate require-owner @ready="reload">
    <header class="hero social-hero">
      <div>
        <p class="eyebrow">Админка</p>
        <h1>Админка</h1>
        <p class="muted">
          Сброс зависших в очереди/обработке и полный список роликов с удалением по одному. Удаление снимает запись из
          базы и файлы оригинала, HLS, превью и thumbnail.
        </p>
        <div v-if="overview" class="admin-storage-summary">
          <p class="admin-storage-summary-total">
            Всего файлов в <code class="admin-code">public/storage</code>:
            <strong>{{ bytesLabel(overview.storage.total) }}</strong>
          </p>
          <ul class="admin-storage-breakdown muted">
            <li>
              Оригиналы (готовые файлы): <strong>{{ bytesLabel(overview.storage.originals_completed) }}</strong>
            </li>
            <li>
              Незавершённые загрузки Go (<code class="admin-code">*.part</code>): <strong>{{ bytesLabel(overview.storage.originals_partial) }}</strong>
            </li>
            <li>
              HLS (плейлисты и сегменты <code class="admin-code">.ts</code>): <strong>{{ bytesLabel(overview.storage.hls) }}</strong>
            </li>
            <li>Постеры: <strong>{{ bytesLabel(overview.storage.thumbnails) }}</strong></li>
            <li>Превью для ленты: <strong>{{ bytesLabel(overview.storage.previews) }}</strong></li>
          </ul>
          <p class="muted admin-storage-footnote">
            По таблице ниже (сумма по роликам в БД): оригиналы {{ bytesLabel(overview.storage_listed_sums.originals) }},
            HLS {{ bytesLabel(overview.storage_listed_sums.hls) }}, постер + превью
            {{ bytesLabel(overview.storage_listed_sums.thumb_preview) }}. Расхождение с шапкой возможно из‑за
            «осиротевших» файлов без записи в MySQL.
          </p>
        </div>
      </div>
    </header>

    <div class="section-heading">
      <div>
        <p class="eyebrow">Действия</p>
        <h2>Очередь и чистка</h2>
      </div>
      <button type="button" class="button" :disabled="busy" @click="reload">Обновить</button>
    </div>
    <div v-if="error" class="alert error">
      <p>{{ error }}</p>
    </div>
    <div v-else-if="!overview" class="muted">Загрузка…</div>
    <template v-else>
      <div v-if="msg" class="alert" :class="msgOk ? 'status' : 'error'">
        <p>{{ msg }}</p>
      </div>

      <h2 style="margin: 0 0 0.75rem">Зависшие видео</h2>
      <div v-if="overview.stuck_videos.length === 0" class="card empty-state">
        <h3>Нет роликов в очереди или обработке</h3>
        <p class="muted">Все задачи завершены или ещё не созданы.</p>
      </div>
      <section v-else class="card">
        <p class="muted" style="margin-top: 0">Статусы «в очереди» и «обработка».</p>
        <button type="button" class="button" :disabled="busy" @click="dropStuck">
          Сбросить все зависшие ({{ overview.stuck_count }})
        </button>
        <div style="margin-top: 2rem; overflow-x: auto">
          <table class="admin-table" style="width: 100%; border-collapse: collapse">
            <thead>
              <tr>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">ID</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Название</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Статус</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">%</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Оригинал</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">HLS</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Постер / превью</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Создано</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="v in overview.stuck_videos" :key="v.id">
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); font-family: monospace; font-size: 0.85rem">
                  {{ v.id }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">{{ v.title }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">{{ v.status_label }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right">{{ v.progress_percent }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).original_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).hls_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).thumb_preview_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">
                  {{ (v as any).created_label ?? '' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="card" style="margin-top: 2rem">
        <h2 style="margin-top: 0">Все видео</h2>
        <p class="muted" style="margin-bottom: 1rem">Всего: <strong>{{ overview.total_count }}</strong></p>
        <div v-if="overview.all_videos.length === 0" class="muted">В базе пока нет роликов.</div>
        <div v-else style="overflow-x: auto">
          <table class="admin-table" style="width: 100%; border-collapse: collapse">
            <thead>
              <tr>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">ID</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Название</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Статус</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">%</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Оригинал</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">HLS</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Постер / превью</th>
                <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)">Создано</th>
                <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333)"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="v in overview.all_videos" :key="v.id">
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); font-family: monospace; font-size: 0.85rem">
                  {{ v.id }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">{{ v.title }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">{{ v.status_label }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right">{{ v.progress_percent }}</td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).original_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).hls_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right; white-space: nowrap">
                  {{ (v as any).thumb_preview_label ?? '—' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%)">
                  {{ (v as any).created_label ?? '' }}
                </td>
                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right">
                  <button
                    type="button"
                    class="button button-danger"
                    style="font-size: 0.85rem; padding: 0.35rem 0.65rem"
                    :disabled="busy"
                    @click="deleteOne(v.id)"
                  >
                    Удалить
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
      </LoginGate>
  </section>
</template>

<script setup lang="ts">
import { ref } from 'vue';
import type { FeedVideo } from '@/types';
import { invalidateFeedListCache } from '@/lib/api';
import { authHeaders, errorText } from '@/lib/auth';
import LoginGate from '@/components/LoginGate.vue';

interface StorageTotals {
  total: number;
  originals_completed: number;
  originals_partial: number;
  hls: number;
  thumbnails: number;
  previews: number;
  derived: number;
}

interface Overview {
  stuck_count: number;
  total_count: number;
  stuck_videos: Array<FeedVideo & Record<string, unknown>>;
  all_videos: Array<FeedVideo & Record<string, unknown>>;
  storage: StorageTotals;
  storage_listed_sums: { originals: number; hls: number; thumb_preview: number };
}

const overview = ref<Overview | null>(null);
const error = ref('');
const busy = ref(false);
const msg = ref('');
const msgOk = ref(false);

async function reload() {
  error.value = '';
  try {
    const r = await fetch('/api/admin/overview', { headers: authHeaders() });
    if (!r.ok) throw new Error(await errorText(r, `HTTP ${r.status}`));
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
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...authHeaders() },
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

function bytesLabel(bytes: number): string {
  const units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
  let size = Number(bytes || 0);
  let u = 0;
  while (size >= 1024 && u < units.length - 1) {
    size /= 1024;
    u += 1;
  }
  if (u === 0) return `${Math.round(size)} ${units[0]}`;
  const fixed = size >= 10 ? size.toFixed(0) : size.toFixed(1);
  return `${fixed} ${units[u]}`;
}

</script>
