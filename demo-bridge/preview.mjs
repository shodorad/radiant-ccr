// The demo publishes to a preview site only. A site counts as preview when
// its host is local (DDEV, localhost) or listed in PREVIEW_HOSTS
// (comma-separated). Anything else is refused before a call is made.

const LOCAL = /(^|\.)ddev\.site$|^localhost$|^127\.0\.0\.1$/;

export function isPreview(url) {
  let host = '';
  try {
    host = new URL(url).hostname;
  }
  catch {
    return false;
  }
  const extra = (process.env.PREVIEW_HOSTS || '').split(',').map((h) => h.trim()).filter(Boolean);
  return LOCAL.test(host) || extra.includes(host);
}

export function previewUrl() {
  return process.env.SITE_CMS_URL || 'http://radiant-site.ddev.site';
}
