import { createRouter, createWebHistory } from 'vue-router';
import HomeView from '@/views/HomeView.vue';
import CategoryView from '@/views/CategoryView.vue';
import UploadView from '@/views/UploadView.vue';
import WatchView from '@/views/WatchView.vue';
import AdminView from '@/views/AdminView.vue';

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'home', component: HomeView },
    { path: '/category/:slug', name: 'category', component: CategoryView, props: true },
    { path: '/upload', name: 'upload', component: UploadView },
    { path: '/watch/:id', name: 'watch', component: WatchView, props: true },
    { path: '/admin', name: 'admin', component: AdminView },
  ],
  scrollBehavior() {
    return { top: 0 };
  },
});

export default router;
