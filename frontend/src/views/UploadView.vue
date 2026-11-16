<template>
  <section class="feed-section">
    <div class="upload-layout">
      <div class="upload-showcase">
        <div>
          <p class="eyebrow">Async video pipeline</p>
          <h1>Загрузить видео</h1>
          <p class="muted">
            Видео попадёт в RabbitMQ, worker создаст HLS и thumbnail, а статус обработки будет обновляться автоматически.
          </p>
        </div>
        <div class="pipeline-card">
          <div>
            <span>1</span>
            <strong>Upload</strong>
            <p>Файл сохраняется на сервер</p>
          </div>
          <div>
            <span>2</span>
            <strong>Queue</strong>
            <p>Job уходит в RabbitMQ</p>
          </div>
          <div>
            <span>3</span>
            <strong>Worker</strong>
            <p>FFmpeg генерирует HLS и preview</p>
          </div>
        </div>
      </div>
      <div class="upload-card">
        <div class="upload-card-header">
          <p class="eyebrow">Новый ролик</p>
          <h2>Добавить в ленту</h2>
          <p class="muted">Поддерживаются популярные видеоформаты до {{ config?.upload_max_label ?? '…' }}.</p>
        </div>
        <div v-if="configError" class="alert error">
          <p>{{ configError }}</p>
        </div>
        <div v-if="message" class="alert" :class="messageOk ? 'status' : 'error'">
          <p>{{ message }}</p>
        </div>
        <LoginGate>
        <form class="upload-form form" @submit.prevent="onSubmit">
          <label>
            Название
            <input v-model="title" type="text" autocomplete="off" placeholder="Название видео" />
          </label>
          <label>
            Категория
            <select v-model.number="categoryId" required>
              <option disabled :value="0">Выберите категорию</option>
              <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
          </label>
          <label class="file-drop">
            <span class="file-drop-icon">Видео</span>
            <strong id="file-drop-title">Выберите видео или перетащите файл</strong>
            <span id="file-drop-name">
              <template v-if="file">{{ file.name }} — {{ (file.size / (1024 * 1024)).toFixed(2) }} МиБ</template>
              <template v-else>Файл ещё не выбран</template>
            </span>
            <input ref="fileRef" type="file" :accept="config?.video_accept || 'video/*'" required @change="onFile" />
          </label>
          <div v-if="busy || (progress > 0 && progress <= 100)" class="upload-progress">
            <div class="upload-progress-header">
              <span>{{ busy ? 'Загрузка…' : 'Готово' }}</span>
              <strong>{{ progress }}%</strong>
            </div>
            <progress :value="progress" max="100" />
            <p class="muted">Не закрывайте страницу до завершения загрузки файла.</p>
          </div>
          <div style="display: flex; flex-wrap: wrap; gap: 12px">
            <button type="submit" :disabled="busy">
              Загрузить
            </button>
          </div>
        </form>
        </LoginGate>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import type { AppConfig, Category } from '@/types';
import { getCategories, getConfig, invalidateFeedListCache } from '@/lib/api';
import { registerStoredUpload, uploadChunked } from '@/lib/upload';
import LoginGate from '@/components/LoginGate.vue';

const router = useRouter();
const config = ref<AppConfig | null>(null);
const categories = ref<Category[]>([]);
const configError = ref('');
const title = ref('');
const categoryId = ref(0);
const file = ref<File | null>(null);
const fileRef = ref<HTMLInputElement | null>(null);
const busy = ref(false);
const progress = ref(0);
const message = ref('');
const messageOk = ref(false);
const chunkedUrl = computed(() => config.value?.upload_service_public_url?.trim() || '');

function onFile() {
  const f = fileRef.value?.files?.[0];
  file.value = f ?? null;
}

onMounted(async () => {
  try {
    const [cfg, cats] = await Promise.all([getConfig(), getCategories()]);
    config.value = cfg;
    categories.value = cats;
    if (cats.length && categoryId.value === 0) {
      categoryId.value = cats[0].id;
    }
  } catch (e) {
    configError.value = e instanceof Error ? e.message : String(e);
  }
});

async function onSubmit() {
  message.value = '';
  const f = file.value;
  if (!f || categoryId.value <= 0) {
    message.value = 'Выберите файл и категорию.';
    messageOk.value = false;
    return;
  }
  const base = chunkedUrl.value;
  if (!base) {
    message.value = 'Чанковая загрузка не настроена: задайте UPLOAD_SERVICE_PUBLIC_URL.';
    messageOk.value = false;
    return;
  }
  busy.value = true;
  progress.value = 0;
  try {
    const { upload_id, extension } = await uploadChunked(f, base, (p) => {
      progress.value = p;
    });
    progress.value = 100;
    const safeTitle = title.value.trim() || f.name.replace(/\.[^.]+$/, '');
    const res = await registerStoredUpload({
      upload_id,
      title: safeTitle,
      category_id: categoryId.value,
      original_filename: f.name,
      original_extension: extension,
    });
    message.value = `Готово. Открываем просмотр…`;
    messageOk.value = true;
    invalidateFeedListCache();
    await router.push(res.watch_url || `/watch/${res.video_id}`);
    return;
  } catch (e) {
    message.value = e instanceof Error ? e.message : String(e);
    messageOk.value = false;
  } finally {
    busy.value = false;
  }
}
</script>

<style scoped>
.file-drop input[type='file'] {
  margin-top: 8px;
}
</style>
