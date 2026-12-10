<script setup>
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import MetricChart from '../components/MetricChart.vue'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const { t } = useI18n()
const { showToast, translateApiError } = useManager()
const POLL_MS = 15000

const payload = ref(null)
const loading = ref(true)
let timer = 0

async function load() {
  try {
    payload.value = await apiGet('/api/health/history')
  } catch {
    // Keep the last charts; the next poll retries.
  } finally {
    loading.value = false
  }
}

function start() {
  if (timer) return
  load()
  timer = setInterval(() => document.visibilityState === 'visible' && load(), POLL_MS)
}

function stop() {
  clearInterval(timer)
  timer = 0
}

// Docker disk usage is loaded once per visit: /system/df walks every layer.
const disk = ref(null)
const pruning = ref('')

async function loadDisk() {
  try {
    disk.value = await apiGet('/api/docker/disk-usage')
  } catch {
    disk.value = null
  }
}

async function prune(target) {
  const message = target === 'images' ? t('docker_disk.prune_images_confirm') : t('docker_disk.prune_cache_confirm')
  if (!(await confirmDialog(message, { acceptLabel: t('docker_disk.prune'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
  pruning.value = target
  try {
    const { reclaimed } = await apiSend('POST', `/api/docker/prune/${target}`, {}, { timeout: 310000 })
    showToast('success', t('docker_disk.reclaimed', { size: formatBytes(reclaimed) }))
    await loadDisk()
  } catch (err) {
    showToast('failure', translateApiError(err))
  } finally {
    pruning.value = ''
  }
}

onMounted(start)
onMounted(loadDisk)
onActivated(loadDisk)
onActivated(start)
onDeactivated(stop)
onBeforeUnmount(stop)

function formatBytes(bytes) {
  if (bytes >= 1024 ** 3) return `${(bytes / 1024 ** 3).toFixed(1)} GB`
  return `${Math.round(bytes / 1024 ** 2)} MB`
}
const formatCpu = (value) => `${Math.round(value * 10) / 10}%`

// A container with no point in the last 2 steps is no longer running (its hour of history stays visible).
const rows = computed(() => {
  const data = payload.value
  if (!data) return []
  return Object.entries(data.history || {}).map(([name, points]) => ({
    name,
    cpu: points.map((p) => [p[0], p[1]]),
    mem: points.map((p) => [p[0], p[2]]),
    running: points.length > 0 && data.now - points[points.length - 1][0] <= data.step * 2 + 5,
  }))
})
</script>

<template>
  <section class="panel dashboard-page">
    <div class="panel-heading">
      <div>
        <h2>{{ t('dashboard.title') }}</h2>
        <p>{{ t('dashboard.subtitle') }}</p>
      </div>
    </div>
    <div class="panel-body">
      <div v-if="disk" class="dashboard-disk">
        <article class="dashboard-card">
          <header><strong>{{ t('docker_disk.images') }}</strong><span>{{ disk.images.count }}</span></header>
          <p class="dashboard-disk-size">{{ formatBytes(disk.images.size) }}</p>
          <small>{{ t('docker_disk.dangling', { n: disk.images.dangling_count, size: formatBytes(disk.images.dangling_size) }) }}</small>
          <Button
            type="button"
            :label="t('docker_disk.prune_images')"
            size="small"
            outlined
            :loading="pruning === 'images'"
            :disabled="!!pruning || !disk.images.dangling_count"
            @click="prune('images')"
          />
        </article>
        <article class="dashboard-card">
          <header><strong>{{ t('docker_disk.build_cache') }}</strong></header>
          <p class="dashboard-disk-size">{{ formatBytes(disk.build_cache.size) }}</p>
          <small>{{ t('docker_disk.reclaimable', { size: formatBytes(disk.build_cache.reclaimable) }) }}</small>
          <Button
            type="button"
            :label="t('docker_disk.prune_cache')"
            size="small"
            outlined
            :loading="pruning === 'build-cache'"
            :disabled="!!pruning || !disk.build_cache.reclaimable"
            @click="prune('build-cache')"
          />
        </article>
        <article class="dashboard-card">
          <header><strong>{{ t('docker_disk.containers') }}</strong><span>{{ disk.containers.count }}</span></header>
          <p class="dashboard-disk-size">{{ formatBytes(disk.containers.size) }}</p>
        </article>
        <article class="dashboard-card">
          <header><strong>{{ t('docker_disk.volumes') }}</strong><span>{{ disk.volumes.count }}</span></header>
          <p class="dashboard-disk-size">{{ formatBytes(disk.volumes.size) }}</p>
          <small>{{ t('docker_disk.volumes_kept') }}</small>
        </article>
      </div>
      <p v-if="loading">{{ t('loading') }}</p>
      <p v-else-if="!rows.length" class="empty">{{ t('dashboard.empty') }}</p>
      <div v-else class="dashboard-grid">
        <article v-for="row in rows" :key="row.name" class="dashboard-card" :class="{ 'is-stopped': !row.running }">
          <header>
            <code>{{ row.name }}</code>
            <span v-if="!row.running" class="state-word is-stopped"><span class="state-dot" aria-hidden="true" />{{ t('dashboard.stopped') }}</span>
          </header>
          <MetricChart
            :points="row.cpu"
            :end="payload.now"
            :window="payload.window"
            :step="payload.step"
            :floor="5"
            :format="formatCpu"
            label="CPU"
          />
          <MetricChart
            :points="row.mem"
            :end="payload.now"
            :window="payload.window"
            :step="payload.step"
            :floor="64 * 1024 ** 2"
            :format="formatBytes"
            label="RAM"
          />
        </article>
      </div>
    </div>
  </section>
</template>
