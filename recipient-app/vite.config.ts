import { defineConfig } from 'vite'
import uniPluginModule from '@dcloudio/vite-plugin-uni'

// The published CommonJS plugin can be wrapped twice by Vite's config loader.
const pluginExport = uniPluginModule as unknown as { default?: unknown }
const uni = (typeof uniPluginModule === 'function'
  ? uniPluginModule
  : typeof pluginExport.default === 'function'
    ? pluginExport.default
    : (pluginExport.default as { default: typeof uniPluginModule }).default)

export default defineConfig({
  plugins: [uni()],
})
