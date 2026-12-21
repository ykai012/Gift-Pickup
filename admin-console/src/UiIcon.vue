<template>
  <svg :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <path v-for="(path, index) in paths[name] || paths.gift" :key="index" :d="path" />
  </svg>
</template>

<script setup lang="ts">
withDefaults(defineProps<{ name: string; size?: number }>(), { size: 20 })
const paths: Record<string, string[]> = {
  grid: ['M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z'],
  gift: ['M3 8h18v4H3zM5 12v9h14v-9M12 8v13', 'M12 8H8a3 3 0 1 1 3-3l1 3Zm0 0h4a3 3 0 1 0-3-3l-1 3Z'],
  orders: ['M6 3h12v18H6zM9 7h6M9 11h6M9 15h3', 'm14 17 1.5 1.5L19 15'],
  sale: ['M3 7h18l-2 13H5L3 7ZM8 7V5a4 4 0 0 1 8 0v2M9 12h6'],
  box: ['m3 7 9-5 9 5v10l-9 5-9-5V7Zm0 0 9 5 9-5M12 12v10M7.5 4.5l9 5'],
  tag: ['M3 3h8l10 10-8 8L3 11V3Z', 'M7 7h.01'],
  store: ['M4 10v11h16V10M3 10l2-7h14l2 7M3 10a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0M9 21v-7h6v7'],
  chart: ['M4 3v18h17M8 16v-4M13 16V8M18 16V5'],
  download: ['M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5'],
  settings: ['M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z', 'm10 3-.5 3-2 1-3-.5L3 10l2 2-2 2 1.5 3.5 3-.5 2 1 .5 3h4l.5-3 2-1 3 .5L21 14l-2-2 2-2-1.5-3.5-3 .5-2-1L14 3h-4Z'],
  shield: ['m12 2 9 4v6c0 5-9 10-9 10S3 17 3 12V6l9-4Z', 'm8 12 3 3 5-6'],
  arrow: ['M4 12h16m-6-6 6 6-6 6'],
  chevron: ['m9 5 7 7-7 7'],
  logout: ['M9 3H4v18h5M9 12h12m-5-5 5 5-5 5'],
  clock: ['M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0ZM12 7v5l3 2'],
  calendar: ['M4 5h16v16H4zM8 3v4M16 3v4M4 10h16M8 14h2M14 14h2'],
  check: ['m5 12 4 4L19 6'],
  refresh: ['M20 7v5h-5M4 17v-5h5', 'M5.2 8a7 7 0 0 1 11.5-3L20 8M4 16l3.3 3A7 7 0 0 0 18.8 16'],
  eye: ['M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z', 'M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z'],
  lock: ['M5 10h14v11H5zM8 10V6a4 4 0 0 1 8 0v4'],
  user: ['M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM4 21v-3a8 8 0 0 1 16 0v3'],
  leaf: ['M20 3C8 1 2 7 5 14s15 5 15-11ZM4 21 16 8'],
  menu: ['M4 6h16M4 12h16M4 18h16'],
  close: ['m6 6 12 12M6 18 18 6'],
  help: ['M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0ZM9.5 8.5a2.5 2.5 0 1 1 4 2L12 12v2M12 17h.01'],
}
</script>
