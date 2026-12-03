import { defineConfig } from 'astro/config';
import tailwind from '@astrojs/tailwind';
import sitemap from '@astrojs/sitemap';
import cloudflare from '@astrojs/cloudflare';

// https://astro.build/config
export default defineConfig({
  site: process.env.SITE_URL || 'https://211marketing.com',
  output: 'static',
  adapter: cloudflare({
    imageService: 'passthrough'
  }),
  integrations: [
    tailwind(),
    sitemap({
      filter: (page) => !page.includes('/api/') && !page.includes('/404'),
      changefreq: 'weekly',
      priority: 0.7
    })
  ],
  vite: {
    build: {
      sourcemap: false,
      assetsInlineLimit: 0
    }
  }
});
