import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import { readFileSync } from 'node:fs';

// The portal favicon's source of truth is favicon.ico.b64 (plain text):
// the GitHub snapshot push used for this repo is UTF-8-only and cannot
// carry the binary .ico, so the build decodes the text source and emits
// dist/favicon.ico. Docker/Hostinger copy dist/ over public/, replacing
// the historical 0-byte public/favicon.ico. The senior ZIP also ships
// the decoded binary at public/favicon.ico + frontend/public/favicon.ico.
function faviconPlugin(): Plugin {
  return {
    name: 'eev-favicon',
    apply: 'build',
    generateBundle() {
      const encoded = readFileSync(new URL('./favicon.ico.b64', import.meta.url), 'utf8');
      this.emitFile({
        type: 'asset',
        fileName: 'favicon.ico',
        source: Buffer.from(encoded.replace(/\s+/g, ''), 'base64'),
      });
    },
  };
}

const laravelProxyTarget = process.env.EEV_LARAVEL_PROXY_URL ?? 'http://127.0.0.1:8001';
const lanReview = process.env.EEV_REVIEW_LAN_BIND === 'true';
const lanHostname = process.env.EEV_REVIEW_LAN_HOST;
const httpsPfxPath = process.env.EEV_VITE_HTTPS_PFX_PATH;
const httpsPfxPassphrase = process.env.EEV_VITE_HTTPS_PFX_PASSPHRASE;
const httpsKeyPath = process.env.EEV_VITE_HTTPS_KEY_PATH;
const httpsCertPath = process.env.EEV_VITE_HTTPS_CERT_PATH;
if (lanReview && !lanHostname) throw new Error('LAN review mode requires the exact host address.');
if (httpsPfxPath && (httpsKeyPath || httpsCertPath)) throw new Error('Configure either a PKCS#12 certificate or a PEM key pair.');
if (Boolean(httpsKeyPath) !== Boolean(httpsCertPath)) throw new Error('LAN review HTTPS requires both a key and a certificate.');
if (lanReview && !httpsPfxPath && (!httpsKeyPath || !httpsCertPath)) throw new Error('LAN review mode refuses to bind without HTTPS.');
if (httpsPfxPath && !httpsPfxPassphrase) throw new Error('LAN review PKCS#12 certificate needs a passphrase.');
const https = httpsPfxPath
  ? { pfx: readFileSync(httpsPfxPath), passphrase: httpsPfxPassphrase }
  : httpsKeyPath && httpsCertPath
    ? { key: readFileSync(httpsKeyPath), cert: readFileSync(httpsCertPath) }
  : undefined;

export default defineConfig({
  plugins: [react(), faviconPlugin()],
  build: {
    rollupOptions: {
      output: {
        // Vendor alag chunk: app code badalne par har deploy me poora
        // 137KB-gzip main bundle dobara download hota tha. React/router/
        // query vendor chunk hash nahi badlega, browser cache se chalega.
        // Function form zaroori hai: object form me 'react-dom' entry
        // react-dom/client subpath ko pakadti hi nahi thi, isliye poora
        // react-dom (625KB source) index chunk me tha aur har deploy par
        // dobara download hota tha (2026-12-21 all-portal audit).
        manualChunks: (id: string) => {
          if (/node_modules\/(react|react-dom|scheduler|react-router|react-router-dom|@tanstack\/react-query)\//.test(id)) {
            return 'vendor';
          }
          return undefined;
        },
        // pdf.js worker must ship as .js: some hosts serve .mjs as
        // text/plain, and with nosniff the browser then refuses the
        // module worker, so policy PDFs never render (2026-12-19).
        assetFileNames: (info) => info.name?.endsWith('.mjs')
          ? 'assets/[name]-[hash].js'
          : 'assets/[name]-[hash][extname]',
      },
    },
  },
  server: {
    host: lanReview ? lanHostname! : '127.0.0.1',
    strictPort: true,
    ...(lanReview ? { allowedHosts: [lanHostname!] } : {}),
    ...(https ? { https } : {}),
    proxy: {
      '/api': { target: laravelProxyTarget, changeOrigin: true },
      '/downloads': { target: laravelProxyTarget, changeOrigin: true },
      '/sanctum': { target: laravelProxyTarget, changeOrigin: true },
      '/login': { target: laravelProxyTarget, changeOrigin: true },
      '/logout': { target: laravelProxyTarget, changeOrigin: true },
      '/two-factor-challenge': { target: laravelProxyTarget, changeOrigin: true },
      '/forgot-password': {
        target: laravelProxyTarget, changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
      '/reset-password': {
        target: laravelProxyTarget, changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
    },
  },
});
