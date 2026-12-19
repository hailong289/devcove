<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Dialog from 'primevue/dialog'
import { useManager } from '../composables/useManager'
import { filterPalette } from '../lib/paletteSearch'
import { DATA_TOOLS } from '../lib/dataTools'

const props = defineProps({
  // Sidebar entries from App.vue ({ label, icon, route }).
  pages: { type: Array, default: () => [] },
})
const visible = defineModel('visible', { type: Boolean, default: false })

const { t } = useI18n()
const router = useRouter()
const { data, siteUrl } = useManager()

const query = ref('')
const active = ref(0)
const input = ref(null)
const list = ref(null)

const entries = computed(() => {
  const out = props.pages.map((page) => ({
    id: `page:${page.route}`,
    label: page.label,
    hint: t('palette.kind_page'),
    icon: page.icon,
    to: page.route,
  }))
  out.push({
    id: 'page:/wizard',
    label: t('wizard.title'),
    hint: t('palette.kind_page'),
    icon: 'pi-sparkles',
    to: '/wizard',
  })
  for (const [key, server] of Object.entries(data.servers || {})) {
    const domain = server.DOMAIN_NAME || ''
    const name = domain || server.APP_NAME || key
    const app = domain && server.APP_NAME ? ` · ${server.APP_NAME}` : ''
    const params = { serverKey: key }
    if (domain) {
      const href = siteUrl(domain, server.ssl_enabled === true || server.SSL_ENABLED === true, server)
      out.push({ id: `open:${key}`, label: name, hint: `${t('palette.open_site')}${app}`, icon: 'pi-external-link', href })
    }
    out.push({ id: `log:${key}`, label: name, hint: `${t('nav.logs')}${app}`, icon: 'pi-align-left', to: { name: 'logs', params } })
    out.push({ id: `term:${key}`, label: name, hint: `${t('palette.terminal')}${app}`, icon: 'pi-desktop', to: { name: 'terminal', params } })
    if (server.has_env) {
      out.push({ id: `env:${key}`, label: name, hint: `${t('palette.site_env')}${app}`, icon: 'pi-file-edit', to: { name: 'site-env', params } })
    }
  }
  for (const [service, target] of Object.entries(data.php_controllers?.targets || {})) {
    out.push({
      id: `php:${service}`,
      label: target.label || service,
      hint: t('nav.php_versions'),
      icon: 'pi-code',
      to: { name: 'php-version-detail', params: { service } },
    })
    out.push({
      id: `php-run:${service}`,
      label: target.label || service,
      hint: t('php_controller.run_page_title'),
      icon: 'pi-play',
      to: { name: 'php-version-run', params: { service } },
    })
  }
  for (const tool of DATA_TOOLS) {
    out.push({
      id: `tool:${tool.id}`,
      label: t(`data_tools.tool.${tool.id}`),
      hint: t('nav.data_tools'),
      icon: tool.icon,
      to: { name: 'data-tool', params: { tool: tool.id } },
    })
  }
  for (const [service, target] of Object.entries(data.infra_services?.targets || {})) {
    out.push({ id: `infra:${service}`, label: target.label || service, hint: t('nav.services'), icon: 'pi-database', to: '/services' })
  }
  return out
})

const results = computed(() => filterPalette(entries.value, query.value))

watch(query, () => {
  active.value = 0
})

watch(visible, async (open) => {
  if (!open) return
  query.value = ''
  active.value = 0
  await nextTick()
  input.value?.focus()
})

function move(step) {
  const count = results.value.length
  if (!count) return
  active.value = (active.value + step + count) % count
  nextTick(() => list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' }))
}

function choose(item) {
  if (!item) return
  visible.value = false
  if (item.href) window.open(item.href, '_blank', 'noopener')
  else router.push(item.to)
}
</script>

<template>
  <Dialog
    v-model:visible="visible"
    modal
    dismissable-mask
    :show-header="false"
    position="top"
    class="command-palette"
    :style="{ width: 'min(560px, calc(100vw - 32px))' }"
    :pt="{ content: { style: 'padding: 0' } }"
  >
    <div class="command-palette-search">
      <i class="pi pi-search" aria-hidden="true" />
      <input
        ref="input"
        v-model="query"
        type="text"
        class="command-palette-input"
        :placeholder="t('palette.placeholder')"
        :aria-label="t('palette.title')"
        role="combobox"
        aria-expanded="true"
        aria-controls="command-palette-list"
        :aria-activedescendant="results[active] ? `command-palette-${active}` : undefined"
        autocomplete="off"
        spellcheck="false"
        @keydown.down.prevent="move(1)"
        @keydown.up.prevent="move(-1)"
        @keydown.enter.prevent="choose(results[active])"
      />
    </div>
    <ul v-if="results.length" id="command-palette-list" ref="list" class="command-palette-list" role="listbox">
      <li
        v-for="(item, index) in results"
        :id="`command-palette-${index}`"
        :key="item.id"
        role="option"
        :aria-selected="index === active ? 'true' : 'false'"
        class="command-palette-item"
        :class="{ 'is-active': index === active }"
        @mousemove="active = index"
        @click="choose(item)"
      >
        <i :class="['pi', item.icon]" aria-hidden="true" />
        <span class="command-palette-label">{{ item.label }}</span>
        <span class="command-palette-hint">{{ item.hint }}</span>
      </li>
    </ul>
    <p v-else class="command-palette-empty">{{ t('palette.empty') }}</p>
  </Dialog>
</template>

<style scoped>
.command-palette-search {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 16px;
  border-bottom: 1px solid var(--line);
  color: var(--muted);
}

.command-palette-input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--text);
  font: inherit;
  font-size: 15px;
}

.command-palette-list {
  max-height: min(420px, 60vh);
  overflow-y: auto;
  margin: 0;
  padding: 6px;
  list-style: none;
}

.command-palette-item {
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 38px;
  padding: 0 10px;
  border-radius: 8px;
  color: var(--text);
  cursor: pointer;
}

.command-palette-item.is-active {
  background: var(--button-bg);
}

.command-palette-item .pi {
  color: var(--muted);
}

.command-palette-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.command-palette-hint {
  margin-left: auto;
  padding-left: 12px;
  color: var(--muted);
  font-size: 13px;
  white-space: nowrap;
}

.command-palette-empty {
  margin: 0;
  padding: 20px 16px;
  color: var(--muted);
}
</style>
