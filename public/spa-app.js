/* global Vue, VueRouter, Hls */
(function () {
  const { createApp, ref, computed, watch, onMounted, onBeforeUnmount, nextTick } = Vue;
  const { createRouter, createWebHistory, useRoute, useRouter } = VueRouter;

  function storageUrl(path) {
    if (!path) return '';
    if (path.startsWith('http')) return path;

    const normalized = path.startsWith('/') ? path : '/' + path;
    const cfg = configCache;
    if (!cfg || !cfg.cdn_enabled || !cfg.cdn_public_url) return normalized;

    if (
      !(
        normalized.startsWith('/storage/hls/') ||
        normalized.startsWith('/storage/thumbnails/') ||
        normalized.startsWith('/storage/previews/')
      )
    ) {
      return normalized;
    }

    return String(cfg.cdn_public_url).replace(/\/$/, '') + normalized;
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

  function parseM3uLines(text) {
    return text
      .split(/\r?\n/g)
      .map((l) => l.trim())
      .filter((l) => l.length > 0);
  }

  function parseMasterVariantUris(lines) {
    const uris = [];
    for (let i = 0; i < lines.length; i++) {
      if (lines[i].startsWith('#EXT-X-STREAM-INF')) {
        const next = lines[i + 1];
        if (next && !next.startsWith('#')) uris.push(next);
      }
    }
    return uris;
  }

  async function fetchPlaylistText(url) {
    const r = await fetch(url, { headers: { Accept: 'application/vnd.apple.mpegurl,*/*' }, cache: 'no-cache' });
    if (!r.ok) throw new Error('playlist HTTP ' + r.status);
    return await r.text();
  }

  async function resolveMediaPlaylistUrl(initialPlaylistUrl) {
    const text = await fetchPlaylistText(initialPlaylistUrl);
    const lines = parseM3uLines(text);
    const variantUris = parseMasterVariantUris(lines);
    if (!variantUris.length) return initialPlaylistUrl;
    return new URL(variantUris[0], initialPlaylistUrl).toString();
  }

  async function getSegmentUrls(mediaPlaylistUrl) {
    const text = await fetchPlaylistText(mediaPlaylistUrl);
    const lines = parseM3uLines(text);
    const segs = lines.filter((l) => !l.startsWith('#'));
    return segs.map((u) => new URL(u, mediaPlaylistUrl).toString());
  }

  async function drainBody(r) {
    if (!r.body) {
      await r.arrayBuffer();
      return;
    }
    const reader = r.body.getReader();
    try {
      while (true) {
        const chunk = await reader.read();
        if (chunk.done) break;
      }
    } finally {
      try {
        reader.releaseLock();
      } catch (_e) {}
    }
  }

  async function mapLimit(items, limit, fn) {
    const queue = items.slice();
    let idx = 0;
    const workers = Array.from({ length: Math.max(1, limit) }, async () => {
      while (queue.length) {
        const item = queue.shift();
        const myIdx = idx++;
        await fn(item, myIdx);
      }
    });
    await Promise.all(workers);
  }

  async function prefetchHlsVod(playlistUrl, opts) {
    const concurrency = Math.max(1, Math.min(8, (opts && opts.concurrency) || 4));
    const controller = (opts && opts.controller) || null;
    const absolutePlaylistUrl = new URL(playlistUrl, location.href).toString();
    const playlist = await resolveMediaPlaylistUrl(absolutePlaylistUrl);
    const segmentUrls = await getSegmentUrls(playlist);
    let doneSegments = 0;
    let failedSegments = 0;
    let doneBytes = 0;
    let totalBytes = null;
    if (opts && opts.onProgress) {
      opts.onProgress({ totalSegments: segmentUrls.length, doneSegments, doneBytes, totalBytes });
    }
    await mapLimit(segmentUrls, concurrency, async (u) => {
      if (controller && controller.signal && controller.signal.aborted) throw new DOMException('Aborted', 'AbortError');
      try {
        const r = await fetch(u, {
          cache: 'force-cache',
          signal: controller ? controller.signal : undefined,
        });
        if (!r.ok) throw new Error('HTTP ' + r.status);
        const cl = r.headers.get('content-length');
        if (cl) doneBytes += Number(cl) || 0;
        await drainBody(r);
        doneSegments += 1;
      } catch (e) {
        failedSegments += 1;
      } finally {
        if (opts && opts.onProgress) {
          opts.onProgress({ totalSegments: segmentUrls.length, doneSegments, doneBytes, totalBytes, lastUrl: u });
        }
      }
    });
    return { playlistUrl: playlist, segmentUrls, doneSegments, failedSegments, doneBytes, totalBytes };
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

  // Прогреваем конфиг на старте, чтобы storageUrl мог сразу подставить CDN.
  getConfigCached().catch(() => {});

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
      function onEnter() {
        if (pv.value) pv.value.play().catch(() => {});
      }
      function onLeave() {
        if (pv.value) {
          pv.value.pause();
          pv.value.currentTime = 0;
        }
      }
      return { posterStyle, pv, onEnter, onLeave, storageUrl, createdLabel };
    },
    template:
      '<article class="feed-card">' +
      '<RouterLink :to="video.watch_path" class="feed-poster" :class="{ \'has-thumbnail\': !!video.thumbnail_path }" :style="posterStyle" @mouseenter="onEnter" @mouseleave="onLeave">' +
      '<video v-if="video.preview_path" ref="pv" class="feed-preview-video" :src="storageUrl(video.preview_path)" muted playsinline loop preload="metadata" />' +
      '<span class="poster-glow" aria-hidden="true" />' +
      '<span v-if="video.is_ready" class="poster-play" aria-hidden="true" /><span v-else class="poster-processing" aria-hidden="true" />' +
      '<span v-if="!video.is_ready" class="poster-status">{{ video.status_label }}</span></RouterLink>' +
      '<div class="feed-content"><RouterLink class="category-pill" :to="\'/category/\' + video.category_slug">{{ video.category_name }}</RouterLink>' +
      '<div class="feed-copy"><h3>{{ video.title }}</h3></div>' +
      '<div class="feed-meta-row"><span class="feed-meta-views"><span class="feed-meta-views-icon">👁</span> {{ video.views_count }}</span>' +
      '<span class="feed-meta-date">{{ createdLabel }}</span>' +
      '<span v-if="video.duration_compact_label" class="feed-meta-duration"><span class="feed-meta-duration-icon">🕐</span> {{ video.duration_compact_label }}</span></div>' +
      '</div></article>',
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
      '<div class="feed-layout"><aside class="category-sidebar"><p class="eyebrow">Категории</p><div class="category-menu">' +
      '<RouterLink class="category-link" to="/" exact-active-class="active"><span>Все видео</span><strong>{{ totalVideos }}</strong></RouterLink>' +
      '<RouterLink v-for="c in categories.filter((c) => c.videos_count > 0)" :key="c.id" class="category-link" :to="\'/category/\' + c.slug" active-class="active"><span>{{ c.name }}</span><strong>{{ c.videos_count }}</strong></RouterLink>' +
      '</div></aside><div><div v-if="!videos.length" class="card empty-state"><h3>Пока нет загруженных видео</h3><p class="muted">Добавьте первый MP4-файл, и он появится в этой ленте после постановки в очередь.</p><RouterLink class="button" to="/upload">Загрузить видео</RouterLink></div>' +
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
      '<div class="feed-layout"><aside class="category-sidebar"><p class="eyebrow">Категории</p><div class="category-menu">' +
      '<RouterLink class="category-link" to="/" exact-active-class="active"><span>Все видео</span><strong>{{ totalVideos }}</strong></RouterLink>' +
      '<RouterLink v-for="c in categories.filter((c) => c.videos_count > 0)" :key="c.id" class="category-link" :to="\'/category/\' + c.slug" active-class="active"><span>{{ c.name }}</span><strong>{{ c.videos_count }}</strong></RouterLink>' +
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
      const chunkedUrl = computed(() =>
        config.value && config.value.upload_service_public_url ? config.value.upload_service_public_url.trim() : '',
      );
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
        const base = chunkedUrl.value;
        if (!base) {
          message.value = 'Чанковая загрузка не настроена: задайте UPLOAD_SERVICE_PUBLIC_URL.';
          messageOk.value = false;
          return;
        }
        busy.value = true;
        progress.value = 0;
        try {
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
        chunkedUrl,
        onFile,
        onSubmit,
      };
    },
    template:
      '<section class="feed-section"><div class="upload-layout">' +
      '<div class="upload-showcase"><div><p class="eyebrow">Async video pipeline</p><h1>Загрузить видео</h1>' +
      '<p class="muted">Видео попадёт в RabbitMQ, worker создаст HLS и thumbnail, а статус обработки будет обновляться автоматически.</p></div>' +
      '<div class="pipeline-card"><div><span>1</span><strong>Upload</strong><p>Файл сохраняется на сервер</p></div>' +
      '<div><span>2</span><strong>Queue</strong><p>Job уходит в RabbitMQ</p></div><div><span>3</span><strong>Worker</strong><p>FFmpeg генерирует HLS и preview</p></div></div></div>' +
      '<div class="upload-card"><div class="upload-card-header"><p class="eyebrow">Новый ролик</p><h2>Добавить в ленту</h2>' +
      '<p class="muted">Поддерживаются популярные видеоформаты до {{ config ? config.upload_max_label : \'…\' }}.</p>' +
      '</div>' +
      '<div v-if="configError" class="alert error"><p>{{ configError }}</p></div>' +
      '<div v-if="message" class="alert" :class="messageOk ? \'status\' : \'error\'"><p>{{ message }}</p></div>' +
      '<form class="upload-form form" @submit.prevent="onSubmit">' +
      '<label>Название<input v-model="title" type="text" autocomplete="off" /></label>' +
      '<label>Категория<select v-model.number="categoryId" required><option disabled :value="0">—</option>' +
      '<option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select></label>' +
      '<label class="file-drop"><span class="file-drop-icon">Видео</span><strong>Выберите видео или перетащите файл</strong>' +
      '<span><span v-if="file">{{ file.name }}</span><span v-else>Файл ещё не выбран</span></span>' +
      '<input ref="fileRef" type="file" :accept="config ? config.video_accept : \'video/*\'" required @change="onFile" /></label>' +
      '<div v-if="busy || (progress > 0 && progress <= 100)" class="upload-progress">' +
      '<div class="upload-progress-header"><span>{{ busy ? \'Загрузка…\' : \'Готово\' }}</span><strong>{{ progress }}%</strong></div>' +
      '<progress :value="progress" max="100"></progress><p class="muted">Не закрывайте страницу до завершения загрузки файла.</p></div>' +
      '<div style="display:flex;flex-wrap:wrap;gap:12px"><button type="submit" :disabled="busy">Загрузить</button></div></form></div></div></section>',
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
      const prefetchBusy = ref(false);
      const prefetchDone = ref(false);
      const prefetchProgress = ref(null);
      const prefetchError = ref('');
      let prefetchController = null;
      const playlistSrc = computed(() => {
        const d = detail.value;
        if (!d || !d.hls_playlist_path) return '';
        return storageUrl(d.hls_playlist_path);
      });
      const prefetchPercent = computed(() => {
        const p = prefetchProgress.value;
        if (!p || p.totalSegments <= 0) return 0;
        return Math.max(0, Math.min(100, Math.round(p.doneSegments / p.totalSegments * 100)));
      });
      const prefetchHint = computed(() => {
        if (prefetchError.value) return prefetchError.value;
        if (prefetchDone.value)
          return 'Чанки скачаны (best-effort). Не обновляйте страницу — тогда воспроизведение часто продолжится оффлайн.';
        const p = prefetchProgress.value;
        if (!prefetchBusy.value || !p) return '';
        const mb = (n) => (n / (1024 * 1024)).toFixed(1) + ' МиБ';
        return 'Скачано: ' + p.doneSegments + '/' + p.totalSegments + ' (получено ' + mb(p.doneBytes) + ').';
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
      const playerMessage = ref('');
      function attachHls() {
        const el = videoRef.value;
        const src = playlistSrc.value;
        if (!el || !src) return;
        destroyHls();
        if (typeof Hls !== 'undefined' && Hls.isSupported()) {
          hls = new Hls({ enableWorker: true });
          hls.loadSource(src);
          hls.attachMedia(el);
          playerMessage.value = 'Используется HLS.js playback.';
        } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
          el.src = src;
          playerMessage.value = '';
        } else {
          loadError.value = 'HLS недоступен.';
          playerMessage.value = 'Ваш браузер не поддерживает HLS playback.';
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
      async function onPrefetchClick() {
        if (prefetchBusy.value) {
          if (prefetchController) prefetchController.abort();
          return;
        }
        const src = playlistSrc.value;
        if (!src) return;
        prefetchError.value = '';
        prefetchDone.value = false;
        prefetchProgress.value = null;
        prefetchBusy.value = true;
        prefetchController = new AbortController();
        try {
          const res = await prefetchHlsVod(src, {
            concurrency: 4,
            controller: prefetchController,
            onProgress: (p) => {
              prefetchProgress.value = p;
            },
          });
          if (res.failedSegments > 0) {
            prefetchError.value =
              'Скачано с ошибками: ' + res.failedSegments + ' сегм. (часть может не открыться оффлайн).';
          } else {
            prefetchDone.value = true;
          }
        } catch (e) {
          const msg = (e && e.message) || String(e);
          if (String(msg).includes('AbortError')) prefetchError.value = 'Скачивание отменено.';
          else prefetchError.value = 'Ошибка скачивания чанков: ' + msg;
        } finally {
          prefetchBusy.value = false;
          prefetchController = null;
        }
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
        if (prefetchController) prefetchController.abort();
      });
      function formatEtaRounded(seconds) {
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

      function heuristicTotalSeconds(durationSec, sizeBytes) {
        const base = 25 + 0.22 * durationSec;
        let extra = 0;
        if (sizeBytes > 500 * 1024 * 1024) extra += 120;
        else if (sizeBytes > 100 * 1024 * 1024) extra += 40;
        return Math.max(30, base + extra);
      }

      const etaText = computed(() => {
        const data = poll.value;
        const st = (data && data.status) || (detail.value && detail.value.status);
        if (st === 'queued') {
          return 'В очереди: ориентировочное время появится после старта обработки (зависит от загрузки сервера и длины ролика).';
        }
        if (st !== 'processing' || !data) return '';
        const p = Number(data.progress_percent);
        const started = data.processing_started_at ? Date.parse(data.processing_started_at) : NaN;
        const dur = data.duration_seconds != null ? Number(data.duration_seconds) : null;
        const sizeBytes = data.original_size_bytes != null ? Number(data.original_size_bytes) : 0;

        let linearEta = null;
        if (Number.isFinite(started) && p >= 8) {
          const elapsedSec = (Date.now() - started) / 1000;
          if (elapsedSec > 3) {
            const pEff = Math.max(p, 8);
            linearEta = elapsedSec * (100 - p) / pEff;
          }
        }

        let heuristicEta = null;
        if (dur != null && dur > 0 && p < 100) {
          const total = heuristicTotalSeconds(dur, sizeBytes);
          heuristicEta = total * (100 - p) / 100;
        }

        const etaSec = (linearEta != null && heuristicEta != null) ? Math.max(linearEta, heuristicEta) : (linearEta ?? heuristicEta);
        if (etaSec == null || !Number.isFinite(etaSec)) {
          if (p < 8) return 'Ориентировочное время станет понятнее, когда прогресс вырастет (кодирование только началось).';
          return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
        }

        const capped = Math.min(etaSec, 6 * 3600);
        const formatted = formatEtaRounded(capped);
        if (!formatted) return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
        return `Примерно осталось: ${formatted} (ориентировочно: прогресс распределён неравномерно).`;
      });

      const ffmpegLog = computed(() => (poll.value && poll.value.ffmpeg_log) || (detail.value && detail.value.ffmpeg_log) || '');
      const ffmpegLogShown = computed(() => String(ffmpegLog.value || '').trim() !== '');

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
        etaText,
        playerMessage,
        ffmpegLog,
        ffmpegLogShown,
        prefetchBusy,
        prefetchDone,
        prefetchPercent,
        prefetchHint,
        onPrefetchClick,
        storageUrl,
      };
    },
    template:
      '<section class="feed-section"><div v-if="loadError" class="alert error"><p>{{ loadError }}</p></div>' +
      '<div v-else-if="!detail" class="muted">Загрузка…</div><template v-else>' +
      '<RouterLink class="category-pill" :to="\'/category/\' + detail.category_slug">{{ detail.category_name }}</RouterLink>' +
      '<h1 class="watch-title">{{ detail.title }}</h1>' +
      '<div v-if="!detail.is_ready" class="alert warning status-panel"><span>Видео сейчас имеет статус: <strong>{{ statusLabel }}</strong>.</span>' +
      '<span class="muted">Страница обновится автоматически, когда HLS будет готов.</span></div>' +
      '<div v-if="!detail.is_ready" class="processing-progress"><div class="upload-progress-header"><span>Прогресс обработки</span>' +
      '<strong>{{ (poll && poll.progress_percent != null) ? poll.progress_percent : detail.progress_percent }}%</strong></div>' +
      '<progress :value="(poll && poll.progress_percent != null) ? poll.progress_percent : detail.progress_percent" max="100"></progress>' +
      '<p class="muted" id="processing-progress-details">{{ (poll && poll.status === \'failed\') ? \'Обработка завершилась ошибкой.\' : \'Worker обновляет прогресс по мере обработки видео.\' }}</p>' +
      '<p v-if="etaText" class="processing-eta muted" id="processing-eta">{{ etaText }}</p></div>' +
      '<div v-if="detail.is_ready && playlistSrc" class="watch-player-card"><video ref="videoRef" id="player" controls playsinline preload="metadata" class="watch-video" @play="onPlay" /></div>' +
      '<div class="watch-actions"><div class="watch-action"><span class="watch-action-icon">👁</span><span>Просмотры</span>' +
      '<strong id="views-count">{{ viewsCount != null ? viewsCount : detail.views_count }}</strong></div>' +
      '<button v-if="detail.is_ready && playlistSrc" type="button" class="watch-action" :disabled="prefetchBusy" @click="onPrefetchClick">' +
      '<span class="watch-action-icon">⬇</span><span>{{ prefetchBusy ? \'Скачивание\' : \'Чанки\' }}</span><strong>{{ prefetchBusy ? (prefetchPercent + \'%\') : (prefetchDone ? \'Готово\' : \'Скачать все\') }}</strong></button>' +
      '<a v-if="detail.original_path" class="watch-action" :href="storageUrl(detail.original_path)" :download="detail.original_filename"><span class="watch-action-icon">↓</span><span>Оригинал</span><strong>Скачать</strong></a></div>' +
      '<p v-if="prefetchHint" id="prefetch-hint" class="muted">{{ prefetchHint }}</p>' +
      '<p class="watch-detail-stats muted">Оригинал: {{ detail.original_size_label || \"—\" }}<br>Обработка: {{ detail.processing_duration_label || \"—\" }}<br>Сегментов HLS: {{ detail.hls_segment_count_label || \"—\" }}</p>' +
      '<details v-if="ffmpegLogShown" open><summary>FFmpeg log</summary><pre class="feed-log">{{ ffmpegLog }}</pre></details>' +
      '<p v-if="playerMessage" id="player-message" class="muted">{{ playerMessage }}</p>' +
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

      function bytesLabel(bytes) {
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
      return { overview, error, busy, msg, msgOk, reload, dropStuck, deleteOne, bytesLabel };
    },
    template:
      '<section class="feed-section">' +
      '<header class="hero social-hero"><div><p class="eyebrow">Админка</p><h1>Админка</h1>' +
      '<p class="muted">Сброс зависших в очереди/обработке и полный список роликов с удалением по одному. Удаление снимает запись из базы и файлы оригинала, HLS, превью и thumbnail.</p>' +
      '<div v-if="overview" class="admin-storage-summary">' +
      '<p class="admin-storage-summary-total">Всего файлов в <code class="admin-code">public/storage</code>: <strong>{{ bytesLabel(overview.storage.total) }}</strong></p>' +
      '<ul class="admin-storage-breakdown muted">' +
      '<li>Оригиналы (готовые файлы): <strong>{{ bytesLabel(overview.storage.originals_completed) }}</strong></li>' +
      '<li>Незавершённые загрузки Go (<code class="admin-code">*.part</code>): <strong>{{ bytesLabel(overview.storage.originals_partial) }}</strong></li>' +
      '<li>HLS (<code class="admin-code">.ts</code>): <strong>{{ bytesLabel(overview.storage.hls) }}</strong></li>' +
      '<li>Постеры: <strong>{{ bytesLabel(overview.storage.thumbnails) }}</strong></li>' +
      '<li>Превью для ленты: <strong>{{ bytesLabel(overview.storage.previews) }}</strong></li>' +
      '</ul>' +
      '<p class="muted admin-storage-footnote">По таблице ниже (сумма по роликам в БД): оригиналы {{ bytesLabel(overview.storage_listed_sums.originals) }}, HLS {{ bytesLabel(overview.storage_listed_sums.hls) }}, постер + превью {{ bytesLabel(overview.storage_listed_sums.thumb_preview) }}. Расхождение с шапкой возможно из‑за «осиротевших» файлов без записи в MySQL.</p>' +
      '</div></div></header>' +
      '<div class="section-heading"><div><p class="eyebrow">Действия</p><h2>Очередь и чистка</h2></div>' +
      '<button type="button" class="button" :disabled="busy" @click="reload">Обновить</button></div>' +
      '<div v-if="error" class="alert error"><p>{{ error }}</p></div><div v-else-if="!overview" class="muted">…</div>' +
      '<template v-else>' +
      '<div v-if="msg" class="alert" :class="msgOk ? \'status\' : \'error\'"><p>{{ msg }}</p></div>' +
      '<h2 style="margin:0 0 .75rem">Зависшие видео</h2>' +
      '<div v-if="!overview.stuck_videos.length" class="card empty-state"><h3>Нет роликов в очереди или обработке</h3><p class="muted">Все задачи завершены или ещё не созданы.</p></div>' +
      '<section v-else class="card"><p class="muted" style="margin-top:0">Статусы «в очереди» и «обработка».</p>' +
      '<button type="button" class="button" :disabled="busy" @click="dropStuck">Сбросить все зависшие ({{ overview.stuck_count }})</button>' +
      '<div style="margin-top:2rem;overflow-x:auto"><table class="admin-table" style="width:100%;border-collapse:collapse">' +
      '<thead><tr>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">ID</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Название</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Статус</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">%</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">Оригинал</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">HLS</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">Постер / превью</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Создано</th>' +
      '</tr></thead><tbody>' +
      '<tr v-for="v in overview.stuck_videos" :key="v.id">' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);font-family:monospace;font-size:.85rem">{{ v.id }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.title }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.status_label }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right">{{ v.progress_percent }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.original_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.hls_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.thumb_preview_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.created_label || \'\' }}</td>' +
      '</tr></tbody></table></div></section>' +
      '<section class="card" style="margin-top:2rem"><h2 style="margin-top:0">Все видео</h2>' +
      '<p class="muted" style="margin-bottom:1rem">Всего: <strong>{{ overview.total_count }}</strong></p>' +
      '<div v-if="!overview.all_videos.length" class="muted">В базе пока нет роликов.</div>' +
      '<div v-else style="overflow-x:auto"><table class="admin-table" style="width:100%;border-collapse:collapse">' +
      '<thead><tr>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">ID</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Название</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Статус</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">%</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">Оригинал</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">HLS</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)">Постер / превью</th>' +
      '<th style="text-align:left;padding:.5rem;border-bottom:1px solid var(--border,#333)">Создано</th>' +
      '<th style="text-align:right;padding:.5rem;border-bottom:1px solid var(--border,#333)"></th>' +
      '</tr></thead><tbody>' +
      '<tr v-for="v in overview.all_videos" :key="v.id">' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);font-family:monospace;font-size:.85rem">{{ v.id }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.title }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.status_label }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right">{{ v.progress_percent }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.original_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.hls_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right;white-space:nowrap">{{ v.thumb_preview_label || \'—\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%)">{{ v.created_label || \'\' }}</td>' +
      '<td style="padding:.5rem;border-bottom:1px solid rgb(255 255 255 / 8%);text-align:right"><button type="button" class="button button-danger" :disabled="busy" @click="deleteOne(v.id)" style="font-size:.85rem;padding:.35rem .65rem">Удалить</button></td>' +
      '</tr></tbody></table></div></section>' +
      '</template></section>',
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
      '<div class="container">' +
      '<div class="hero-tech-block hero-tech-block-full">' +
      '<p class="eyebrow">PHP 8.5 + Vue 3 (TS) SPA + RabbitMQ + Python worker + Go uploader + HLS.js + CDN</p>' +
      '<p class="hero-arch-overview muted">PHP-приложение отдаёт статику SPA и JSON API, хранит метаданные в MySQL и кладёт задачи конвертации в очередь RabbitMQ; Python worker асинхронно забирает job, прогоняет FFmpeg (HLS, превью, постер) и обновляет статус ролика в базе. Фронт — SPA на Vue 3 + TypeScript: роутинг, лента/категории/загрузка/админка, опрос статуса обработки и воспроизведение готового потока через HLS.js (или нативный HLS). Медиа-артефакты (HLS/постер/превью) могут раздаваться через CDN (по флагу в env). Отдельно считаются уникальные просмотры.</p>' +
      '</div>' +
      '<header class="hero social-hero"><div><h1>VideoHub</h1><p class="muted">Загружайте видео, следите за обработкой и смотрите готовые HLS-ролики в формате социальной ленты.</p></div>' +
      '<div style="display:flex;flex-wrap:wrap;gap:0.75rem;align-items:center"><RouterLink class="button" to="/upload">Загрузить видео</RouterLink></div></header>' +
      '<nav class="nav"><RouterLink class="button primary-action" to="/">Лента</RouterLink>' +
      '</nav><RouterView /></div>',
  };

  createApp(App).use(router).mount('#app');

  const s = document.createElement('style');
  s.textContent =
    '.watch-player-shell{background:#000}.watch-video{display:block;width:100%;max-height:76vh}' +
    '.feed-log{white-space:pre-wrap;font-size:12px;max-height:240px;overflow:auto;margin:0 18px 18px}';
  document.head.appendChild(s);
})();

