<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import SelectButton from 'primevue/selectbutton'
import { useRouter } from 'vue-router'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { cardState, labFamily, nodeLabel, replicaKeys } from '../lib/labs'

const { t } = useI18n()
const router = useRouter()
const { showToast, translateApiError } = useManager()

const ICONS = { 'mysql-replication': 'pi-database', 'postgres-replication': 'pi-server', 'mongo-sharding': 'pi-th-large' }
const SOON = ['sentinel', 'cdc', 'citus']

const labs = ref([])
/** lab id → { replicas, version } picked before building */
const choice = ref({})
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
    await apiSend('POST', `/api/labs/${lab.id}/build`, lab.options ? { options: { replicas: replicas(lab), version: version(lab) } } : {})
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

/** Card accent: running/stopped labs show progress, others their build state. */
function accent(lab) {
  if (lab.status === 'not_built') return 'idle'
  if (lab.status === 'building') return 'busy'
  if (lab.status === 'error') return 'error'
  return 'live'
}

function topRow(lab) {
  return lab.nodes.filter((n) => n.role === 'primary' || n.role === 'router')
}

/** Before building, a replication lab previews the picked count; afterwards it shows what was built. */
function picked(lab, option) {
  return (lab.status === 'not_built' && choice.value[lab.id]?.[option]) || lab.options[option].value
}

function replicas(lab) {
  return picked(lab, 'replicas')
}

function version(lab) {
  return picked(lab, 'version')
}

function pick(lab, option, value) {
  choice.value[lab.id] = { ...choice.value[lab.id], [option]: value }
}

function replicaRange(lab) {
  const { min, max } = lab.options.replicas
  return Array.from({ length: max - min + 1 }, (_, i) => min + i)
}

function bottomRow(lab) {
  if (lab.options) return replicaKeys(replicas(lab)).map((key) => ({ key }))
  return lab.nodes.filter((n) => n.role !== 'primary' && n.role !== 'router')
}

function containers(lab) {
  return lab.options ? replicas(lab) + 1 : lab.containers
}

function ramGb(lab) {
  const mb = lab.ram_mb + (lab.options ? (replicas(lab) - lab.options.replicas.value) * lab.ram_node_mb : 0)
  return (Math.ceil(mb / 100) / 10).toFixed(1)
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
          <p class="muted">{{ t('labs.subtitle') }}</p>
        </div>
      </div>
    </div>

    <div class="panel-body">
      <p v-if="loading" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('action.working') }}</p>
      <template v-else>
        <div class="labs-grid">
          <article
            v-for="lab in labs"
            :key="lab.id"
            class="lab-card"
            :class="[`is-${accent(lab)}`, `is-${labFamily(lab.id)}`, { 'is-active': active === lab.id }]"
          >
            <header class="lab-card-head">
              <span class="lab-card-icon" aria-hidden="true"><i :class="['pi', ICONS[lab.id]]" /></span>
              <div class="lab-card-title">
                <h3>{{ t(`labs.${labFamily(lab.id)}.title`) }}</h3>
                <div class="lab-meta">
                  <span class="lab-tag" :class="`lab-tag--${lab.difficulty}`">{{ t(`labs.difficulty.${lab.difficulty}`) }}</span>
                  <span v-if="lab.options"><i class="pi pi-tag" /> v{{ version(lab) }}</span>
                  <span><i class="pi pi-box" /> {{ t('labs.containers', { n: containers(lab) }) }}</span>
                  <span><i class="pi pi-microchip" /> {{ t('labs.ram', { gb: ramGb(lab) }) }}</span>
                </div>
              </div>
            </header>

            <p class="lab-desc">{{ t(`labs.${labFamily(lab.id)}.summary`) }}</p>

            <div class="lab-topo" aria-hidden="true">
              <div class="lab-topo-row">
                <span v-for="n in topRow(lab)" :key="n.key" class="lab-node is-top">{{ nodeLabel(n.key) }}</span>
              </div>
              <i class="pi pi-arrow-down lab-topo-arrow" />
              <div class="lab-topo-row">
                <span v-for="n in bottomRow(lab)" :key="n.key" class="lab-node">{{ nodeLabel(n.key) }}</span>
              </div>
            </div>

            <footer class="lab-card-foot">
              <template v-if="cardState(lab, active) === 'build'">
                <template v-if="lab.options">
                  <div class="lab-option">
                    <span>{{ t('labs.version') }}</span>
                    <SelectButton
                      :model-value="version(lab)"
                      :options="lab.options.version.choices"
                      :allow-empty="false"
                      size="small"
                      :aria-label="t('labs.version')"
                      @update:model-value="(v) => pick(lab, 'version', v)"
                    />
                  </div>
                  <div class="lab-option">
                    <span>{{ t('labs.replicas') }}</span>
                    <SelectButton
                      :model-value="replicas(lab)"
                      :options="replicaRange(lab)"
                      :allow-empty="false"
                      size="small"
                      :aria-label="t('labs.replicas')"
                      @update:model-value="(n) => pick(lab, 'replicas', n)"
                    />
                  </div>
                </template>
                <Button :label="t('labs.build')" icon="pi pi-play" :loading="working === lab.id" @click="build(lab)" />
              </template>
              <template v-else-if="cardState(lab, active) === 'blocked'">
                <Button :label="t('labs.build')" icon="pi pi-play" disabled />
                <small class="muted">{{ t('labs.blocked_hint') }}</small>
              </template>
              <template v-else-if="cardState(lab, active) === 'building'">
                <span class="lab-status"><i class="pi pi-spin pi-spinner" /> {{ t('labs.building') }}</span>
              </template>
              <template v-else-if="cardState(lab, active) === 'error'">
                <span class="lab-status lab-status--error"><i class="pi pi-exclamation-circle" /> {{ t('labs.build_failed') }}</span>
                <div class="lab-actions">
                  <RouterLink :to="`/services/compose-files/lab-${lab.id}.yml/logs`">{{ t('labs.view_log') }}</RouterLink>
                  <Button :label="t('labs.delete')" severity="danger" text icon="pi pi-trash" :loading="working === lab.id" @click="remove(lab)" />
                </div>
              </template>
              <template v-else>
                <div class="lab-progress-row">
                  <div class="lab-progress" role="progressbar" :aria-valuenow="lab.step" :aria-valuemax="lab.steps.length">
                    <i :style="{ width: `${(Math.min(lab.step, lab.steps.length) / lab.steps.length) * 100}%` }" />
                  </div>
                  <small class="muted">{{ lab.step >= lab.steps.length ? t('labs.free_mode') : t('labs.progress', { step: lab.step + 1, total: lab.steps.length }) }}</small>
                </div>
                <div class="lab-actions">
                  <Button :label="t('labs.continue')" icon="pi pi-arrow-right" icon-pos="right" @click="open(lab)" />
                  <Button :label="t('labs.delete')" severity="danger" text icon="pi pi-trash" :loading="working === lab.id" @click="remove(lab)" />
                </div>
              </template>
            </footer>
          </article>
        </div>

        <h3 class="labs-soon-title">{{ t('labs.coming_soon') }}</h3>
        <div class="labs-soon-grid">
          <article v-for="soon in SOON" :key="soon" class="lab-soon" aria-disabled="true">
            <h4>{{ t(`labs.soon.${soon}.title`) }}</h4>
            <p>{{ t(`labs.soon.${soon}.summary`) }}</p>
          </article>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.labs-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 16px;
}
.lab-card {
  --accent: var(--primary);
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 18px 16px 16px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: var(--panel-strong);
  overflow: hidden;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}
