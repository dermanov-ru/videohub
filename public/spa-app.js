/* global Vue, VueRouter, Hls */
(function () {
  const { createApp, ref, computed, watch, onMounted, onBeforeUnmount, nextTick } = Vue;
  const { createRouter, createWebHistory, useRoute, useRouter } = VueRouter;

  function storageUrl(path) {
    if (!path) return '';
    if (path.startsWith('http')) return path;
    return path.startsWith('/') ? path : '/' + path;
  }

  function getViewerKey() {
    const k = 'videohub_viewer_key';
    let v = localStorage.getItem(k);
    if (!v || v.length < 16) {
      const bytes = new Uint8Array(24);
      crypto.getRandomValues(bytes);
      v = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
      localStorage.setItem(k, v);
    }
    return v;
  }

  async function uploadChunked(file, baseUrl, onProgress) {
    const clean = baseUrl.replace(/\/$/, '');
    const create = await fetch(clean + '/v1/uploads', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        filename: file.name,
        total_size: file.size,
        content_type: file.type || 'application/octet-stream',
      }),
    });
    if (!create.ok) {
      const err = await create.json().catch(() => ({}));
      throw new Error(err.error || 'create upload: ' + create.status);
    }
    const session = await create.json();
    const chunkSize = Math.max(256 * 1024, Number(session.chunk_size_hint) || 8 * 1024 * 1024);
    let offset = 0;
    const total = file.size;
    while (offset < total) {
      const end = Math.min(offset + chunkSize, total) - 1;
      const blob = file.slice(offset, end + 1);
      const cr = 'bytes ' + offset + '-' + end + '/' + total;
      const put = await fetch(clean + '/v1/uploads/' + session.upload_id + '/chunk', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/octet-stream', 'Content-Range': cr },
        body: blob,
      });
      if (!put.ok) {
        const err = await put.json().catch(() => ({}));
        throw new Error(err.error || 'chunk: ' + put.status);
      }
      offset = end + 1;
      if (onProgress) onProgress(Math.min(100, Math.round((offset / total) * 100)));
    }
    const done = await fetch(clean + '/v1/uploads/' + session.upload_id + '/complete', {
      method: 'POST',
      headers: { Accept: 'application/json' },
    });
    if (!done.ok) {
      const err = await done.json().catch(() => ({}));
      throw new Error(err.error || 'complete: ' + done.status);
    }
    const completed = await done.json();
    return { upload_id: completed.upload_id, extension: completed.extension };
  }

  async function registerStoredUpload(body) {
    const r = await fetch('/upload_register.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    });
    const data = await r.json();
    if (!r.ok || !data.ok) throw new Error((data.errors && data.errors[0]) || 'register failed');
    return { video_id: data.video_id, watch_url: data.watch_url };
  }

  async function uploadMultipart(form) {
    const r = await fetch('/api/upload', { method: 'POST', body: form });
    const data = await r.json();
    if (!r.ok || !data.ok) throw new Error((data.errors && data.errors[0]) || 'multipart failed');
    return { video_id: data.video_id, watch_url: data.watch_url };
  }

  /** Кэш ленты: без этого каждый переход снова тянет все видео и категории с сервера. */
  const FEED_CACHE_MS = 30000;
  const feedCache = {
    categories: null,
    categoriesAt: 0,
    catPromise: null,
    videos: new Map(),
    vidPromise: new Map(),
  };

  function invalidateFeedCache() {
    feedCache.categories = null;
    feedCache.categoriesAt = 0;
    feedCache.catPromise = null;
    feedCache.videos.clear();
    feedCache.vidPromise.clear();
  }

  function videosCacheKey(slug) {
    return slug == null || slug === '' ? '__all__' : String(slug);
  }

  async function getCategoriesCached() {
    const now = Date.now();
    if (feedCache.categories && now - feedCache.categoriesAt < FEED_CACHE_MS) {
      return feedCache.categories;
    }
    if (feedCache.catPromise) return feedCache.catPromise;
    feedCache.catPromise = fetch('/api/categories')
      .then(async (r) => {
        if (!r.ok) throw new Error('categories ' + r.status);
        return (await r.json()).categories;
      })
      .then((data) => {
        feedCache.categories = data;
        feedCache.categoriesAt = Date.now();
        feedCache.catPromise = null;
        return data;
      })
      .catch((e) => {
        feedCache.catPromise = null;
        throw e;
      });
    return feedCache.catPromise;
  }

  async function getVideosCached(slug) {
    const key = videosCacheKey(slug);
    const now = Date.now();
    const row = feedCache.videos.get(key);
    if (row && now - row.at < FEED_CACHE_MS) return row.data;
    if (feedCache.vidPromise.has(key)) return feedCache.vidPromise.get(key);
    const url = key === '__all__' ? '/api/videos' : '/api/videos?category_slug=' + encodeURIComponent(key);
    const p = fetch(url)
      .then(async (r) => {
        if (!r.ok) throw new Error('videos ' + r.status);
        return (await r.json()).videos;
      })
      .then((data) => {
        feedCache.videos.set(key, { data, at: Date.now() });
        feedCache.vidPromise.delete(key);
        return data;
      })
      .catch((e) => {
        feedCache.vidPromise.delete(key);
        throw e;
      });
    feedCache.vidPromise.set(key, p);
    return p;
  }

  let configCache = null;
  let configAt = 0;
  const CONFIG_CACHE_MS = 60000;
  async function getConfigCached() {
    const now = Date.now();
    if (configCache && now - configAt < CONFIG_CACHE_MS) return configCache;
    const r = await fetch('/api/config');
    if (!r.ok) throw new Error('config ' + r.status);
    configCache = await r.json();
    configAt = Date.now();
    return configCache;
  }

  const RL = VueRouter.RouterLink;

  const FeedCard = {
    name: 'FeedCard',
    components: { RouterLink: RL },
    props: { video: { type: Object, required: true } },
    setup(props) {
      const pv = ref(null);
      const posterStyle = computed(() => {
        const t = props.video.thumbnail_path;
        if (!t) return {};
        const u = storageUrl(t).replace(/\\/g, '/').replace(/'/g, "\\'");
        return { backgroundImage: "url('" + u + "')" };
      });
      function onEnter() {
        if (pv.value) pv.value.play().catch(() => {});
      }
      function onLeave() {
        if (pv.value) {
          pv.value.pause();
          pv.value.currentTime = 0;
        }
      }
      return { posterStyle, pv, onEnter, onLeave, storageUrl };
    },
    template:
      '<article class="feed-card">' +
      '<RouterLink :to="video.watch_path" class="feed-poster" :class="{ \'has-thumbnail\': !!video.thumbnail_path }" :style="posterStyle" @mouseenter="onEnter" @mouseleave="onLeave">' +
      '<video v-if="video.preview_path" ref="pv" class="feed-preview-video" :src="storageUrl(video.preview_path)" muted playsinline loop preload="metadata" />' +
      '<span class="poster-glow" aria-hidden="true" /><span class="poster-label">{{ video.status_label }}</span>' +
      '<span v-if="video.is_ready" class="poster-play" aria-hidden="true" /><span v-else class="poster-processing" aria-hidden="true" />' +
      '<span v-if="!video.is_ready" class="poster-status">{{ video.progress_percent }}%</span></RouterLink>' +
      '<div class="feed-content"><RouterLink class="category-pill" :to="\'/category/\' + video.category_slug">{{ video.category_name }}</RouterLink>' +
      '<div class="feed-copy"><h3>{{ video.title }}</h3><p class="feed-meta">{{ video.original_filename }}</p></div>' +
      '<div class="feed-meta-row"><span class="feed-meta-views"><span class="feed-meta-views-icon">▶</span> {{ video.views_count }}</span>' +
      '<span v-if="video.duration_compact_label" class="feed-meta-duration"><span class="feed-meta-duration-icon">⏱</span> {{ video.duration_compact_label }}</span></div>' +
      '<div class="feed-actions"><RouterLink class="social-action primary-action" :to="video.watch_path"><strong>Смотреть</strong><span>Страница</span></RouterLink></div></div></article>',
  };

  const HomeView = {
    name: 'HomeView',
    components: { FeedCard, RouterLink: RL },
    setup() {
      const categories = ref([]);
      const videos = ref([]);
      const loading = ref(true);
      const error = ref('');
      const totalVideos = computed(() =>
        categories.value.reduce((s, c) => s + c.videos_count, 0),
      );
      onMounted(async () => {
        try {
          const [cats, vids] = await Promise.all([getCategoriesCached(), getVideosCached()]);
          categories.value = cats;
          videos.value = vids;
        } catch (e) {
          error.value = e.message || String(e);
        } finally {
          loading.value = false;
        }
      });
      return { categories, videos, loading, error, totalVideos };
    },
    template:
      '<section class="feed-section"><div v-if="error" class="alert error"><p>{{ error }}</p></div>' +
      '<div v-else-if="loading" class="muted">Загрузка…</div><template v-else>' +
      '<div class="section-heading"><div><p class="eyebrow">Лента</p><h2>Все категории</h2></div><div class="muted">Всего: {{ totalVideos }}</div></div>' +
      '<div class="feed-layout"><aside class="category-sidebar"><div class="category-menu">' +
      '<RouterLink class="category-link" to="/" exact-active-class="active"><span>Все</span><strong>{{ totalVideos }}</strong></RouterLink>' +
      '<RouterLink v-for="c in categories" :key="c.id" class="category-link" :to="\'/category/\' + c.slug" active-class="active"><span>{{ c.name }}</span><strong>{{ c.videos_count }}</strong></RouterLink>' +
      '</div></aside><div><div v-if="!videos.length" class="card empty-state"><p class="muted">Нет видео.</p><RouterLink class="button" to="/upload">Загрузить</RouterLink></div>' +
      '<div v-else class="video-list social-feed"><FeedCard v-for="v in videos" :key="v.id" :video="v" /></div></div></div></template></section>',
  };

  const CategoryView = {
    name: 'CategoryView',
    components: { FeedCard, RouterLink: RL },
    setup() {
      const route = useRoute();
      const categories = ref([]);
      const videos = ref([]);
      const loading = ref(true);
      const error = ref('');
      const slug = computed(() => route.params.slug);
      const totalVideos = computed(() =>
        categories.value.reduce((s, c) => s + c.videos_count, 0),
      );
      const categoryName = computed(() => {
        const c = categories.value.find((x) => x.slug === slug.value);
        return c ? c.name : slug.value;
      });
      async function load() {
        if (!slug.value) return;
        loading.value = true;
        error.value = '';
        try {
          const [cats, vids] = await Promise.all([
            getCategoriesCached(),
            getVideosCached(String(slug.value)),
          ]);
          categories.value = cats;
          videos.value = vids;
        } catch (e) {
          error.value = e.message || String(e);
        } finally {
          loading.value = false;
        }
      }
      onMounted(load);
      watch(slug, load);
      return { categories, videos, loading, error, totalVideos, categoryName };
    },
    template:
      '<section class="feed-section"><div v-if="error" class="alert error"><p>{{ error }}</p></div>' +
      '<div v-else-if="loading" class="muted">Загрузка…</div><template v-else>' +
      '<div class="section-heading"><div><p class="eyebrow">Категория</p><h2>{{ categoryName }}</h2></div><RouterLink class="button" to="/">Все</RouterLink></div>' +
      '<div class="feed-layout"><aside class="category-sidebar"><div class="category-menu">' +
      '<RouterLink class="category-link" to="/" exact-active-class="active"><span>Все</span><strong>{{ totalVideos }}</strong></RouterLink>' +
      '<RouterLink v-for="c in categories" :key="c.id" class="category-link" :to="\'/category/\' + c.slug" active-class="active"><span>{{ c.name }}</span><strong>{{ c.videos_count }}</strong></RouterLink>' +
      '</div></aside><div><div v-if="!videos.length" class="card empty-state"><p class="muted">Пусто.</p><RouterLink class="button" to="/upload">Загрузить</RouterLink></div>' +
      '<div v-else class="video-list social-feed"><FeedCard v-for="v in videos" :key="v.id" :video="v" /></div></div></div></template></section>',
  };

  const UploadView = {
    name: 'UploadView',
    components: { RouterLink: RL },
    setup() {
      const router = useRouter();
      const config = ref(null);
      const categories = ref([]);
      const configError = ref('');
      const title = ref('');
      const categoryId = ref(0);
      const fileRef = ref(null);
      const file = ref(null);
      const busy = ref(false);
      const progress = ref(0);
      const message = ref('');
      const messageOk = ref(true);
      const primaryLabel = computed(() => {
        const url = config.value && config.value.upload_service_public_url && config.value.upload_service_public_url.trim();
        return url ? 'Загрузить (чанки)' : 'Загрузить (multipart)';
      });
      function onFile() {
        const el = fileRef.value;
        file.value = el && el.files && el.files[0] ? el.files[0] : null;
      }
      onMounted(async () => {
        try {
          const [cfg, cats] = await Promise.all([getConfigCached(), getCategoriesCached()]);
          config.value = cfg;
          categories.value = cats;
          if (cats.length && categoryId.value === 0) categoryId.value = cats[0].id;
        } catch (e) {
          configError.value = e.message || String(e);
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
        const base = config.value && config.value.upload_service_public_url ? config.value.upload_service_public_url.trim() : '';
        busy.value = true;
        progress.value = 0;
        try {
          if (base) {
            const up = await uploadChunked(f, base, (p) => {
              progress.value = p;
            });
            progress.value = 100;
            const safeTitle = title.value.trim() || f.name.replace(/\.[^.]+$/, '');
            const res = await registerStoredUpload({
              upload_id: up.upload_id,
              title: safeTitle,
              category_id: categoryId.value,
              original_filename: f.name,
              original_extension: up.extension,
            });
            messageOk.value = true;
            invalidateFeedCache();
            router.push(res.watch_url || '/watch/' + res.video_id);
            return;
          }
          await submitMultipartInternal();
        } catch (e) {
          message.value = e.message || String(e);
          messageOk.value = false;
        } finally {
          busy.value = false;
        }
      }
      async function submitMultipartInternal() {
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
          invalidateFeedCache();
          router.push(res.watch_url || '/watch/' + res.video_id);
        } catch (e) {
          message.value = e.message || String(e);
          messageOk.value = false;
        } finally {
          busy.value = false;
        }
      }
      return {
        config,
        categories,
        configError,
        title,
        categoryId,
        fileRef,
        file,
        busy,
        progress,
        message,
        messageOk,
        primaryLabel,
        onFile,
        onSubmit,
        submitMultipartInternal,
      };
    },
    template:
      '<section class="feed-section"><div class="upload-layout">' +
      '<div class="upload-showcase"><div><p class="eyebrow">Загрузка</p><h1>HLS pipeline</h1>' +
      '<p class="muted">Чанки на upload-service или multipart в PHP.</p></div>' +
      '<div class="pipeline-card"><div><span>1</span><strong>Файл</strong><p>Чанки или целиком</p></div>' +
      '<div><span>2</span><strong>Очередь</strong><p>RabbitMQ</p></div><div><span>3</span><strong>HLS</strong><p>Worker</p></div></div></div>' +
      '<div class="upload-card"><div class="upload-card-header"><p class="eyebrow">Форма</p><h2>Параметры</h2></div>' +
      '<div v-if="configError" class="alert error"><p>{{ configError }}</p></div>' +
      '<div v-if="message" class="alert" :class="messageOk ? \'status\' : \'error\'"><p>{{ message }}</p></div>' +
      '<form class="upload-form form" @submit.prevent="onSubmit">' +
      '<label>Название<input v-model="title" type="text" autocomplete="off" /></label>' +
      '<label>Категория<select v-model.number="categoryId" required><option disabled :value="0">—</option>' +
      '<option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select></label>' +
      '<label class="file-drop">Файл<input ref="fileRef" type="file" :accept="config ? config.video_accept : \'video/*\'" required @change="onFile" />' +
      '<span v-if="file">{{ file.name }}</span><span v-else class="muted">Выберите файл</span></label>' +
      '<div v-if="progress > 0 && progress < 100" class="processing-progress"><progress :value="progress" max="100"></progress><span class="muted">{{ progress }}%</span></div>' +
      '<div style="display:flex;flex-wrap:wrap;gap:12px"><button type="submit" :disabled="busy">{{ primaryLabel }}</button>' +
      '<button type="button" class="upload-alt-btn" :disabled="busy || !file" @click="submitMultipartInternal">Только PHP</button></div></form></div></div></section>',
  };

  const WatchView = {
    name: 'WatchView',
    components: { FeedCard, RouterLink: RL },
    props: { id: { type: String, required: true } },
    setup(props) {
      const detail = ref(null);
      const loadError = ref('');
      const poll = ref(null);
      const videoRef = ref(null);
      const viewsCount = ref(null);
      const related = ref([]);
      let pollTimer = null;
      let hls = null;
      let recorded = false;
      const playlistSrc = computed(() => {
        const d = detail.value;
        if (!d || !d.hls_playlist_path) return '';
        return storageUrl(d.hls_playlist_path);
      });
      const statusLabel = computed(
        () => (poll.value && poll.value.label) || (detail.value && detail.value.status_label) || '…',
      );
      const statusHint = computed(() => {
        const st = (poll.value && poll.value.status) || (detail.value && detail.value.status);
        if (st === 'failed') return 'Ошибка обработки.';
        if (st === 'ready') return '';
        return 'Подготовка HLS…';
      });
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
        if (typeof Hls !== 'undefined' && Hls.isSupported()) {
          hls = new Hls({ enableWorker: true });
          hls.loadSource(src);
          hls.attachMedia(el);
        } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
          el.src = src;
        } else {
          loadError.value = 'HLS недоступен.';
        }
      }
      function stopPoll() {
        if (pollTimer) {
          clearInterval(pollTimer);
          pollTimer = null;
        }
      }
      async function pollStatus() {
        try {
          const r = await fetch('/status.php?id=' + encodeURIComponent(props.id));
          if (!r.ok) return;
          const j = await r.json();
          poll.value = j;
          if (j.status === 'ready' && detail.value) {
            detail.value = Object.assign({}, detail.value, {
              is_ready: true,
              status: 'ready',
              status_label: j.label,
            });
            stopPoll();
            await nextTick();
            attachHls();
          }
          if (j.status === 'failed' && detail.value) {
            detail.value = Object.assign({}, detail.value, {
              is_ready: false,
              status: 'failed',
              status_label: j.label,
              ffmpeg_log: j.ffmpeg_log || detail.value.ffmpeg_log,
            });
            stopPoll();
          }
        } catch (_e) {}
      }
      async function loadDetail() {
        loadError.value = '';
        try {
          const d = await fetch('/api/videos/' + encodeURIComponent(props.id)).then((r) => {
            if (!r.ok) throw new Error('Не найдено');
            return r.json();
          });
          detail.value = d.video;
          const all = await getVideosCached(d.video.category_slug);
          related.value = all.filter((v) => v.id !== props.id).slice(0, 6);
        } catch (e) {
          loadError.value = e.message || String(e);
          detail.value = null;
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
          .then((j) => {
            if (typeof j.views_count === 'number') viewsCount.value = j.views_count;
          })
          .catch(() => {});
      }
      watch(
        [playlistSrc, () => detail.value && detail.value.is_ready],
        async () => {
          if (detail.value && detail.value.is_ready && playlistSrc.value) {
            await nextTick();
            attachHls();
          }
        },
      );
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
      return {
        detail,
        loadError,
        poll,
        videoRef,
        viewsCount,
        related,
        playlistSrc,
        statusLabel,
        statusHint,
        onPlay,
      };
    },
    template:
      '<section class="feed-section"><div v-if="loadError" class="alert error"><p>{{ loadError }}</p></div>' +
      '<div v-else-if="!detail" class="muted">Загрузка…</div><template v-else>' +
      '<div class="hero watch-hero"><div><RouterLink class="category-pill" :to="\'/category/\' + detail.category_slug">{{ detail.category_name }}</RouterLink>' +
      '<h1>{{ detail.title }}</h1><p class="muted">{{ detail.original_filename }}</p></div></div>' +
      '<div class="watch-layout"><div class="watch-player-card">' +
      '<div v-if="detail.is_ready && playlistSrc" class="watch-player-shell">' +
      '<video ref="videoRef" controls playsinline preload="metadata" class="watch-video" @play="onPlay" /></div>' +
      '<div v-else class="watch-status-card"><span class="poster-label">{{ statusLabel }}</span>' +
      '<p class="processing-eta">{{ statusHint }}</p><div class="processing-progress">' +
      '<progress :value="(poll && poll.progress_percent != null) ? poll.progress_percent : detail.progress_percent" max="100"></progress></div>' +
      '<pre v-if="detail.status === \'failed\' && detail.ffmpeg_log" class="feed-log">{{ detail.ffmpeg_log }}</pre></div>' +
      '<div v-if="detail.is_ready" class="watch-player-message muted">Просмотров: {{ viewsCount != null ? viewsCount : detail.views_count }}</div></div>' +
      '<aside class="watch-info-card"><h2>Сведения</h2><p class="muted">{{ statusLabel }}</p>' +
      '<p v-if="detail.duration_compact_label" class="muted">{{ detail.duration_compact_label }}</p>' +
      '<p v-if="detail.original_size_label" class="muted">{{ detail.original_size_label }}</p>' +
      '<RouterLink class="button" to="/">← Лента</RouterLink></aside></div>' +
      '<div v-if="related.length" class="feed-section"><div class="section-heading"><h2>Ещё</h2></div>' +
      '<div class="video-list related-feed"><FeedCard v-for="v in related" :key="v.id" :video="v" /></div></div></template></section>',
  };

  const AdminView = {
    name: 'AdminView',
    setup() {
      const overview = ref(null);
      const error = ref('');
      const busy = ref(false);
      const msg = ref('');
      const msgOk = ref(false);
      async function reload() {
        error.value = '';
        try {
          const r = await fetch('/api/admin/overview');
          if (!r.ok) throw new Error('HTTP ' + r.status);
          overview.value = await r.json();
        } catch (e) {
          error.value = e.message || String(e);
          overview.value = null;
        }
      }
      async function postAction(body) {
        busy.value = true;
        msg.value = '';
        try {
          const r = await fetch('/api/admin/actions', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body),
          });
          const data = await r.json();
          if (!r.ok || data.ok === false) throw new Error(data.error || 'err');
          msgOk.value = true;
          msg.value = typeof data.dropped === 'number' ? 'Удалено: ' + data.dropped : 'Ок.';
          invalidateFeedCache();
          await reload();
        } catch (e) {
          msgOk.value = false;
          msg.value = e.message || String(e);
        } finally {
          busy.value = false;
        }
      }
      function dropStuck() {
        postAction({ action: 'drop_stuck' });
      }
      function deleteOne(videoId) {
        if (!confirm('Удалить ' + videoId + '?')) return;
        postAction({ action: 'delete_one', video_id: videoId });
      }
      onMounted(reload);
      return { overview, error, busy, msg, msgOk, reload, dropStuck, deleteOne };
    },
    template:
      '<section class="feed-section"><div class="section-heading"><div><p class="eyebrow">Админ</p><h2>Обзор</h2></div>' +
      '<button type="button" class="button" :disabled="busy" @click="reload">Обновить</button></div>' +
      '<div v-if="error" class="alert error"><p>{{ error }}</p></div><div v-else-if="!overview" class="muted">…</div>' +
      '<template v-else><div class="card" style="margin-bottom:18px">' +
      '<p>Застряло: <strong>{{ overview.stuck_count }}</strong></p><p class="muted">Всего {{ overview.total_count }}</p>' +
      '<button type="button" class="button button-danger" :disabled="busy || !overview.stuck_count" @click="dropStuck">Сбросить</button></div>' +
      '<div v-if="msg" class="alert" :class="msgOk ? \'status\' : \'error\'"><p>{{ msg }}</p></div>' +
      '<div class="card"><h3>Видео</h3><div class="video-list" style="gap:10px">' +
      '<div v-for="v in overview.all_videos" :key="v.id" class="video-card" style="flex-wrap:wrap;justify-content:space-between">' +
      '<div><strong>{{ v.title }}</strong><p class="muted">{{ v.id }}</p></div>' +
      '<button type="button" class="button button-danger" :disabled="busy" @click="deleteOne(v.id)">Удалить</button></div></div></div></template></section>',
  };

  const router = createRouter({
    history: createWebHistory(),
    routes: [
      { path: '/', component: HomeView },
      { path: '/category/:slug', component: CategoryView },
      { path: '/upload', component: UploadView },
      { path: '/watch/:id', component: WatchView, props: (route) => ({ id: route.params.id }) },
      { path: '/admin', component: AdminView },
    ],
    scrollBehavior: () => ({ top: 0 }),
  });

  const App = {
    components: { RouterLink: RL, RouterView: VueRouter.RouterView },
    template:
      '<div class="container"><header class="hero"><div><p class="eyebrow">VideoHub</p><h1>Видео в HLS</h1></div></header>' +
      '<nav class="nav"><RouterLink class="button" to="/" active-class="primary-action">Лента</RouterLink>' +
      '<RouterLink class="button" to="/upload" active-class="primary-action">Загрузить</RouterLink>' +
      '<RouterLink class="button" to="/admin" active-class="primary-action">Админ</RouterLink></nav><RouterView /></div>',
  };

  createApp(App).use(router).mount('#app');

  const s = document.createElement('style');
  s.textContent =
    '.upload-alt-btn{display:inline-flex;border:1px solid var(--border);border-radius:999px;background:transparent;color:var(--text);cursor:pointer;font-weight:700;padding:12px 18px}' +
    '.watch-player-shell{background:#000}.watch-video{display:block;width:100%;max-height:76vh}' +
    '.feed-log{white-space:pre-wrap;font-size:12px;max-height:240px;overflow:auto;margin:0 18px 18px}';
  document.head.appendChild(s);
})();

