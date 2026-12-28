import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'path';

const alias = {
  '@': path.resolve(__dirname, 'resources/js'),
  'react': path.resolve(__dirname, 'node_modules/react'),
  'react-dom': path.resolve(__dirname, 'node_modules/react-dom'),
};

/**
 * `vite build --mode sw`: the service worker's background upload handler
 * (#508) as one classic script with a fixed name, public/build/sw-upload-sync.js,
 * which public/sw.js loads with importScripts. A service worker cannot import
 * the app's hashed ES modules, and its URL (/sw.js) and scope stay the same.
 * Runs after the app build and leaves its output in place.
 */
const serviceWorkerConfig = defineConfig({
  publicDir: false,
  resolve: { alias },
  build: {
    outDir: 'public/build',
    emptyOutDir: false,
    copyPublicDir: false,
    sourcemap: false,
    lib: {
      entry: path.resolve(__dirname, 'resources/js/sw/upload-sync.ts'),
      formats: ['iife'],
      name: 'voraUploadSync',
      fileName: () => 'sw-upload-sync.js',
    },
  },
});

const appConfig = defineConfig({
  plugins: [
    laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.jsx',
                'resources/js/home.tsx',
                'resources/js/navbar.tsx',
                // Each language's translations; App\Support\Locales::scripts() names them.
                ...['es', 'fr', 'zh_Hans', 'zh_Hant'].flatMap((locale) => [`resources/js/lang/${locale}.ts`, `resources/js/lang/admin/${locale}.ts`]),
                'resources/js/auth/verify-email.tsx',
                'resources/js/auth/pending-approval.tsx',
                'resources/js/auth/user-settings.tsx',
                'resources/js/auth/banned.tsx',
                'resources/js/auth/restrictions.tsx',
                'resources/js/user/provider-invitations.tsx',
                'resources/js/user/activity.tsx',
                'resources/js/user/privacy-check.tsx',
                'resources/js/user/hidden-items.tsx',
                'resources/js/user/your-media.tsx',
                'resources/js/user/profile-edit.tsx',
                'resources/js/admin/users.tsx',
                'resources/js/admin/agent-photos.ts',
                'resources/js/admin/invites.tsx',
                'resources/js/admin/audit-log.tsx',
                'resources/js/admin/mail-deliveries.tsx',
                'resources/js/admin/media-stats.tsx',
                'resources/js/admin/app-icon.tsx',
                'resources/js/admin/interests.tsx',
                'resources/js/admin/media.tsx',
                'resources/js/admin/media-duplicates.tsx',
                'resources/js/admin/media-thumbnails.tsx',
                'resources/js/admin/reports.tsx',
                'resources/js/admin/posts.tsx',
                'resources/js/admin/stories.tsx',
                'resources/js/admin/deleted-content.tsx',
                'resources/js/admin/static-pages.tsx',
                'resources/js/admin/features.tsx',
                'resources/js/location/admin-places.tsx',
                'resources/js/community/feed.tsx',
                'resources/js/community/notifications-page.tsx',
                'resources/js/community/post-view.tsx',
                'resources/js/interests/page.tsx',
                'resources/js/interests/page.tsx',
                'resources/js/chat/page.tsx',
                'resources/js/user/explore.tsx',
                'resources/js/user/follow-directory.tsx',
                'resources/js/user/follow-profile.tsx',
                'resources/js/user/follow-requests.tsx',
                'resources/js/user/persona-editor.tsx',
                'resources/js/user/persona-followers.tsx',
                'resources/js/user/persona-profile.tsx',
                'resources/js/media/view.tsx',
                'resources/js/media/edit.tsx',
                'resources/js/share/view.tsx',
                'resources/js/library/page.tsx',
                'resources/js/library/item-page.tsx',
                'resources/js/media/upload-page.tsx',
                'resources/js/events/page.tsx',
                'resources/js/events/organizer.tsx',
                'resources/js/events/slideshow.tsx',
                'resources/js/events/form-page.tsx',
                'resources/js/events/guests.tsx',
                'resources/js/events/guest-link.tsx',
                'resources/js/events/guest-link-card.ts',
                'resources/js/stories/page.tsx',
                'resources/js/stories/reader.tsx',
            ],
      refresh: true,
    }),
    react(),
    tailwindcss(),
  ],
  resolve: { alias },
  build: {
    rollupOptions: {
      external: (id) => /\.test\.[tj]sx?$/.test(id) || id.includes('/__tests__/'),
    }
  }
});

export default defineConfig(({ mode }) => (mode === 'sw' ? serviceWorkerConfig : appConfig));
