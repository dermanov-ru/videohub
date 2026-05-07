<template>
  <article class="feed-card">
    <RouterLink
      :to="video.watch_path"
      class="feed-poster"
      :class="{ 'has-thumbnail': !!video.thumbnail_path }"
      :style="posterStyle"
      @mouseenter="onEnter"
      @mouseleave="onLeave"
    >
      <video
        v-if="video.preview_path"
        ref="pv"
        class="feed-preview-video"
        :src="storageUrl(video.preview_path)"
        muted
        playsinline
        loop
        preload="metadata"
      />
      <span class="poster-glow" aria-hidden="true" />
      <span v-if="video.is_ready" class="poster-play" aria-hidden="true" />
      <span v-else class="poster-processing" aria-hidden="true" />
      <span v-if="!video.is_ready" class="poster-status">{{ video.status_label }}</span>
    </RouterLink>
    <div class="feed-content">
      <RouterLink class="category-pill" :to="`/category/${video.category_slug}`">{{
        video.category_name
      }}</RouterLink>
      <div class="feed-copy">
        <h3>{{ video.title }}</h3>
      </div>
      <div class="feed-meta-row">
        <span class="feed-meta-views">
          <span class="feed-meta-views-icon" aria-hidden="true">👁</span>
          {{ video.views_count }}
        </span>
        <span class="feed-meta-date">{{ createdLabel }}</span>
        <span v-if="video.duration_compact_label" class="feed-meta-duration">
          <span class="feed-meta-duration-icon" aria-hidden="true">🕐</span>
          {{ video.duration_compact_label }}
        </span>
      </div>
    </div>
  </article>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FeedVideo } from '@/types';
import { storageUrl as storageUrlFn } from '@/lib/api';

const props = defineProps<{
  video: FeedVideo;
}>();

const pv = ref<HTMLVideoElement | null>(null);

const posterStyle = computed(() => {
  const t = props.video.thumbnail_path;
  if (!t) return {};
  const u = storageUrlFn(t).replace(/\\/g, '/').replace(/'/g, "\\'");
  return {
    backgroundImage: `url('${u}')`,
  };
});

const createdLabel = computed(() => {
  const raw = props.video.created_at;
  const d = raw ? new Date(raw) : null;
  if (!d || Number.isNaN(d.getTime())) return '';
  return new Intl.DateTimeFormat('ru-RU', {
    day: '2-digit',
    month: '2-digit',
    year: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
});

function storageUrl(p: string | null) {
  return storageUrlFn(p);
}

function onEnter() {
  pv.value?.play().catch(() => {});
}

function onLeave() {
  if (pv.value) {
    pv.value.pause();
    pv.value.currentTime = 0;
  }
}
</script>
