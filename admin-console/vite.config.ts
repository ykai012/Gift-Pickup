import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig(({ command, mode }) => {
  if (command === 'build') {
    const apiBase = loadEnv(mode, '.', 'VITE_').VITE_API_BASE_URL
    let valid = false
    try {
      const url = new URL(apiBase)
      valid = ['http:', 'https:'].includes(url.protocol)
        && !/(?:^|\.)(?:invalid|example\.com)$/.test(url.hostname)
        && url.hostname !== 'your-api.example.com'
    } catch { /* Missing or invalid API URLs must stop deployment builds. */ }
    if (!valid) throw new Error('Configure VITE_API_BASE_URL before building, or use npm run build:trial for the local trial.')
  }
  return {
    plugins: [vue()],
    server: { host: '127.0.0.1' },
  }
})
