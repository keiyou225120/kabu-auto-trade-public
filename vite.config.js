import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/dashboard.js', 'resources/js/conditions.js', 'resources/js/backtest-run.js', 'resources/js/backtest-result.js', 'resources/js/backtest-stock.js', 'resources/js/backtest-export.js', 'resources/js/bulk-delete.js', 'resources/js/stock-set.js', 'resources/js/rule-generation.js', 'resources/js/trading.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
