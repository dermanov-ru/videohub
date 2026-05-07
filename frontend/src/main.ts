import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import './assets/app.css';

(async () => {
  try {
    // Прогреваем конфиг до первого рендера, чтобы CDN-URLs применились сразу.
    const { getConfig } = await import('./lib/api');
    await getConfig();
  } catch {
    // Конфиг не критичен для рендера; продолжим без него.
  }

  createApp(App).use(router).mount('#app');
})();
