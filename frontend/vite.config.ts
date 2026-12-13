import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { readFileSync } from 'node:fs';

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
  plugins: [react()],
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
