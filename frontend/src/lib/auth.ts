/**
 * Вход через Telegram-бота api.dermanov.ru (тот же, что у dermanov.ru/tts/).
 *
 * Страница берёт одноразовую ссылку на бота, человек жмёт «Войти» в Telegram,
 * страница опрашивает API и получает токен сессии на 30 дней. Токен уходит
 * заголовком Authorization во все записи: загрузку, регистрацию, админку.
 * Проверяет его Caddy на edge (forward_auth → /v1/auth/check), а не PHP.
 */

const KEY = 'vh_token';

export interface AuthUser {
  id: number;
  name: string;
  owner: boolean;
}

export function getToken(): string {
  try {
    return localStorage.getItem(KEY) || '';
  } catch {
    return '';
  }
}

function setToken(token: string): void {
  try {
    if (token) localStorage.setItem(KEY, token);
    else localStorage.removeItem(KEY);
  } catch {
    /* приватный режим: живём без запоминания */
  }
}

export function authHeaders(): Record<string, string> {
  const t = getToken();
  return t ? { Authorization: `Bearer ${t}` } : {};
}

/** Текст ошибки из ответа: videohub отдаёт error/errors, API входа — detail. */
export async function errorText(r: Response, fallback: string): Promise<string> {
  const data = (await r.json().catch(() => ({}))) as { error?: string; errors?: string[]; detail?: string };
  if (r.status === 401) setToken('');
  return data.error || data.errors?.[0] || data.detail || fallback;
}

export async function fetchMe(api: string): Promise<AuthUser | null> {
  if (!getToken()) return null;
  const r = await fetch(`${api}/v1/me`, { headers: authHeaders() });
  if (r.status === 401 || r.status === 403) {
    setToken('');
    return null;
  }
  if (!r.ok) throw new Error(`Вход: HTTP ${r.status}`);
  const d = (await r.json()) as { id: number; name: string | null; owner?: boolean };
  return { id: d.id, name: d.name || 'без имени', owner: !!d.owner };
}

export async function startLogin(api: string): Promise<{ nonce: string; link: string }> {
  const r = await fetch(`${api}/v1/auth/telegram/start`, { method: 'POST' });
  if (!r.ok) throw new Error(await errorText(r, `Вход: HTTP ${r.status}`));
  return (await r.json()) as { nonce: string; link: string };
}

/** true — вошли, false — ещё ждём нажатия в Telegram. Ошибка — ссылка устарела. */
export async function pollLogin(api: string, nonce: string): Promise<boolean> {
  const r = await fetch(`${api}/v1/auth/telegram/poll`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ nonce }),
  });
  if (!r.ok) throw new Error(await errorText(r, 'Ссылка для входа устарела, начните заново'));
  const d = (await r.json()) as { status: string; token?: string };
  if (d.status === 'ok' && d.token) {
    setToken(d.token);
    return true;
  }
  return false;
}

export async function logout(api: string): Promise<void> {
  const headers = authHeaders();
  setToken('');
  await fetch(`${api}/v1/auth/logout`, { method: 'POST', headers }).catch(() => undefined);
}
