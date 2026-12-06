/**
 * The Licences section's one HTTP helper: JSON in/out against the site's REST
 * root with the boot global's `wp_rest` nonce. No retries, no nonce refresh
 * (`/license` returns none — dock-licenses blueprint §2 decision 7).
 */

/** A `WP_Error` body, or a transport failure shaped like one. */
export interface ApiError {
  code: string;
  message: string;
  status: number;
  data: Record<string, unknown>;
}

export async function request<T>(
  rest: { root: string; nonce: string },
  method: 'GET' | 'POST' | 'DELETE',
  path: string,
  body?: unknown,
): Promise<T> {
  // `rest_url()` is either `/wp-json/` or `/?rest_route=/` — append, never join;
  // under the second, the path's own query string continues with `&`.
  let rel = path.replace(/^\//, '');
  if (rest.root.includes('?')) rel = rel.replace('?', '&');
  const url = rest.root + rel;
  let res: Response;
  try {
    res = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers: {
        'X-WP-Nonce': rest.nonce,
        ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw { code: 'network', message: '', status: 0, data: {} } satisfies ApiError;
  }

  const json = (await res.json().catch(() => null)) as Record<string, unknown> | null;
  if (!res.ok) {
    const data = (json?.data as Record<string, unknown> | undefined) ?? {};
    throw {
      code: typeof json?.code === 'string' ? json.code : 'http_error',
      message: typeof json?.message === 'string' ? json.message : '',
      status: res.status,
      data,
    } satisfies ApiError;
  }

  // A 2xx whose body is not a JSON object (a PHP notice printed before the JSON,
  // a proxy page) is not a licence state: fail it, so the row keeps what it had.
  if (json === null || typeof json !== 'object' || Array.isArray(json)) {
    throw { code: 'bad_body', message: '', status: res.status, data: {} } satisfies ApiError;
  }

  return json as T;
}
