function resolvePortalUrl(value, { packaged = false } = {}) {
  if (typeof value !== 'string' || !value.trim()) return null;

  let url;
  try { url = new URL(value); } catch { return null; }

  if (url.username || url.password || url.search || url.hash) return null;
  const hostname = url.hostname.toLowerCase();
  const loopback = hostname === 'localhost' || hostname === '::1' || /^127(?:\.\d{1,3}){3}$/.test(hostname);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && !packaged && loopback)) return null;

  return url.origin;
}

module.exports = { resolvePortalUrl };
