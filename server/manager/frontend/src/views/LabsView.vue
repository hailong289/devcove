<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import { useRouter } from 'vue-router'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { cardState, labFamily } from '../lib/labs'

const { t } = useI18n()
const router = useRouter()
const { showToast, translateApiError } = useManager()

const ICONS = { 'mysql-replication': '🔁', 'postgres-replication': '🐘', 'mongo-sharding': '🧩' }
const SOON = ['sentinel', 'cdc', 'citus']

const labs = ref([])
const active = ref(null)
const loading = ref(true)
const working = ref('')
let timer = null

const anyBuilding = computed(() => labs.value.some((lab) => lab.status === 'building'))

async function load() {
  try {
    const data = await apiGet('/api/labs')
    labs.value = data.labs || []
    active.value = data.active
  } catch (error) {
    showToast('error', translateApiError(error))
  } finally {
    loading.value = false
  }
  schedule()
}

function schedule() {
  clearTimeout(timer)
  if (anyBuilding.value) timer = setTimeout(load, 2000)
}

async function build(lab) {
  working.value = lab.id
  try {
    await apiSend('POST', `/api/labs/${lab.id}/build`)
    await load()
  } catch (error) {
    showToast('error', translateApiError(error))
  } finally {
    working.value = ''
  }
}

async function remove(lab) {
  const ok = await confirmDialog(t('labs.delete_confirm', { name: t(`labs.${labFamily(lab.id)}.title`) }), {
    acceptSeverity: 'danger',
    acceptLabel: t('labs.delete'),
  })
  if (!ok) return
  working.value = lab.id
  try {
    await apiSend('DELETE', `/api/labs/${lab.id}`)
    showToast('success', t('labs.deleted'))
    await load()
  } catch (error) {
    showToast('error', translateApiError(error))
  } finally {
    working.value = ''
  }
}

function open(lab) {
  router.push({ name: 'lab-detail', params: { id: lab.id } })
}

function ramGb(lab) {
  return (Math.ceil(lab.ram_mb / 100) / 10).toFixed(1)
}

onMounted(load)
onUnmounted(() => clearTimeout(timer))
</script>

<template>
  <section class="panel labs-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('nav.labs') }}</h2>
          <p>{{ t('labs.subtitle') }}</p>
        </div>
      </div>
    </div>

    <div class="panel-body">
      <p v-if="loading" class="muted">{{ t('action.working') }}</p>
      <div v-else class="labs-grid">
        <article v-for="lab in labs" :key="lab.id" class="lab-card" :class="{ 'lab-card--active': active === lab.id }">
          <h3>{{ ICONS[lab.id] }} {{ t(`labs.${labFamily(lab.id)}.title`) }}</h3>
          <div class="lab-tags">
            <span class="lab-tag" :class="`lab-tag--${lab.difficulty}`">{{ t(`labs.difficulty.${lab.difficulty}`) }}</span>
            <span class="lab-tag">{{ t('labs.containers', { n: lab.containers }) }}</span>
            <span class="lab-tag">{{ t('labs.ram', { gb: ramGb(lab) }) }}</span>
          </div>
          <pre class="lab-mini">{{ t(`labs.${labFamily(lab.id)}.mini`) }}</pre>
          <p class="lab-desc">{{ t(`labs.${labFamily(lab.id)}.summary`) }}</p>

          <template v-if="cardState(lab, active) === 'build'">
            <Button :label="t('labs.build')" icon="pi pi-play" :loading="working === lab.id" @click="build(lab)" />
          </template>
          <template v-else-if="cardState(lab, active) === 'blocked'">
            <Button :label="t('labs.build')" icon="pi pi-play" disabled />
            <small class="muted">{{ t('labs.blocked_hint') }}</small>
          </template>
          <template v-else-if="cardState(lab, active) === 'building'">
            <p class="lab-status"><i class="pi pi-spin pi-spinner" /> {{ t('labs.building') }}</p>
          </template>
          <template v-else-if="cardState(lab, active) === 'error'">
            <p class="lab-status lab-status--error">{{ t('labs.build_failed') }}</p>
            <div class="lab-actions">
              <RouterLink :to="`/services/compose-files/lab-${lab.id}.yml/logs`">{{ t('labs.view_log') }}</RouterLink>
              <Button :label="t('labs.delete')" severity="danger" text icon="pi pi-trash" :loading="working === lab.id" @click="remove(lab)" />
            </div>
          </template>
          <template v-else>
            <div class="lab-progress" role="progressbar" :aria-valuenow="lab.step" :aria-valuemax="lab.steps.length">
              <i :style="{ width: `${(Math.min(lab.step, lab.steps.length) / lab.steps.length) * 100}%` }" />
            </div>
            <small class="muted">{{ lab.step >= lab.steps.length ? t('labs.free_mode') : t('labs.progress', { step: lab.step + 1, total: lab.steps.length }) }}</small>
            <div class="lab-actions">
              <Button :label="t('labs.continue')" icon="pi pi-arrow-right" @click="open(lab)" />
              <Button :label="t('labs.delete')" severity="danger" text icon="pi pi-trash" :loading="working === lab.id" @click="remove(lab)" />
            </div>
          </template>
        </article>

        <article v-for="soon in SOON" :key="soon" class="lab-card lab-card--soon" aria-disabled="true">
          <h3>{{ t(`labs.soon.${soon}.title`) }}</h3>
          <span class="lab-tag">{{ t('labs.coming_soon') }}</span>
          <p class="lab-desc">{{ t(`labs.soon.${soon}.summary`) }}</p>
        </article>
      </div>
    </div>
  </section>
</template>

<style scoped>
.labs-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 14px;
}
.lab-card {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 14px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: var(--panel);
}
.lab-card--active {
  border-color: var(--primary);
  border-width: 2px;
}
.lab-card--soon {
  opacity: 0.5;
}
.lab-card h3 {
  margin: 0;
  font-size: 1rem;
}
.lab-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.lab-tag {
  align-self: flex-start;
  font-size: 0.75rem;
  padding: 2px 8px;
  border-radius: 10px;
  background: var(--badge-bg);
  border: 1px solid var(--badge-line);
}
.lab-tag--easy {
  background: var(--success-bg);
  color: var(--success-text);
}
.lab-tag--medium {
  background: var(--warning-bg);
  color: var(--warning-text);
}
.lab-mini {
  margin: 0;
  font-size: 0.72rem;
  color: var(--muted);
  white-space: pre;
  overflow-x: auto;
}
.lab-desc {
  margin: 0;
  flex: 1;
}
.lab-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.lab-status--error {
  color: var(--danger-text);
}
.lab-progress {
  height: 6px;
  border-radius: 3px;
  background: var(--line);
}
.lab-progress i {
  display: block;
  height: 100%;
  border-radius: 3px;
  background: var(--primary);
}
.muted {
  color: var(--muted);
}
</style>
