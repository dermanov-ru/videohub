<template>
  <div class="container">
    <header class="hero">
      <div>
        <p class="eyebrow">VideoHub</p>
        <h1>Видео в HLS</h1>
        <p class="muted">SPA на Vue 3 — лента, категории, загрузка и просмотр.</p>
      </div>
    </header>
    <nav class="nav">
      <RouterLink class="button ghost" to="/">Лента</RouterLink>
      <RouterLink class="button ghost" to="/upload">Загрузить</RouterLink>
      <RouterLink class="button ghost" to="/admin">Админ</RouterLink>
    </nav>
    <RouterView />
  </div>
</template>

<script setup lang="ts"></script>
