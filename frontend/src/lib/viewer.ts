/** Ключ зрителя для учёта просмотров (view.php). */

export function getViewerKey(): string {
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
