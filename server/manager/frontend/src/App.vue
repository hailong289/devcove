<script setup>
import { onMounted, onUnmounted, computed, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Message from 'primevue/message'
import SelectButton from 'primevue/selectbutton'
import ToastHost from './components/ToastHost.vue'
import SiteReadinessDialog from './components/SiteReadinessDialog.vue'
import PullProgressPanel from './components/PullProgressPanel.vue'
import AppearanceMenu from './components/AppearanceMenu.vue'
import CommandPalette from './components/CommandPalette.vue'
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

// Sidebar "Run PHP" opens the last PHP version run here while it runs, else the first running one.
const PHP_RUN_LAST_KEY = 'php-run-last'
const lastPhpRun = ref('')
try {
  lastPhpRun.value = localStorage.getItem(PHP_RUN_LAST_KEY) || ''
} catch (_) {}
watch(
  () => (route.name === 'php-version-run' ? String(route.params.service || '') : ''),
  (service) => {
    if (!service) return
    lastPhpRun.value = service
    try {
      localStorage.setItem(PHP_RUN_LAST_KEY, service)
    } catch (_) {}
  },
  { immediate: true },
)
const phpRunService = computed(() => {
  const ids = Object.keys(data.php_controllers?.targets || {})
  const isRunning = (id) => data.php_controllers.statuses?.[id]?.state === 'running'
  const last = ids.includes(lastPhpRun.value) ? lastPhpRun.value : ''
  if (last && isRunning(last)) return last
  return ids.find(isRunning) || last || ids[0] || ''
})

const navItems = computed(() => [
  {
    label: t('nav.home'),
    group: 'sites',
    icon: 'pi-home',
    route: '/',
    tour: 'nav-home',
    active: route.name === 'home',
  },
  {
    label: t('nav.projects'),
    group: 'sites',
    icon: 'pi-folder',
    route: '/projects',
    tour: 'nav-projects',
    active: route.name === 'projects' || route.name === 'project-wizard',
  },
  {
    label: t('nav.domains'),
    group: 'sites',
    icon: 'pi-globe',
    route: '/domains',
    tour: 'nav-domains',
    active: route.name === 'domains',
  },
  {
    label: t('nav.workspaces'),
    group: 'sites',
    icon: 'pi-th-large',
    route: '/workspaces',
    tour: 'nav-workspaces',
    active: route.name === 'workspaces',
  },
  {
    label: t('nav.web_server'),
    group: 'infra',
    icon: 'pi-server',
    route: '/nginx',
    tour: 'nav-nginx',
    active: ['nginx', 'apache', 'web-access'].includes(route.name),
  },
  {
    label: t('nav.php_controller'),
    group: 'infra',
    icon: 'pi-sliders-h',
    route: '/php-controller',
    tour: 'nav-php-controller',
    active: route.name === 'php-controller',
  },
  {
    label: t('nav.cron'),
    group: 'infra',
    icon: 'pi-clock',
    route: '/cron',
    tour: 'nav-cron',
    active: route.name === 'cron',
  },
  {
    label: t('nav.services'),
    group: 'infra',
    icon: 'pi-database',
    route: '/services',
    tour: 'nav-services',
    active:
      route.name === 'services' ||
      route.name === 'service-logs' ||
      route.name === 'compose-yaml' ||
      route.name === 'compose-file-logs',
  },
  {
    label: t('nav.labs'),
    group: 'infra',
    icon: 'pi-sitemap',
    route: '/labs',
    active: route.name === 'labs' || route.name === 'lab-detail',
  },
  {
    label: t('nav.logs'),
    group: 'sites',
    icon: 'pi-align-left',
    route: '/logs',
    tour: 'nav-logs',
    active: route.name === 'logs',
  },
  ...(phpRunService.value
    ? [
        {
          label: t('php_controller.run_page_title'),
          group: 'sites',
          icon: 'pi-play',
          route: `/php-versions/${phpRunService.value}/run`,
          tour: 'nav-php-run',
          active: route.name === 'php-version-run',
        },
      ]
    : []),
  {
    label: t('nav.data_tools'),
    group: 'sites',
    icon: 'pi-objects-column',
    route: '/tools',
    tour: 'nav-data-tools',
    active: route.name === 'data-tool',
  },
  {
    label: t('nav.dashboard'),
    group: 'monitor',
    icon: 'pi-chart-line',
    route: '/dashboard',
    tour: 'nav-dashboard',
    active: route.name === 'dashboard',
  },
  {
    label: t('nav.activity'),
    group: 'monitor',
    icon: 'pi-history',
    route: '/activity',
    tour: 'nav-activity',
    active: route.name === 'activity',
  },
  {
    label: t('nav.config_history'),
    group: 'monitor',
    icon: 'pi-undo',
    route: '/config-history',
    tour: 'nav-config-history',
    active: route.name === 'config-history',
  },
  {
    label: t('nav.doctor'),
    group: 'monitor',
    icon: 'pi-shield',
    route: '/doctor',
    tour: 'nav-doctor',
    active: route.name === 'doctor',
  },
  {
    label: t('nav.mail'),
    group: 'monitor',
    icon: 'pi-envelope',
    route: '/mail',
    tour: 'nav-mail',
    active: route.name === 'mail',
  },
  {
    label: t('nav.php_versions'),
    group: 'infra',
    icon: 'pi-code',
    route: '/php-versions',
    tour: 'nav-php',
    active:
      route.name === 'php-versions' ||
      route.name === 'php-version-detail' ||
      route.name === 'php-version-catalog' ||
      route.name === 'php-version-supervisor' ||
      route.name === 'php-version-logs' ||
      route.name === 'php-compose-yaml' ||
      route.name === 'php-composer',
  },
])

// Sidebar sections; items keep their navItems order inside each.
const navGroups = computed(() =>
  ['sites', 'infra', 'monitor'].map((id) => ({
    id,
    label: t(`nav.group_${id}`),
    items: navItems.value.filter((item) => item.group === id),
  })),
)

// Phone layout: the sidebar is a drawer; any navigation closes it.
const menuOpen = ref(false)
watch(() => route.fullPath, () => {
  menuOpen.value = false
})

const paletteOpen = ref(false)
const paletteKey = /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘K' : 'Ctrl+K'

// Cmd/Ctrl+K opens quick search, except inside the terminal (Ctrl+K kills the line) and Monaco (chord prefix).
function onPaletteShortcut(event) {
  if (!showChrome.value || !(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'k') return
  if (event.target instanceof Element && event.target.closest('.xterm, .monaco-editor')) return
  event.preventDefault()
  paletteOpen.value = !paletteOpen.value
}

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
  document.addEventListener('keydown', onPaletteShortcut)
  syncStatusTransport()
})

