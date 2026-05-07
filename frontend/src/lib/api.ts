import type { AppConfig, Category, DetailVideo, FeedVideo } from '@/types';

const FEED_TTL_MS = 30_000;
const CONFIG_TTL_MS = 60_000;

const CDN_PREFIXES = ['/storage/hls/', '/storage/thumbnails/', '/storage/previews/'] as const;

let categoriesPayload: { at: number; data: Category[] } | null = null;
let categoriesInFlight: Promise<Category[]> | null = null;

const videosPayload = new Map<string, { at: number; data: FeedVideo[] }>();
const videosInFlight = new Map<string, Promise<FeedVideo[]>>();

let configPayload: { at: number; data: AppConfig } | null = null;
let configInFlight: Promise<AppConfig> | null = null;

function videosKey(categorySlug?: string): string {
  return categorySlug && categorySlug !== '' ? categorySlug : '__all__';
}

/** Сброс кэша списков после загрузки видео или админских изменений. */
export function invalidateFeedListCache(): void {
  categoriesPayload = null;
  categoriesInFlight = null;
  videosPayload.clear();
  videosInFlight.clear();
}

export async function getConfig(): Promise<AppConfig> {
  const now = Date.now();
  if (configPayload && now - configPayload.at < CONFIG_TTL_MS) {
    return configPayload.data;
  }
  if (configInFlight) return configInFlight;
  const p = fetch('/api/config')
    .then(async (r) => {
      if (!r.ok) throw new Error('Не удалось загрузить /api/config');
      return (await r.json()) as AppConfig;
    })
    .then((data) => {
      configPayload = { at: Date.now(), data };
      configInFlight = null;
      return data;
    })
    .catch((e) => {
      configInFlight = null;
      throw e;
    });
  configInFlight = p;
  return p;
}

export async function getCategories(): Promise<Category[]> {
  const now = Date.now();
  if (categoriesPayload && now - categoriesPayload.at < FEED_TTL_MS) {
    return categoriesPayload.data;
  }
  if (categoriesInFlight) return categoriesInFlight;
  const p = fetch('/api/categories')
    .then(async (r) => {
      if (!r.ok) throw new Error('Не удалось загрузить категории');
      const data = await r.json();
      return data.categories as Category[];
    })
    .then((list) => {
      categoriesPayload = { at: Date.now(), data: list };
      categoriesInFlight = null;
      return list;
    })
    .catch((e) => {
      categoriesInFlight = null;
      throw e;
    });
  categoriesInFlight = p;
  return p;
}

export async function getVideos(categorySlug?: string): Promise<FeedVideo[]> {
  const key = videosKey(categorySlug);
  const now = Date.now();
  const hit = videosPayload.get(key);
  if (hit && now - hit.at < FEED_TTL_MS) {
    return hit.data;
  }
  if (videosInFlight.has(key)) return videosInFlight.get(key)!;
  const q = categorySlug ? `?category_slug=${encodeURIComponent(categorySlug)}` : '';
  const p = fetch(`/api/videos${q}`)
    .then(async (r) => {
      if (!r.ok) throw new Error('Не удалось загрузить видео');
      const data = await r.json();
      return data.videos as FeedVideo[];
    })
    .then((list) => {
      videosPayload.set(key, { at: Date.now(), data: list });
      videosInFlight.delete(key);
      return list;
    })
    .catch((e) => {
      videosInFlight.delete(key);
      throw e;
    });
  videosInFlight.set(key, p);
  return p;
}

export async function getVideo(id: string): Promise<DetailVideo> {
  const r = await fetch(`/api/videos/${encodeURIComponent(id)}`);
  if (!r.ok) throw new Error('Видео не найдено');
  const data = await r.json();
  return data.video as DetailVideo;
}

export function storageUrl(path: string | null | undefined): string {
  if (!path) return '';
  if (path.startsWith('http')) return path;

  const normalized = path.startsWith('/') ? path : `/${path}`;
  const cfg = configPayload?.data;
  if (!cfg?.cdn_enabled || !cfg.cdn_public_url) return normalized;

  if (!CDN_PREFIXES.some((p) => normalized.startsWith(p))) return normalized;

  return `${cfg.cdn_public_url}${normalized}`;
}
