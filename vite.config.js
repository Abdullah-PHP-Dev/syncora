import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import vue from '@vitejs/plugin-vue2'

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/apps.css',
                'resources/css/marketing.css',
                'resources/css/marketing-home.css',
                'resources/js/app.js',
                'resources/js/apps.js',
                'resources/js/register.js',
                'resources/js/verify-email.js',
                'resources/js/welcome.js',
                'resources/js/growth.js',
            ],
            refresh: true,
        }),

        vue(),
    ],

    resolve: {
        alias: {
            vue: 'vue/dist/vue.esm.js',
        },
    },
})
