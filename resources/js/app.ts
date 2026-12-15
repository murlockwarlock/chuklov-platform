import { createInertiaApp, http } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h, type DefineComponent } from 'vue';
import {
    getTelegramInitData,
    isClientPortalLocation,
    TELEGRAM_MINI_APP_CONTEXT_HEADER,
    TELEGRAM_MINI_APP_CONTEXT_VALUE,
} from './runtime/clientRuntime';

const isTelegramMiniApp =
    isClientPortalLocation() &&
    (getTelegramInitData() !== null ||
        (typeof window !== 'undefined' &&
            new URLSearchParams(window.location.search).has('telegram_entry')));

if (isTelegramMiniApp) {
    http.onRequest((config) => ({
        ...config,
        headers: {
            ...config.headers,
            [TELEGRAM_MINI_APP_CONTEXT_HEADER]: TELEGRAM_MINI_APP_CONTEXT_VALUE,
        },
    }));
}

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
