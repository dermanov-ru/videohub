<template>
  <div class="container">
    <div class="hero-tech-block hero-tech-block-full">
      <p class="eyebrow">PHP 8.5 + Vue 3 (TS) SPA + RabbitMQ + Python worker + Go uploader + HLS.js + CDN</p>
      <p class="hero-arch-overview muted">
        PHP-приложение отдаёт статику SPA и JSON API, хранит метаданные в MySQL и кладёт задачи конвертации в очередь
        RabbitMQ; Python worker асинхронно забирает job, прогоняет FFmpeg (HLS, превью, постер) и обновляет статус
        ролика в базе. Фронт — SPA на Vue 3 + TypeScript: роутинг, лента/категории/загрузка/админка, опрос статуса
        обработки и воспроизведение готового потока через HLS.js (или нативный HLS). Медиа-артефакты (HLS/постер/превью)
        могут раздаваться через CDN (по флагу в env). Отдельно считаются уникальные просмотры.
      </p>
    </div>

    <header class="hero social-hero">
      <div>
        <h1>VideoHub</h1>
        <p class="muted">Загружайте видео, следите за обработкой и смотрите готовые HLS-ролики в формате социальной ленты.</p>
      </div>
      <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center">
        <RouterLink class="button" to="/upload">Загрузить видео</RouterLink>
      </div>
    </header>
    <nav class="nav">
      <RouterLink class="button" to="/">Лента</RouterLink>
      <RouterLink class="button" to="/upload">Загрузить</RouterLink>
      <RouterLink class="button" to="/admin">Админ</RouterLink>
    </nav>
    <RouterView />
  </div>
</template>

<script setup lang="ts"></script>
