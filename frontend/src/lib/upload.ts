/** Чанковая загрузка в upload-service (Go), затем регистрация в PHP. Все записи — с токеном входа. */

import { authHeaders, errorText } from '@/lib/auth';

export async function uploadChunked(
  file: File,
  baseUrl: string,
  onProgress?: (percent: number) => void,
): Promise<{ upload_id: string; extension: string }> {
  const clean = baseUrl.replace(/\/$/, '');
  const create = await fetch(`${clean}/v1/uploads`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...authHeaders(),
    },
    body: JSON.stringify({
      filename: file.name,
      total_size: file.size,
      content_type: file.type || 'application/octet-stream',
    }),
  });
  if (!create.ok) {
    throw new Error(await errorText(create, `create upload: HTTP ${create.status}`));
  }
  const session = (await create.json()) as {
    upload_id: string;
    chunk_size_hint: number;
  };
  const chunkSize = Math.max(256 * 1024, Number(session.chunk_size_hint) || 8 * 1024 * 1024);
  let offset = 0;
  const total = file.size;
  while (offset < total) {
    const end = Math.min(offset + chunkSize, total) - 1;
    const blob = file.slice(offset, end + 1);
    const cr = `bytes ${offset}-${end}/${total}`;
    const put = await fetch(`${clean}/v1/uploads/${session.upload_id}/chunk`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/octet-stream',
        'Content-Range': cr,
        ...authHeaders(),
      },
      body: blob,
    });
    if (!put.ok) {
      throw new Error(await errorText(put, `chunk: HTTP ${put.status}`));
    }
    offset = end + 1;
    onProgress?.(Math.min(100, Math.round((offset / total) * 100)));
  }
  const done = await fetch(`${clean}/v1/uploads/${session.upload_id}/complete`, {
    method: 'POST',
    headers: { Accept: 'application/json', ...authHeaders() },
  });
  if (!done.ok) {
    throw new Error(await errorText(done, `complete: HTTP ${done.status}`));
  }
  const completed = (await done.json()) as {
    upload_id: string;
    extension: string;
  };
  return { upload_id: completed.upload_id, extension: completed.extension };
}

export async function registerStoredUpload(body: {
  upload_id: string;
  title: string;
  category_id: number;
  original_filename: string;
  original_extension: string;
}): Promise<{ video_id: string; watch_url: string }> {
  const r = await fetch('/upload_register.php', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...authHeaders(),
    },
    body: JSON.stringify(body),
  });
  if (!r.ok) throw new Error(await errorText(r, `register: HTTP ${r.status}`));
  const data = (await r.json()) as {
    ok?: boolean;
    errors?: string[];
    video_id?: string;
    watch_url?: string;
  };
  if (!data.ok) {
    throw new Error(data.errors?.[0] || `register: HTTP ${r.status}`);
  }
  return {
    video_id: data.video_id ?? '',
    watch_url: data.watch_url ?? '',
  };
}

export async function uploadMultipart(form: FormData): Promise<{ video_id: string; watch_url: string }> {
  const r = await fetch('/api/upload', { method: 'POST', body: form, headers: authHeaders() });
  if (!r.ok) throw new Error(await errorText(r, `multipart: HTTP ${r.status}`));
  const data = (await r.json()) as {
    ok?: boolean;
    errors?: string[];
    video_id?: string;
    watch_url?: string;
  };
  if (!data.ok) {
    throw new Error(data.errors?.[0] || `multipart: HTTP ${r.status}`);
  }
  return {
    video_id: data.video_id ?? '',
    watch_url: data.watch_url ?? '',
  };
}
