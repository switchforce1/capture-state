// The rules of App\Http\UrlBlocklist, for the browser of the journeys: the same comparison, on addresses
// the browser has already put in their canonical form. Change both together (UrlBlocklistCest compares them).

/** Percent-decoded once, lowercase; an invalid sequence stays readable instead of throwing. */
const decode = (text) => Buffer.from(
  Buffer.from(text, 'utf8').toString('latin1').replace(/%([0-9a-f]{2})/gi, (_, code) => String.fromCharCode(parseInt(code, 16))),
  'latin1',
).toString('utf8').toLowerCase();

const split = (address) => {
  let url;
  try {
    url = new URL(address);
  } catch {
    return null;
  }
  const host = url.hostname.replace(/^\[|\]$/g, '').replace(/\.+$/, '').toLowerCase();
  if (host === '') {
    return null;
  }

  return {
    host,
    authority: host + (['', '80', '443'].includes(url.port) ? '' : `:${url.port}`),
    path: decode(url.pathname) || '/',
    query: decode(url.search.replace(/^\?/, '')),
  };
};

const glob = (pattern, text) => {
  const pieces = pattern.split('*');
  const first = pieces.shift();
  if (pieces.length === 0) {
    return first === text;
  }
  const last = pieces.pop();
  if (text.length < first.length + last.length || !text.startsWith(first) || !text.endsWith(last)) {
    return false;
  }
  let position = first.length;
  const end = text.length - last.length;
  for (const piece of pieces) {
    if (piece !== '') {
      const found = text.indexOf(piece, position);
      if (found === -1 || found + piece.length > end) {
        return false;
      }
      position = found + piece.length;
    }
  }

  return true;
};

const trimSlashes = (text) => text.replace(/\/+$/, '');

/** Whether one of the rules ({kind, value}) forbids the address. */
export const isBlocked = (rules, address) => {
  if (!Array.isArray(rules) || rules.length === 0) {
    return false;
  }
  const parts = split(address);
  if (parts === null) {
    return false;
  }
  const path = parts.authority + parts.path;
  const full = path + (parts.query === '' ? '' : `?${parts.query}`);

  return rules.some(({ kind, value }) => {
    switch (kind) {
      case 'domain':
        return parts.host === value || parts.host.endsWith(`.${value}`);
      case 'url':
        return value.includes('?') ? full === value : trimSlashes(path) === trimSlashes(value);
      case 'pattern':
        return glob(value, full);
      default:
        return false;
    }
  });
};
