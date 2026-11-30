<script setup>
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import { apiGet } from '../api'
import { useManager } from '../composables/useManager'

// Follows a just-saved site (readinessKey) until every step is ok; stops polling after POLL_LIMIT_MS.
const POLL_MS = 1500
const POLL_LIMIT_MS = 90000

const { t } = useI18n()
const router = useRouter()
const { data, readinessKey, phpAction, phpServiceState, isPending, writeDomainHostsAdmin, translateApiError } = useManager()

const steps = ref([])
const error = ref('')
const timedOut = ref(false)
let timer = null
let startedAt = 0

const server = computed(() => data.servers?.[readinessKey.value] || null)
const ready = computed(() => steps.value.length > 0 && steps.value.every((step) => ['ok', 'warn', 'skip'].includes(step.state)))
const phpService = computed(() => {
  const container = server.value?.CONTAINER_PHP_VERSION
  return Object.entries(data.php_controllers?.targets || {}).find(([, target]) => target?.container === container)?.[0] || ''
})

const ICONS = { ok: 'pi-check-circle', warn: 'pi-exclamation-triangle', wait: 'pi-spin pi-spinner', error: 'pi-exclamation-circle', skip: 'pi-minus-circle' }

function stop() {
  if (timer) clearTimeout(timer)
  timer = null
}

async function poll() {
  stop()
  const key = readinessKey.value
  if (!key) return
  try {
    const result = await apiGet(`/api/servers/${encodeURIComponent(key)}/readiness`)
    if (key !== readinessKey.value) return
    steps.value = result.steps || []
    error.value = ''
  } catch (err) {
    error.value = translateApiError(err)
  }
  if (ready.value) return
  if (Date.now() - startedAt > POLL_LIMIT_MS) {
    timedOut.value = true
    return
  }
  timer = setTimeout(poll, POLL_MS)
}

function restart() {
  startedAt = Date.now()
  timedOut.value = false
  poll()
}

function close() {
  stop()
  readinessKey.value = ''
  steps.value = []
}

async function startPhp() {
  const service = phpService.value
  if (!service) return router.push({ name: 'services' })
  await phpAction(service, phpServiceState(service) === 'stopped' ? 'start' : 'create')
  restart()
}

async function writeHosts() {
  await writeDomainHostsAdmin(server.value?.DOMAIN_NAME)
  restart()
}

function openWebServer() {
  const apache = server.value?.WEB_SERVER === 'apache'
  close()
  router.push({ name: apache ? 'apache' : 'nginx' })
}

watch(readinessKey, (key) => {
  steps.value = []
  if (key) restart()
  else stop()
})

onUnmounted(stop)
</script>

<template>
  <Dialog
    :visible="!!readinessKey"
    modal
    :header="t('readiness.title', { domain: server?.DOMAIN_NAME || '' })"
    :style="{ width: 'min(520px, 100%)' }"
    dismissable-mask
    @update:visible="(v) => { if (!v) close() }"
  >
    <p class="create-hint">{{ ready ? t('readiness.ready') : t('readiness.hint') }}</p>
    <p v-if="error" class="p-error">{{ error }}</p>
    <ul class="readiness-steps">
      <li v-for="step in steps" :key="step.id" :class="`is-${step.state}`">
        <i :class="['pi', ICONS[step.state] || 'pi-circle']" aria-hidden="true" />
        <div>
          <strong>{{ t(`readiness.step_${step.id}`) }}</strong>
          <span>{{ t(step.message_key, step.parameters || {}) }}</span>
        </div>
        <Button
          v-if="step.id === 'php' && step.state === 'error'"
          size="small"
          :label="t('readiness.start_php')"
          :loading="isPending('php', { service: phpService })"
          @click="startPhp"
        />
        <Button
          v-else-if="step.id === 'dns' && step.state === 'error'"
          size="small"
          :label="t('readiness.write_hosts')"
          :loading="isPending('hosts-admin')"
          @click="writeHosts"
        />
        <Button
          v-else-if="step.id === 'web' && step.state === 'error'"
          size="small"
          severity="secondary"
          :label="t('readiness.open_web_server')"
          @click="openWebServer"
        />
      </li>
    </ul>
    <p v-if="timedOut && !ready" class="create-hint">{{ t('readiness.timed_out') }}</p>
    <template #footer>
      <Button v-if="timedOut && !ready" type="button" severity="secondary" outlined :label="t('readiness.retry')" @click="restart" />
      <Button type="button" :label="t('readiness.close')" @click="close" />
    </template>
  </Dialog>
</template>
