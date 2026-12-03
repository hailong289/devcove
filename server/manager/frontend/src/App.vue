<script setup>
import { onMounted, onUnmounted, computed, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Message from 'primevue/message'
import SelectButton from 'primevue/selectbutton'
import Tag from 'primevue/tag'
import ToastHost from './components/ToastHost.vue'
import SiteReadinessDialog from './components/SiteReadinessDialog.vue'
import PullProgressPanel from './components/PullProgressPanel.vue'
import AppearanceMenu from './components/AppearanceMenu.vue'
import RouteTabs from './components/RouteTabs.vue'
import SplitPane from './components/SplitPane.vue'
import ConfirmDialog from 'primevue/confirmdialog'
import { useManager } from './composables/useManager'
import { useTour } from './composables/useTour'
import { applyThemeMode, readStoredThemeMode } from './lib/appearance'
import { isSubPageRoute, resolveTab, routeTabs, splitTabs, tabLabel, tabWrapper, upsertTab } from './lib/routeTabs'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const brandIcon = `${import.meta.env.BASE_URL}favicon.svg`
const {
  fatalError,
  loadForRoute,
  refreshForRoute,
  screenScope,
  startStatusStreams,
  stopStatusStreams,
  bootstrapped,
  data,
} = useManager()
const { startCurrentTour } = useTour()

const showChrome = computed(() => route.meta?.manager === true)

// Runs before the first render so KeepAlive already includes the landing view.
// Only track sub-pages (not top-level nav routes) as open tabs.
watch(
  () => route.fullPath,
  () => {
    if (showChrome.value && isSubPageRoute(route.name))
      routeTabs.value = upsertTab(routeTabs.value, route.path, route.fullPath)
  },
  { immediate: true },
)
const tabPaths = computed(() => routeTabs.value.map((tab) => tab.path))

// One status stream feeds every pane, so widen it when they need different subsystems.
const statusScope = computed(() => {
  const main = screenScope(route.name)
  const same = splitTabs.value.every((pane) => screenScope(resolveTab(router, pane.fullPath).name) === main)
  return same ? main : 'all'
})
const paneCount = computed(() => (showChrome.value ? splitTabs.value.length + 1 : 1))
const mainLabel = computed(() => tabLabel(router, t, data.servers, route.fullPath))

const accessBadge = computed(() => t('header.local_only'))

const localeOptions = [
  { label: 'VI', value: 'vi' },
  { label: 'EN', value: 'en' },
]

const navItems = computed(() => [
  {
    label: t('nav.home'),
    route: '/',
    tour: 'nav-home',
    active: route.name === 'home',
  },
  {
    label: t('nav.domains'),
    route: '/domains',
    tour: 'nav-domains',
    active: route.name === 'domains',
  },
  {
    label: t('nav.web_server'),
    route: '/nginx',
    tour: 'nav-nginx',
    active: ['nginx', 'apache', 'web-access'].includes(route.name),
  },
  {
    label: t('nav.php_controller'),
    route: '/php-controller',
    tour: 'nav-php-controller',
    active: route.name === 'php-controller',
  },
  {
    label: t('nav.cron'),
    route: '/cron',
    tour: 'nav-cron',
    active: route.name === 'cron',
  },
  {
    label: t('nav.services'),
    route: '/services',
    tour: 'nav-services',
    active:
      route.name === 'services' ||
      route.name === 'service-logs' ||
      route.name === 'compose-yaml' ||
      route.name === 'compose-file-logs',
  },
  {
    label: t('nav.logs'),
    route: '/logs',
    tour: 'nav-logs',
    active: route.name === 'logs',
  },
  {
    label: t('nav.dashboard'),
    route: '/dashboard',
    tour: 'nav-dashboard',
    active: route.name === 'dashboard',
  },
  {
    label: t('nav.php_versions'),
    route: '/php-versions',
    tour: 'nav-php',
    active:
      route.name === 'php-versions' ||
      route.name === 'php-version-detail' ||
      route.name === 'php-version-catalog' ||
      route.name === 'php-version-supervisor' ||
      route.name === 'php-version-run' ||
      route.name === 'php-version-logs' ||
      route.name === 'php-compose-yaml' ||
      route.name === 'php-composer',
  },
])

function onSystemThemeChange() {
  if (readStoredThemeMode() === 'system') applyThemeMode('system')
}

function setLocale(next) {
  if (!next) return
  locale.value = next
  try {
    localStorage.setItem('manager-locale', next)
  } catch (_) {}
  document.documentElement.lang = next
}

function updateTitle() {
  const pageKey = route.meta?.titleKey
  document.title = pageKey ? `${t(pageKey)} · ${t('page.title')}` : t('page.title')
}

function shouldStreamStatus() {
  return document.visibilityState === 'visible' && bootstrapped.value && showChrome.value
}

function syncStatusTransport() {
  if (shouldStreamStatus()) startStatusStreams(statusScope.value)
  else stopStatusStreams()
}

onMounted(async () => {
  applyThemeMode(readStoredThemeMode())
  matchMedia('(prefers-color-scheme: dark)').addEventListener('change', onSystemThemeChange)
  updateTitle()
  if (showChrome.value && route.meta?.manager) {
    await loadForRoute(route.name)
  }
  document.addEventListener('visibilitychange', onVisibilityRefresh)
  syncStatusTransport()
})

onUnmounted(() => {
  matchMedia('(prefers-color-scheme: dark)').removeEventListener('change', onSystemThemeChange)
  document.removeEventListener('visibilitychange', onVisibilityRefresh)
  stopStatusStreams()
})

function onVisibilityRefresh() {
  if (shouldStreamStatus()) {
    refreshForRoute(route.name)
    startStatusStreams(statusScope.value)
  } else {
    stopStatusStreams()
  }
}

watch([bootstrapped, showChrome, statusScope], () => {
  syncStatusTransport()
})

watch(locale, () => {
  updateTitle()
})

watch(
  () => [showChrome.value, route.name],
  async ([chrome, name]) => {
    if (!chrome || !route.meta?.manager) return
    await loadForRoute(name)
    syncStatusTransport()
  },
)

watch(() => route.fullPath, updateTitle)
</script>

<template>
  <main class="shell">
    <header v-if="showChrome" class="app-header" data-tour="app-header">
      <div class="app-brand">
        <img :src="brandIcon" alt="" width="52" height="52" />
        <div>
          <h1>{{ t('header.title') }}</h1>
          <p>{{ t('header.subtitle') }}</p>
        </div>
      </div>
      <div class="header-actions">
        <Tag :value="accessBadge" severity="info" rounded />
        <Button
          type="button"
          data-tour="tour-replay"
          :label="t('tour.button')"
          severity="secondary"
          outlined
          size="small"
          @click="startCurrentTour({ force: true })"
        />
        <div class="switcher">
          <span class="switcher-label">{{ t('language.label') }}</span>
          <SelectButton
            :model-value="locale"
            :options="localeOptions"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            :aria-label="t('language.label')"
            @update:model-value="setLocale"
          />
        </div>
        <AppearanceMenu />
      </div>
    </header>

    <nav v-if="showChrome" class="app-nav" aria-label="Main" data-tour="app-nav">
      <ul class="app-nav-list">
        <li v-for="item in navItems" :key="item.route">
          <RouterLink
            :to="item.route"
            class="app-nav-link"
            :class="{ 'is-active': item.active }"
            :data-tour="item.tour"
            :aria-current="item.active ? 'page' : undefined"
          >
            {{ item.label }}
          </RouterLink>
        </li>
      </ul>
    </nav>

    <RouteTabs v-if="showChrome && routeTabs.length > 0" />

    <Message
      v-if="showChrome && fatalError"
      severity="error"
      :closable="false"
    >
      {{ fatalError }}
    </Message>
    <div
      v-if="!showChrome || !fatalError"
      class="workspace"
      :class="paneCount > 1 && ['is-split', `panes-${paneCount}`]"
    >
      <div class="workspace-main">
        <!-- Same bar height as side panes so every area starts on one line. -->
        <header v-if="paneCount > 1" class="split-pane-bar is-main">
          <span class="split-pane-title">{{ mainLabel }}</span>
        </header>
        <RouterView v-slot="{ Component, route: viewRoute }">
          <KeepAlive :include="tabPaths">
            <component :is="tabWrapper(viewRoute.path)" :key="viewRoute.path">
              <component :is="Component" />
            </component>
          </KeepAlive>
        </RouterView>
      </div>
      <template v-if="showChrome">
        <SplitPane v-for="pane in splitTabs" :key="pane.id" :pane-id="pane.id" />
      </template>
    </div>
    <ToastHost />
    <SiteReadinessDialog />
    <ConfirmDialog class="manager-confirm-dialog" />
    <PullProgressPanel />
  </main>
</template>
