import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'path';

export default defineConfig({
  plugins: [
    laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.jsx',
                'resources/js/home.tsx',
                'resources/js/navbar.tsx',
                'resources/js/auth/verify-email.tsx',
                'resources/js/auth/pending-approval.tsx',
                'resources/js/auth/user-settings.tsx',
                'resources/js/auth/banned.tsx',
                'resources/js/auth/restrictions.tsx',
                'resources/js/user/provider-invitations.tsx',
                'resources/js/user/activity.tsx',
                'resources/js/user/privacy-check.tsx',
                'resources/js/user/your-media.tsx',
                'resources/js/user/profile-edit.tsx',
                'resources/js/admin/users.tsx',
                'resources/js/admin/invites.tsx',
                'resources/js/admin/audit-log.tsx',
                'resources/js/admin/mail-deliveries.tsx',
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
                'resources/js/events/form-page.tsx',
                'resources/js/stories/page.tsx',
                'resources/js/stories/reader.tsx',
            ],
      refresh: true,
    }),
    react(),
    tailwindcss(),
  ],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, 'resources/js'),
      'react': path.resolve(__dirname, 'node_modules/react'),
      'react-dom': path.resolve(__dirname, 'node_modules/react-dom'),
    },
  },
  build: {
    rollupOptions: {
      external: (id) => /\.test\.[tj]sx?$/.test(id) || id.includes('/__tests__/'),
    }
  }
});
