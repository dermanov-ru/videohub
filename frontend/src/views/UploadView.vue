<template>
  <section class="feed-section">
    <div class="upload-layout">
      <div class="upload-showcase">
        <div>
          <p class="eyebrow">Загрузка</p>
          <h1>Отправьте исходник — очередь и worker сделают HLS</h1>
          <p class="muted">
            Сначала файл попадает в upload-service (чанки), затем регистрируется в каталоге. Если сервис недоступен,
            можно отправить файл напрямую в PHP (лимит {{ config?.upload_max_label ?? '…' }}).
          </p>
        </div>
        <div class="pipeline-card">
          <div>
            <span>1</span>
            <strong>Чанки → originals</strong>
            <p>PUT с Content-Range на upload-service</p>
          </div>
          <div>
            <span>2</span>
            <strong>Регистрация</strong>
            <p>upload_register.php создаёт запись и ставит в очередь</p>
          </div>
          <div>
            <span>3</span>
            <strong>Транскодинг</strong>
            <p>Worker пишет HLS и превью</p>
          </div>
        </div>
      </div>
      <div class="upload-card">
        <div class="upload-card-header">
          <p class="eyebrow">Форма</p>
          <h2>Параметры ролика</h2>
        </div>
        <div v-if="configError" class="alert error">
          <p>{{ configError }}</p>
        </div>
        <div v-if="message" class="alert" :class="messageOk ? 'status' : 'error'">
          <p>{{ message }}</p>
        </div>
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
            Файл
            <input ref="fileRef" type="file" :accept="config?.video_accept || 'video/*'" required @change="onFile" />
            <span v-if="file">{{ file.name }} — {{ (file.size / (1024 * 1024)).toFixed(2) }} МиБ</span>
            <span v-else class="muted">Выберите видеофайл</span>
          </label>
          <div v-if="progress > 0 && progress < 100" class="processing-progress">
            <progress :value="progress" max="100" />
            <span class="muted">{{ progress }}%</span>
          </div>
          <div style="display: flex; flex-wrap: wrap; gap: 12px">
            <button type="submit" :disabled="busy">
              {{ primaryLabel }}
            </button>
            <button type="button" class="button-secondary" :disabled="busy || !file" @click="submitMultipart">
              Только PHP (multipart)
            </button>
          </div>
        </form>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import type { AppConfig, Category } from '@/types';
import { getCategories, getConfig, invalidateFeedListCache } from '@/lib/api';
import { registerStoredUpload, uploadChunked, uploadMultipart } from '@/lib/upload';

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

const primaryLabel = computed(() => {
  const url = config.value?.upload_service_public_url?.trim();
  if (url) return 'Загрузить (чанки + регистрация)';
  return 'Загрузить (multipart)';
});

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
  const base = config.value?.upload_service_public_url?.trim();
  busy.value = true;
  progress.value = 0;
  try {
    if (base) {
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
    }
    await submitMultipart();
  } catch (e) {
    message.value = e instanceof Error ? e.message : String(e);
    messageOk.value = false;
  } finally {
    busy.value = false;
  }
}

async function submitMultipart() {
  message.value = '';
  const f = file.value;
  if (!f || categoryId.value <= 0) {
    message.value = 'Выберите файл и категорию.';
    messageOk.value = false;
    return;
  }
  busy.value = true;
  progress.value = 0;
  try {
    const fd = new FormData();
    fd.append('video', f);
    fd.append('title', title.value.trim() || f.name.replace(/\.[^.]+$/, ''));
    fd.append('category_id', String(categoryId.value));
    const res = await uploadMultipart(fd);
    progress.value = 100;
    messageOk.value = true;
    invalidateFeedListCache();
    await router.push(res.watch_url || `/watch/${res.video_id}`);
  } catch (e) {
    message.value = e instanceof Error ? e.message : String(e);
    messageOk.value = false;
  } finally {
    busy.value = false;
  }
}
</script>

<style scoped>
.button-secondary {
  display: inline-flex;
  border: 1px solid var(--border);
  border-radius: 999px;
  background: transparent;
  color: var(--text);
  cursor: pointer;
  font-weight: 700;
  padding: 12px 18px;
}
.file-drop input[type='file'] {
  margin-top: 8px;
}
</style>
