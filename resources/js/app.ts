import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h, type DefineComponent } from 'vue';
import { getTelegramInitData } from './runtime/clientRuntime';

const isTelegramMiniApp =
    getTelegramInitData() !== null ||
    (typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).has('telegram_entry'));

createInertiaApp({
    http: {
        xsrfCookieName: isTelegramMiniApp ? 'XSRF-TOKEN-MINI-APP' : 'XSRF-TOKEN',
    },
    title: (title) => (title ? `${title} · Chuklov` : 'Chuklov'),
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
});
