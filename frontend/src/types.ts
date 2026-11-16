export interface AppConfig {
  upload_service_public_url: string;
  cdn_enabled: boolean;
  cdn_public_url: string | null;
  upload_max_bytes: number;
  upload_max_label: string;
  video_accept: string;
  /** api.dermanov.ru: вход через Telegram-бота. null — вход не настроен. */
  auth_api_url: string | null;
}

export interface Category {
  id: number;
  name: string;
  slug: string;
  videos_count: number;
}

export interface FeedVideo {
  id: string;
  category_id: number;
  category_name: string;
  category_slug: string;
  title: string;
  original_filename: string;
  status: string;
  status_label: string;
  progress_percent: number;
  thumbnail_path: string | null;
  preview_path: string | null;
  hls_playlist_path: string;
  created_at: string;
  duration_compact_label: string | null;
  views_count: number;
  is_ready: boolean;
  watch_path: string;
  watch_url: string;
}

export interface DetailVideo extends FeedVideo {
  original_path: string | null;
  original_size_bytes: number | null;
  original_size_label: string | null;
  hls_segment_count: number | null;
  hls_segment_count_label: string | null;
  duration_seconds: number | null;
  ffmpeg_log: string;
  queued_at: string | null;
  processing_started_at: string | null;
  processed_at: string | null;
  processing_duration_label: string | null;
}

export interface VideoStatusJson {
  id: string;
  status: string;
  label: string;
  progress_percent: number;
  duration_seconds: number | null;
  original_size_bytes: number | null;
  watch_url: string;
  updated_at: string;
  queued_at: string | null;
  processing_started_at: string | null;
  processed_at: string | null;
  ffmpeg_log: string;
}