onUnmounted(() => {
  matchMedia('(prefers-color-scheme: dark)').removeEventListener('change', onSystemThemeChange)
  document.removeEventListener('visibilitychange', onVisibilityRefresh)
  document.removeEventListener('keydown', onPaletteShortcut)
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
  <main class="shell" :class="{ 'has-sidebar': showChrome }">
    <header v-if="showChrome" class="app-topbar">
      <Button
        type="button"
        icon="pi pi-bars"
        text
        severity="secondary"
        :aria-label="t('nav.menu')"
        :aria-expanded="menuOpen ? 'true' : 'false'"
        aria-controls="app-sidebar"
        @click="menuOpen = !menuOpen"
      />
      <span class="app-topbar-title">{{ t('header.title') }}</span>
      <Button
        type="button"
        icon="pi pi-search"
        text
        severity="secondary"
        class="app-topbar-search"
        :aria-label="t('palette.title')"
        @click="paletteOpen = true"
      />
    </header>
    <div v-if="showChrome && menuOpen" class="app-sidebar-backdrop" aria-hidden="true" @click="menuOpen = false" />

    <aside v-if="showChrome" id="app-sidebar" class="app-sidebar" :class="{ 'is-open': menuOpen }" data-tour="app-header">
      <div class="app-brand">
        <img :src="brandIcon" alt="" width="32" height="32" />
        <div>
          <span class="app-brand-title">{{ t('header.title') }}</span>
          <span class="app-brand-sub">{{ accessBadge }}</span>
        </div>
      </div>

      <button type="button" class="app-search-trigger" @click="paletteOpen = true">
        <i class="pi pi-search" aria-hidden="true" />
        <span>{{ t('palette.button') }}</span>
        <kbd>{{ paletteKey }}</kbd>
      </button>

      <nav class="app-nav" aria-label="Main" data-tour="app-nav">
        <div v-for="group in navGroups" :key="group.id" class="app-nav-group">
          <span :id="`nav-group-${group.id}`" class="app-nav-group-label">{{ group.label }}</span>
          <ul class="app-nav-list" :aria-labelledby="`nav-group-${group.id}`">
            <li v-for="item in group.items" :key="item.route">
              <RouterLink
                :to="item.route"
                class="app-nav-link"
                :class="{ 'is-active': item.active }"
                :data-tour="item.tour"
                :aria-current="item.active ? 'page' : undefined"
              >
                <i :class="['pi', item.icon]" aria-hidden="true" />
                {{ item.label }}
              </RouterLink>
            </li>
          </ul>
        </div>
      </nav>

      <div class="app-sidebar-foot">
        <Button
          type="button"
          data-tour="tour-replay"
          icon="pi pi-question-circle"
          :label="t('tour.button')"
          severity="secondary"
          text
          size="small"
          class="app-sidebar-tour"
          @click="startCurrentTour({ force: true })"
        />
        <div class="app-sidebar-prefs">
          <SelectButton
            :model-value="locale"
            :options="localeOptions"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            :aria-label="t('language.label')"
            size="small"
            @update:model-value="setLocale"
          />
          <AppearanceMenu />
        </div>
      </div>
    </aside>

    <div class="app-content">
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
    </div>
    <ToastHost />
    <SiteReadinessDialog />
    <ConfirmDialog class="manager-confirm-dialog" />
    <PullProgressPanel />
    <CommandPalette v-if="showChrome" v-model:visible="paletteOpen" :pages="navItems" />
  </main>
</template>
