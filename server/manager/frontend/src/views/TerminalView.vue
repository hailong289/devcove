<script setup>
import { computed, onBeforeUnmount, onDeactivated, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Select from 'primevue/select'
import DockerTerminalPanel from '../components/DockerTerminalPanel.vue'
import { useManager } from '../composables/useManager'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { data, loading, loadBootstrap, bootstrapped, showToast, serverEntries } = useManager()

const serverKey = computed(() => String(route.params.serverKey || ''))
// ?run= is consumed once so a reload or a later visit does not run it again.
// A kept-alive panel is already mounted, so it gets the command directly.
const initialCommand = ref('')
const panelRef = ref(null)
watch(
  () => route.query.run,
  (run) => {
    if (!run) return
    if (panelRef.value) panelRef.value.runCommand(String(run))
    else initialCommand.value = String(run)
    router.replace({ query: {} })
  },
  { immediate: true },
)
const expanded = ref(false)

function toggleExpanded() {
  expanded.value = !expanded.value
}

watch(expanded, (value) => {
  document.body.style.overflow = value ? 'hidden' : ''
})

onDeactivated(() => {
  expanded.value = false
})

onBeforeUnmount(() => {
  document.body.style.overflow = ''
})

const serverEntry = computed(() => {
  const key = serverKey.value
  if (!key) return null
  const servers = data.servers || {}
  const server = servers[key]
  if (!server || typeof server !== 'object') return null
  return { key, server }
})

const siteOptions = computed(() =>
  serverEntries.value.map(({ key, server }) => ({
    value: key,
    label: [server.DOMAIN_NAME || server.APP_NAME || key, server.CONTAINER_PHP_VERSION].filter(Boolean).join(' · '),
  })),
)

function switchSite(key) {
  if (key && key !== serverKey.value) router.replace({ name: 'terminal', params: { serverKey: key } })
}

const connection = ref('connecting')
const CONNECTION_CLASS = { ready: 'is-running', connecting: 'is-busy', disconnected: 'is-stopped' }
const CONNECTION_LABEL = { ready: 'terminal.ready', connecting: 'terminal.connecting', disconnected: 'terminal.disconnected' }

function goHome() {
  router.push({ name: 'home' })
}

watch(
  [serverKey, () => bootstrapped.value, () => loading.value, () => data.servers],
  async () => {
    if (!bootstrapped.value) {
      await loadBootstrap()
      return
    }
    if (loading.value) return
    if (!serverKey.value || !/^SERVER_NAME\d+$/.test(serverKey.value)) {
      showToast('failure', t('terminal.server_not_found'))
      goHome()
      return
    }
    if (!serverEntry.value) {
      showToast('failure', t('terminal.server_not_found'))
      goHome()
    }
  },
  { immediate: true },
)
</script>

<template>
  <section
    class="panel terminal-page"
    :class="{ 'is-expanded': expanded }"
    data-tour="terminal-panel"
  >
    <div v-show="!expanded" class="panel-heading nginx-heading">
      <div class="php-detail-heading terminal-heading">
        <Button
          type="button"
          class="icon-back"
          icon="pi pi-arrow-left"
          severity="secondary"
          text
          rounded
          :aria-label="t('terminal.back')"
          :title="t('terminal.back')"
          @click="goHome"
        />
        <h2>{{ t('terminal.page_title') }}</h2>
        <Select
          :model-value="serverKey"
          :options="siteOptions"
          option-label="label"
          option-value="value"
          size="small"
          class="terminal-site-select"
          :aria-label="t('terminal.site')"
          @update:model-value="switchSite"
        />
        <span class="state-word" :class="CONNECTION_CLASS[connection] || 'is-error'" role="status">
          <span class="state-dot" aria-hidden="true" />{{ t(CONNECTION_LABEL[connection] || 'terminal.unavailable') }}
        </span>
      </div>
      <div class="panel-heading-actions">
        <Button
          type="button"
          :icon="expanded ? 'pi pi-window-minimize' : 'pi pi-window-maximize'"
          severity="secondary"
          text
          rounded
          :aria-label="expanded ? t('terminal.collapse') : t('terminal.expand')"
          :title="expanded ? t('terminal.collapse') : t('terminal.expand')"
          @click="toggleExpanded"
        />
      </div>
    </div>

    <div class="panel-body terminal-page-body">
      <DockerTerminalPanel
        v-if="serverEntry"
        ref="panelRef"
        :key="serverKey"
        :server-key="serverKey"
        :initial-command="initialCommand"
        page
        @close="goHome"
        @status="connection = $event"
      />
    </div>
    <Button
      v-if="expanded"
      type="button"
      class="terminal-collapse"
      icon="pi pi-window-minimize"
      severity="secondary"
      text
      rounded
      :aria-label="t('terminal.collapse')"
      :title="t('terminal.collapse')"
      @click="toggleExpanded"
    />
  </section>
</template>