.lab-card.is-postgres {
  --accent: var(--badge-text);
}
.lab-card.is-mongo {
  --accent: var(--success-text);
}
.lab-card::before {
  content: '';
  position: absolute;
  inset: 0 0 auto 0;
  height: 3px;
  background: var(--line);
}
.lab-card.is-live::before {
  background: var(--success-line);
}
.lab-card.is-busy::before {
  background: var(--warning-line);
}
.lab-card.is-error::before {
  background: var(--danger-line);
}
.lab-card:hover,
.lab-card.is-active {
  border-color: color-mix(in srgb, var(--primary) 42%, var(--line));
}
.lab-card:hover {
  box-shadow: 0 6px 18px var(--shadow);
}
.lab-card-head {
  display: flex;
  gap: 12px;
  align-items: flex-start;
}
.lab-card-icon {
  flex: none;
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border-radius: 10px;
  color: var(--accent);
  background: color-mix(in srgb, var(--accent) 14%, transparent);
  border: 1px solid color-mix(in srgb, var(--accent) 30%, transparent);
}
.lab-card-icon .pi {
  font-size: 1.1rem;
}
.lab-card-title {
  min-width: 0;
}
.lab-card-title h3 {
  margin: 0 0 6px;
  font-size: 1rem;
  font-weight: 700;
  line-height: 1.3;
}
.lab-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 12px;
  font-size: 0.78rem;
  color: var(--muted);
}
.lab-meta .pi {
  font-size: 0.75rem;
  margin-right: 2px;
}
.lab-tag {
  padding: 1px 8px;
  border-radius: 999px;
  font-weight: 600;
  background: var(--badge-bg);
  color: var(--badge-text);
  border: 1px solid var(--badge-line);
}
.lab-tag--easy {
  background: var(--success-bg);
  color: var(--success-text);
  border-color: var(--success-line);
}
.lab-tag--medium {
  background: var(--warning-bg);
  color: var(--warning-text);
  border-color: var(--warning-line);
}
.lab-desc {
  margin: 0;
  font-size: 0.88rem;
  line-height: 1.5;
  color: var(--label);
}
.lab-topo {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 14px 10px;
  border-radius: 10px;
  border: 1px dashed var(--line);
  background: var(--panel);
}
.lab-topo-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 6px;
}
.lab-node {
  padding: 3px 10px;
  border-radius: 6px;
  font-size: 0.76rem;
  font-weight: 600;
  border: 1px solid var(--line);
  background: var(--panel-strong);
}
.lab-node.is-top {
  color: var(--accent);
  border-color: color-mix(in srgb, var(--accent) 45%, var(--line));
  background: color-mix(in srgb, var(--accent) 10%, var(--panel-strong));
}
.lab-topo-arrow {
  font-size: 0.75rem;
  color: var(--muted);
}
.lab-option {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  font-size: 0.85rem;
  color: var(--muted);
}
.lab-card-foot {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.lab-progress-row {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.lab-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}
.lab-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.88rem;
}
.lab-status--error {
  color: var(--danger-text);
}
.lab-progress {
  height: 6px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--muted) 16%, transparent);
  overflow: hidden;
}
.lab-progress i {
  display: block;
  height: 100%;
  border-radius: 999px;
  background: var(--success-text);
  transition: width 0.25s ease;
}
.labs-soon-title {
  margin: 28px 0 10px;
  font-size: 0.8rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--muted);
}
.labs-soon-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: 12px;
}
.lab-soon {
  padding: 12px 14px;
  border: 1px dashed var(--line);
  border-radius: 10px;
  color: var(--muted);
}
.lab-soon h4 {
  margin: 0 0 4px;
  font-size: 0.88rem;
  color: var(--label);
}
.lab-soon p {
  margin: 0;
  font-size: 0.8rem;
  line-height: 1.45;
}
.muted {
  color: var(--muted);
}
</style>
