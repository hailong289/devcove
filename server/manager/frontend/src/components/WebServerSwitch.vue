<script setup>
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'

// Nginx, Apache and their shared access rules sit under one "Web server" menu entry.
const { t } = useI18n()
const route = useRoute()
const items = [
  { name: 'nginx', label: 'Nginx' },
  { name: 'apache', label: 'Apache' },
  { name: 'web-access', labelKey: 'access.tab' },
]
</script>

<template>
  <nav class="web-server-switch" :aria-label="t('nav.web_server')">
    <RouterLink
      v-for="item in items"
      :key="item.name"
      :to="{ name: item.name }"
      class="web-server-switch-item"
      :class="{ 'is-active': route.name === item.name }"
      :aria-current="route.name === item.name ? 'page' : undefined"
    >
      {{ item.labelKey ? t(item.labelKey) : item.label }}
    </RouterLink>
  </nav>
</template>
