export type HlsPrefetchProgress = {
  totalSegments: number;
  doneSegments: number;
  doneBytes: number;
  totalBytes: number | null;
  lastUrl?: string;
};

export type HlsPrefetchResult = {
  playlistUrl: string;
  segmentUrls: string[];
  doneSegments: number;
  failedSegments: number;
  doneBytes: number;
  totalBytes: number | null;
  failures: Array<{ url: string; error: string }>;
};

function parseM3uLines(text: string): string[] {
  return text
    .split(/\r?\n/g)
    .map((l) => l.trim())
    .filter((l) => l.length > 0);
}

function isComment(line: string): boolean {
  return line.startsWith('#');
}

function parseMasterVariantUris(lines: string[]): string[] {
  // EXT-X-STREAM-INF is followed by a URI line.
  const uris: string[] = [];
  for (let i = 0; i < lines.length; i++) {
    if (lines[i].startsWith('#EXT-X-STREAM-INF')) {
      const next = lines[i + 1];
      if (next && !isComment(next)) uris.push(next);
    }
  }
  return uris;
}

function parseMediaSegmentUris(lines: string[]): string[] {
  // In a media playlist, segment URIs are non-comment lines.
  return lines.filter((l) => !isComment(l));
}

async function fetchText(url: string): Promise<string> {
  const r = await fetch(url, { headers: { Accept: 'application/vnd.apple.mpegurl,*/*' }, cache: 'no-cache' });
  if (!r.ok) throw new Error(`playlist HTTP ${r.status}`);
  return await r.text();
}

async function resolveMediaPlaylistUrl(initialPlaylistUrl: string): Promise<string> {
  const text = await fetchText(initialPlaylistUrl);
  const lines = parseM3uLines(text);
  const variantUris = parseMasterVariantUris(lines);
  if (variantUris.length === 0) return initialPlaylistUrl; // already media playlist
  // Pick first variant (simple default).
  return new URL(variantUris[0], initialPlaylistUrl).toString();
}

async function getSegmentUrls(mediaPlaylistUrl: string): Promise<string[]> {
  const text = await fetchText(mediaPlaylistUrl);
  const lines = parseM3uLines(text);
  const segUris = parseMediaSegmentUris(lines);
  return segUris.map((u) => new URL(u, mediaPlaylistUrl).toString());
}

async function drainBody(r: Response): Promise<void> {
  if (!r.body) {
    await r.arrayBuffer();
    return;
  }
  const reader = r.body.getReader();
  try {
    while (true) {
      const { done } = await reader.read();
      if (done) break;
    }
  } finally {
    try {
      reader.releaseLock();
    } catch {
      /* ignore */
    }
  }
}

async function mapLimit<T>(
  items: T[],
  limit: number,
  fn: (item: T, idx: number) => Promise<void>,
): Promise<void> {
  const queue = items.slice();
  let idx = 0;
  const workers = Array.from({ length: Math.max(1, limit) }, async () => {
    while (queue.length) {
      const item = queue.shift() as T;
      const myIdx = idx++;
      await fn(item, myIdx);
    }
  });
  await Promise.all(workers);
}

export async function prefetchHlsVod(
  playlistUrl: string,
  options?: {
    concurrency?: number;
    signal?: AbortSignal;
    onProgress?: (p: HlsPrefetchProgress) => void;
  },
): Promise<HlsPrefetchResult> {
  const concurrency = Math.max(1, Math.min(8, options?.concurrency ?? 4));
  const absolutePlaylistUrl = new URL(playlistUrl, globalThis.location?.href ?? 'http://localhost/').toString();
  const playlist = await resolveMediaPlaylistUrl(absolutePlaylistUrl);
  const segmentUrls = await getSegmentUrls(playlist);

  let doneSegments = 0;
  let failedSegments = 0;
  let doneBytes = 0;
  let totalBytes: number | null = null;
  const failures: Array<{ url: string; error: string }> = [];

  // Try to estimate total bytes via HEAD (optional; skip errors).
  try {
    let sum = 0;
    for (const u of segmentUrls.slice(0, 12)) {
      const h = await fetch(u, { method: 'HEAD', signal: options?.signal }).catch(() => null);
      if (h && h.ok) {
        const cl = h.headers.get('content-length');
        if (cl) sum += Number(cl) || 0;
      }
    }
    if (sum > 0 && segmentUrls.length > 0) {
      totalBytes = Math.round((sum / Math.min(12, segmentUrls.length)) * segmentUrls.length);
    }
  } catch {
    /* ignore */
  }

  const progress = (lastUrl?: string) =>
    options?.onProgress?.({
      totalSegments: segmentUrls.length,
      doneSegments,
      doneBytes,
      totalBytes,
      lastUrl,
    });

  progress();

  await mapLimit(segmentUrls, concurrency, async (u) => {
    if (options?.signal?.aborted) throw new DOMException('Aborted', 'AbortError');
    try {
      const r = await fetch(u, { signal: options?.signal, cache: 'force-cache' });
      if (!r.ok) throw new Error(`HTTP ${r.status}`);
      const cl = r.headers.get('content-length');
      if (cl) doneBytes += Number(cl) || 0;
      await drainBody(r);
      doneSegments += 1;
      progress(u);
    } catch (e) {
      failedSegments += 1;
      const msg = e instanceof Error ? e.message : String(e);
      failures.push({ url: u, error: msg });
      progress(u);
    }
  });

  return {
    playlistUrl: playlist,
    segmentUrls,
    doneSegments,
    failedSegments,
    doneBytes,
    totalBytes,
    failures,
  };
}

