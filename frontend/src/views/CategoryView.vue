<template>
  <section class="feed-section">
    <div v-if="error" class="alert error">
      <p>{{ error }}</p>
    </div>
    <div v-else-if="loading" class="muted">Загрузка…</div>
    <template v-else>
      <div class="section-heading">
        <div>
          <p class="eyebrow">Категория</p>
          <h2>{{ categoryName }}</h2>
        </div>
        <RouterLink class="button" to="/">Все категории</RouterLink>
      </div>
      <div class="feed-layout">
        <aside class="category-sidebar">
          <p class="eyebrow">Категории</p>
          <div class="category-menu">
            <RouterLink class="category-link" to="/" exact-active-class="active">
              <span>Все видео</span>
              <strong>{{ totalVideos }}</strong>
            </RouterLink>
            <RouterLink
              v-for="c in visibleCategories"
              :key="c.id"
              class="category-link"
              :to="`/category/${c.slug}`"
              active-class="active"
            >
              <span>{{ c.name }}</span>
              <strong>{{ c.videos_count }}</strong>
            </RouterLink>
          </div>
        </aside>
        <div>
          <div v-if="videos.length === 0" class="card empty-state">
            <p class="muted">В этой категории пока нет видео.</p>
            <RouterLink class="button" to="/upload">Загрузить видео</RouterLink>
          </div>
          <div v-else class="video-list social-feed">
            <FeedCard v-for="v in videos" :key="v.id" :video="v" />
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import type { Category, FeedVideo } from '@/types';
import { getCategories, getVideos } from '@/lib/api';
import FeedCard from '@/components/FeedCard.vue';

const props = defineProps<{ slug: string }>();

const categories = ref<Category[]>([]);
const videos = ref<FeedVideo[]>([]);
const loading = ref(true);
const error = ref('');

const totalVideos = computed(() => categories.value.reduce((s, c) => s + c.videos_count, 0));
const visibleCategories = computed(() => categories.value.filter((c) => c.videos_count > 0));

const categoryName = computed(() => {
  const c = categories.value.find((x) => x.slug === props.slug);
  return c?.name ?? props.slug;
});

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [cats, vids] = await Promise.all([getCategories(), getVideos(props.slug)]);
    categories.value = cats;
    videos.value = vids;
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e);
  } finally {
    loading.value = false;
  }
}

onMounted(load);
watch(() => props.slug, load);
</script>
