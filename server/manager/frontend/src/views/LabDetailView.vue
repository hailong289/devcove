<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputNumber from 'primevue/inputnumber'
import Message from 'primevue/message'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiSend } from '../api'
import LabDiagram from '../components/LabDiagram.vue'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { appConnection, labFamily, nodeActionEnabled, nodeLabel, parseStepAction, resultMessage } from '../lib/labs'

const NODE_ACTIONS = ['stop_node', 'start_node', 'pause_replication', 'resume_replication']
const COUNT_ACTIONS = ['write_rows', 'insert_users']
const LOG_LIMIT = 50

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showToast, translateApiError } = useManager()

const lab = ref(null)
const pending = ref('')
const working = ref(false)
const lastResult = ref(null)
const log = ref([])
const expanded = ref(new Set())
const freeNode = ref('')
const freeCount = ref(100)
const freeUserId = ref(1)
/** { replicas, version } picked before building */
const choice = ref({})
/** Step actions already run successfully in the current step */
const doneActions = ref(new Set())
const tab = ref(['infra', 'recipe'].includes(route.query.tab) ? route.query.tab : 'guide')
/** GET /labs/:id/infra: containers, image, compose file, server recipe */
const infra = ref(null)
let timer = null
let infraTimer = null

const id = computed(() => String(route.params.id || ''))
const family = computed(() => labFamily(id.value))
const def = computed(() => lab.value?.definition)
const steps = computed(() => def.value?.steps || [])
const step = computed(() => lab.value?.step || 0)
const freeMode = computed(() => steps.value.length > 0 && step.value >= steps.value.length)
const built = computed(() => lab.value && lab.value.status !== 'not_built')
const ready = computed(() => lab.value?.setup_done && ['running', 'partial', 'stopped'].includes(lab.value.status))

const nodes = computed(() => {
  const live = Object.fromEntries((lab.value?.topology?.nodes || []).map((n) => [n.key, n]))
  return (def.value?.nodes || []).map((n) => ({ ...n, state: live[n.key]?.state || 'missing', metrics: live[n.key]?.metrics || {} }))
})
const nodeOptions = computed(() => nodes.value.map((n) => ({ label: nodeLabel(n.key), value: n.key })))
const replicaRange = computed(() => {
  const opt = def.value?.options?.replicas
  return opt ? Array.from({ length: opt.max - opt.min + 1 }, (_, i) => opt.min + i) : []
})
const connectWhere = ref('devcove')
const connection = computed(() => appConnection(def.value, family.value, connectWhere.value))

watch(nodeOptions, (options) => {
  if (!freeNode.value && options.length) freeNode.value = options[0].value
})

async function load() {
  try {
    lab.value = await apiGet(`/api/labs/${id.value}`)
  } catch (error) {
    showToast('error', translateApiError(error))
  }
  clearTimeout(timer)
  timer = setTimeout(load, 2000)
}

async function loadInfra() {
  clearTimeout(infraTimer)
  try {
    infra.value = await apiGet(`/api/labs/${id.value}/infra`)
  } catch (error) {
    showToast('error', translateApiError(error))
  }
  // Memory comes from docker stats, so only the open Infra tab keeps refreshing it.
  if (tab.value === 'infra') infraTimer = setTimeout(loadInfra, 5000)
}

function formatBytes(bytes) {
  if (bytes >= 1024 ** 3) return `${(bytes / 1024 ** 3).toFixed(1)} GB`
  return `${Math.round(bytes / 1024 ** 2)} MB`
}

function nodeState(key) {
  return nodes.value.find((n) => n.key === key)?.state
}

function actionLabel(action, node) {
  return t(`labs.action.${action}`, { node: node ? nodeLabel(node) : '' })
}

function resultText(result) {
  const { key, params } = resultMessage(result)
  for (const k of ['all', 'a']) {
    if (params[k] === 'ok' || params[k] === 'failed') params[k] = t(`labs.outcome.${params[k]}`)
  }
  if (params.node) params.node = nodeLabel(params.node)
  return t(key, params)
}

async function run(action, params = {}) {
  pending.value = action + (params.node || '')
  try {
    const data = await apiSend('POST', `/api/labs/${id.value}/actions/${action}`, { params })
    lastResult.value = data.result
    log.value = [{ at: new Date().toLocaleTimeString(), ok: data.result.ok, text: resultText(data.result) }, ...log.value].slice(0, LOG_LIMIT)
    await load()
  } catch (error) {
    showToast('error', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

/** Index of the action to press next in the current multi-action step, -1 when all are done. */
const nextAction = computed(() =>
  (steps.value[step.value]?.actions || []).findIndex((spec) => {
    const { action, params } = parseStepAction(spec)
    // A stopped node counts as done so a page reload mid-step still points at the right button.
    return !doneActions.value.has(spec) && !(action === 'stop_node' && nodeState(params.node) === 'stopped')
  }),
)

async function runStepAction(spec) {
  const { action, params } = parseStepAction(spec)
  if (action === 'insert_users') params.count = 1000
  if (action === 'find_user') params.userId = freeUserId.value
  await run(action, params)
  if (lastResult.value?.ok) doneActions.value = new Set([...doneActions.value, spec])
}

function runFree(action) {
  const params = {}
  if (NODE_ACTIONS.includes(action)) params.node = freeNode.value
  if (COUNT_ACTIONS.includes(action)) params.count = freeCount.value
  if (action === 'find_user') params.userId = freeUserId.value
  return run(action, params)
}

function stepButtonDisabled(spec) {
  const { action, params } = parseStepAction(spec)
  return Boolean(pending.value) || !ready.value || (params.node && !nodeActionEnabled(action, nodeState(params.node)))
}

function toggle(index) {
  const next = new Set(expanded.value)
  next.has(index) ? next.delete(index) : next.add(index)
  expanded.value = next
}

async function call(method, path, success, body) {
  working.value = true
  try {
    const data = await apiSend(method, path, body)
    if (success) showToast('success', success)
    return data
  } catch (error) {
    showToast('error', translateApiError(error))
    return null
  } finally {
    working.value = false
  }
}

function picked(option) {
  return choice.value[option] ?? def.value.options[option].value
}

async function build() {
  // Only a fresh build picks the count; a rebuild reuses what the lab was built with.
  const body = lab.value.status === 'not_built' && def.value.options ? { options: { replicas: picked('replicas'), version: picked('version') } } : {}
  if (await call('POST', `/api/labs/${id.value}/build`, undefined, body)) await load()
}

async function startCluster() {
  const data = await call('POST', `/api/labs/${id.value}/start`)
  if (data) lab.value = data
}

async function resetGuide() {
  const data = await call('POST', `/api/labs/${id.value}/reset-guide`)
  if (data) {
    lab.value = data
    lastResult.value = null
  }
}

async function remove() {
  const ok = await confirmDialog(t('labs.delete_confirm', { name: t(`labs.${family.value}.title`) }), {
    acceptSeverity: 'danger',
    acceptLabel: t('labs.delete'),
  })
  if (ok && (await call('DELETE', `/api/labs/${id.value}`, t('labs.deleted')))) router.push({ name: 'labs' })
}

async function copy(text) {
  try {
    await navigator.clipboard.writeText(text)
    showToast('success', t('labs.copied'))
  } catch {
    showToast('error', text)
  }
}

watch(step, () => {
  lastResult.value = null
  doneActions.value = new Set()
})
watch(id, () => {
  lab.value = null
  log.value = []
  infra.value = null
  load()
  if (tab.value !== 'guide') loadInfra()
})
watch(tab, (value) => {
  clearTimeout(infraTimer)
  if (value !== 'guide') loadInfra()
})
watch(() => lab.value?.status, () => {
  if (tab.value !== 'guide') loadInfra()
})
onMounted(load)
onUnmounted(() => {
  clearTimeout(timer)
  clearTimeout(infraTimer)
})
</script>

<template>
  <section class="panel lab-detail">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <RouterLink to="/labs" class="lab-back"><i class="pi pi-arrow-left" /> {{ t('labs.back') }}</RouterLink>
          <h2>
            {{ t(`labs.${family}.title`) }}
            <span v-if="built && def?.options" class="lab-version">v{{ def.options.version.value }}</span>
          </h2>
        </div>
        <div class="panel-heading-actions">
          <Button v-if="built" :label="t('labs.delete')" severity="danger" outlined icon="pi pi-trash" :disabled="working" @click="remove" />
        </div>
      </div>
    </div>

    <div v-if="lab" class="panel-body">
      <Message v-if="lab.outdated" severity="warn" :closable="false">{{ t('labs.outdated') }}</Message>

      <div v-if="lab.status === 'not_built'" class="lab-banner">
        <span class="lab-banner-icon"><i class="pi pi-play-circle" /></span>
        <p>{{ t('labs.not_built_hint') }}</p>
        <template v-if="def.options">
          <label class="lab-option">
            {{ t('labs.version') }}
            <SelectButton
              :model-value="picked('version')"
              :options="def.options.version.choices"
              :allow-empty="false"
              size="small"
              @update:model-value="(v) => (choice = { ...choice, version: v })"
            />
          </label>
          <label class="lab-option">
            {{ t('labs.replicas') }}
            <SelectButton
              :model-value="picked('replicas')"
              :options="replicaRange"
              :allow-empty="false"
              size="small"
              @update:model-value="(n) => (choice = { ...choice, replicas: n })"
            />
          </label>
        </template>
        <Button :label="t('labs.build')" icon="pi pi-play" :loading="working" @click="build" />
      </div>
      <Message v-else-if="lab.status === 'building'" severity="info" :closable="false">
        <i class="pi pi-spin pi-spinner" /> {{ t('labs.building') }}
      </Message>
      <Message v-else-if="lab.status === 'error'" severity="error" :closable="false">
        {{ t('labs.build_failed') }}
        <RouterLink :to="`/services/compose-files/lab-${id}.yml/logs`">{{ t('labs.view_log') }}</RouterLink>
      </Message>
      <div v-else-if="lab.status === 'stopped' || (lab.status === 'partial' && !lab.setup_done)" class="lab-banner is-warn">
        <span class="lab-banner-icon"><i class="pi pi-pause-circle" /></span>
        <p>{{ lab.status === 'stopped' ? t('labs.cluster_stopped') : t('labs.cluster_partial') }}</p>
        <Button :label="t('labs.start_cluster')" icon="pi pi-play" :loading="working" @click="startCluster" />
        <Button v-if="lab.status === 'partial'" :label="t('labs.rebuild')" severity="secondary" outlined :disabled="working" @click="build" />
      </div>
      <Message v-else-if="lab.status === 'running' && !lab.setup_done" severity="info" :closable="false">
        <i class="pi pi-spin pi-spinner" /> {{ t('labs.setting_up') }}
      </Message>

      <Tabs v-model:value="tab" class="lab-tabs">
        <TabList>
          <Tab value="guide"><i class="pi pi-list-check" /> {{ t('labs.tab.guide') }}</Tab>
          <Tab value="infra"><i class="pi pi-box" /> {{ t('labs.tab.infra') }}</Tab>
          <Tab value="recipe"><i class="pi pi-server" /> {{ t('labs.tab.recipe') }}</Tab>
        </TabList>
        <TabPanels>
          <TabPanel value="guide">
      <div v-if="built" class="lab-columns">
        <div class="lab-guide">
          <ol v-if="!freeMode" class="lab-steps">
            <li
              v-for="(s, index) in steps"
              :key="s.key"
              :class="['lab-step', { 'is-done': index < step, 'is-current': index === step, 'is-locked': index > step }]"
            >
              <span class="lab-step-mark" aria-hidden="true">
                <i v-if="index < step" class="pi pi-check" />
                <template v-else>{{ index + 1 }}</template>
              </span>
              <div class="lab-step-main">
                <button type="button" class="lab-step-head" :disabled="index > step" @click="toggle(index)">
                  {{ t(`labs.${family}.step.${s.key}.title`) }}
                  <i v-if="index < step" :class="['pi', expanded.has(index) ? 'pi-chevron-up' : 'pi-chevron-down']" />
                </button>
                <div v-if="index === step || expanded.has(index)" class="lab-step-body">
                  <p>{{ t(`labs.${family}.step.${s.key}.body`, { n: def.options?.replicas?.value }) }}</p>
                  <ol v-if="s.actions.length" :class="['lab-step-actions', { 'is-sequence': s.actions.length > 1 }]">
                    <li
                      v-for="(spec, i) in s.actions"
                      :key="spec"
                      :class="{ 'is-next': index === step && i === nextAction, 'is-done': index === step && nextAction !== -1 && i < nextAction }"
                    >
                      <span v-if="s.actions.length > 1" class="lab-substep-mark" aria-hidden="true">
                        <i v-if="index === step && nextAction !== -1 && i < nextAction" class="pi pi-check" />
                        <template v-else>{{ i + 1 }}</template>
                      </span>
                      <Button
                        :label="actionLabel(parseStepAction(spec).action, parseStepAction(spec).params.node)"
                        size="small"
                        :severity="index === step && (s.actions.length === 1 || i === nextAction) ? undefined : 'secondary'"
                        :loading="pending === parseStepAction(spec).action + (parseStepAction(spec).params.node || '')"
                        :disabled="stepButtonDisabled(spec)"
                        @click="runStepAction(spec)"
                      />
                      <p v-if="s.actions.length > 1" class="lab-substep-text">{{ t(`labs.${family}.step.${s.key}.do${i + 1}`) }}</p>
                    </li>
                  </ol>
                  <p v-if="index === step && lastResult" :class="['lab-result', { 'is-bad': !lastResult.ok }]">
                    <i :class="['pi', lastResult.ok ? 'pi-check-circle' : 'pi-times-circle']" />
                    <span>{{ resultText(lastResult) }}</span>
                  </p>
                </div>
              </div>
            </li>
          </ol>

          <div v-else class="lab-card">
            <h3><i class="pi pi-sliders-h" /> {{ t('labs.free_mode') }}</h3>
            <p class="muted">{{ t('labs.free_mode_hint') }}</p>
            <div class="lab-free-inputs">
              <label>
                {{ t('labs.node') }}
                <Select v-model="freeNode" :options="nodeOptions" option-label="label" option-value="value" />
              </label>
              <label v-if="def.free_actions.some((a) => COUNT_ACTIONS.includes(a))">
                {{ t('labs.count') }}
                <InputNumber v-model="freeCount" :min="1" :max="10000" />
              </label>
              <label v-if="def.free_actions.includes('find_user')">
                {{ t('labs.user_id') }}
                <InputNumber v-model="freeUserId" :min="1" />
              </label>
            </div>
            <div class="lab-step-actions">
              <Button
                v-for="action in def.free_actions"
                :key="action"
                :label="actionLabel(action, NODE_ACTIONS.includes(action) ? freeNode : '')"
                size="small"
                severity="secondary"
                :loading="pending === action + (NODE_ACTIONS.includes(action) ? freeNode : '')"
                :disabled="Boolean(pending) || !ready || (NODE_ACTIONS.includes(action) && !nodeActionEnabled(action, nodeState(freeNode)))"
                @click="runFree(action)"
              />
            </div>
            <Button :label="t('labs.reset_guide')" text size="small" icon="pi pi-replay" :disabled="working" @click="resetGuide" />
          </div>

          <div v-if="log.length" class="lab-card lab-log">
            <h4><i class="pi pi-history" /> {{ t('labs.log_title') }}</h4>
            <ul>
              <li v-for="(entry, i) in log" :key="i" :class="{ 'is-bad': !entry.ok }">
                <time>{{ entry.at }}</time>
                <span>{{ entry.text }}</span>
              </li>
            </ul>
          </div>
        </div>

        <div class="lab-side">
          <div class="lab-card lab-diagram-card">
            <h4><i class="pi pi-sitemap" /> {{ t('labs.diagram') }}</h4>
            <LabDiagram :nodes="nodes" :links="def.links" />
          </div>
          <div class="lab-card lab-connect">
            <h4><i class="pi pi-link" /> {{ t('labs.connect.title') }}</h4>
            <p class="muted">{{ t('labs.connect.intro') }}</p>
            <label class="lab-option">
              {{ t('labs.connect.where') }}
              <SelectButton
                v-model="connectWhere"
                :options="['devcove', 'host']"
                :option-label="(v) => t(`labs.connect.where_${v}`)"
                :allow-empty="false"
                size="small"
              />
            </label>
            <p class="muted lab-connect-hint">{{ t(`labs.connect.where_${connectWhere}_hint`) }}</p>
            <ul class="lab-connections">
              <li v-for="c in connection.rows" :key="c.node">
                <span class="lab-conn-node">
                  {{ nodeLabel(c.node) }}
                  <small :class="['lab-conn-role', `is-${c.role}`]">{{ t(`labs.connect.role.${c.role}`) }}</small>
                </span>
                <code>{{ c.address }}</code>
                <Button icon="pi pi-copy" text rounded size="small" :aria-label="t('labs.copy')" @click="copy(c.address)" />
              </li>
            </ul>
            <dl v-if="connection.user || connection.database" class="lab-conn-account">
              <template v-if="connection.user">
                <dt>{{ t('labs.connect.user') }}</dt>
                <dd><code>{{ connection.user }}</code></dd>
                <dt>{{ t('labs.connect.password') }}</dt>
                <dd><code>{{ connection.password }}</code></dd>
              </template>
              <dt>{{ t('labs.connect.database') }}</dt>
              <dd><code>{{ connection.database }}</code></dd>
            </dl>
            <details v-if="connection.laravel" class="lab-snippet">
              <summary>{{ t('labs.connect.laravel') }}</summary>
              <p class="muted">{{ t('labs.connect.laravel_hint') }}</p>
              <div class="lab-snippet-code">
                <pre><code>{{ connection.laravel }}</code></pre>
                <Button icon="pi pi-copy" text rounded size="small" :aria-label="t('labs.copy')" @click="copy(connection.laravel)" />
              </div>
            </details>
            <ul class="lab-connect-notes">
              <li v-for="note in t(`labs.connect.notes_${family}`).split('\n')" :key="note">{{ note }}</li>
            </ul>
          </div>
        </div>
      </div>
          </TabPanel>

          <TabPanel value="infra">
            <div v-if="infra" class="lab-infra">
              <p class="muted lab-tab-intro">{{ t('labs.infra.intro') }}</p>
              <p v-if="!built" class="lab-banner is-warn"><span class="lab-banner-icon"><i class="pi pi-info-circle" /></span>{{ t('labs.infra.not_built') }}</p>
              <div class="lab-table-wrap">
                <table class="lab-table">
                  <thead>
                    <tr>
                      <th>{{ t('labs.infra.container') }}</th>
                      <th>{{ t('labs.infra.state') }}</th>
                      <th>{{ t('labs.infra.ports') }}</th>
                      <th>{{ t('labs.infra.memory') }}</th>
                      <th>{{ t('labs.infra.volume') }}</th>
                      <th />
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="c in infra.containers" :key="c.container">
                      <td>
                        <strong>{{ nodeLabel(c.node) }}</strong>
                        <code class="lab-table-sub">{{ c.container }}</code>
                      </td>
                      <td>
                        <span :class="['lab-state-dot', `is-${c.state}`]" />
                        {{ t(`labs.state.${c.state === 'running' || c.state === 'stopped' ? c.state : 'missing'}`) }}
                      </td>
                      <td><code>{{ c.host_port }} → {{ c.internal_port }}</code></td>
                      <td>{{ c.mem_bytes === null ? '–' : formatBytes(c.mem_bytes) }}</td>
                      <td><code class="lab-table-sub">{{ c.volume }}</code></td>
                      <td class="lab-table-actions">
                        <Button
                          v-if="built && c.state !== 'missing'"
                          :label="c.state === 'running' ? t('labs.infra.stop') : t('labs.infra.start')"
                          :icon="c.state === 'running' ? 'pi pi-stop' : 'pi pi-play'"
                          size="small"
                          severity="secondary"
                          outlined
                          :loading="pending === (c.state === 'running' ? 'stop_node' : 'start_node') + c.node"
                          :disabled="Boolean(pending) || !ready"
                          @click="run(c.state === 'running' ? 'stop_node' : 'start_node', { node: c.node }).then(loadInfra)"
                        />
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div class="lab-infra-image">
                <i class="pi pi-images" />
                <span>{{ t('labs.infra.image') }}</span>
                <code>{{ infra.image.ref }}</code>
                <span v-if="infra.image.size" class="muted">· {{ formatBytes(infra.image.size) }}</span>
                <span class="muted">· {{ t('labs.infra.image_used', { n: infra.containers.length }) }}</span>
              </div>
              <RouterLink v-if="built" :to="`/services/compose-files/lab-${id}.yml/logs`" class="lab-infra-logs">
                <i class="pi pi-align-left" /> {{ t('labs.infra.logs') }}
              </RouterLink>
              <div class="lab-card">
                <h4><i class="pi pi-file" /> docker-compose.yml</h4>
                <p class="muted">{{ t('labs.infra.compose_hint') }}</p>
                <div class="lab-snippet-code">
                  <pre><code>{{ infra.compose }}</code></pre>
                  <Button icon="pi pi-copy" text rounded size="small" :aria-label="t('labs.copy')" @click="copy(infra.compose)" />
                </div>
              </div>
            </div>
            <p v-else class="muted"><i class="pi pi-spin pi-spinner" /></p>
          </TabPanel>

          <TabPanel value="recipe">
            <div v-if="infra" class="lab-recipe">
              <p class="muted lab-tab-intro">{{ t('labs.recipe.intro') }}</p>
              <p class="lab-recipe-legend">{{ t('labs.recipe.placeholders') }}</p>
              <ol class="lab-recipe-steps">
                <li v-for="(r, i) in infra.recipe" :key="r.key">
                  <span class="lab-step-mark" aria-hidden="true">{{ i + 1 }}</span>
                  <div class="lab-recipe-main">
                    <span :class="['lab-recipe-node', `is-${r.node}`]">{{ t(`labs.recipe.node.${r.node}`) }}</span>
                    <h4>{{ t(`labs.${family}.recipe.${r.key}.title`) }}</h4>
                    <p>{{ t(`labs.${family}.recipe.${r.key}.why`) }}</p>
                    <div v-for="(b, j) in r.blocks" :key="j" class="lab-recipe-block">
                      <span v-if="b.file" class="lab-recipe-file"><i class="pi pi-file-edit" /> {{ b.file }}</span>
                      <div class="lab-snippet-code">
                        <pre><code>{{ b.code }}</code></pre>
                        <Button icon="pi pi-copy" text rounded size="small" :aria-label="t('labs.copy')" @click="copy(b.code)" />
                      </div>
                    </div>
                  </div>
                </li>
              </ol>
              <div class="lab-banner is-warn lab-recipe-warn">
                <span class="lab-banner-icon"><i class="pi pi-exclamation-triangle" /></span>
                <div>
                  <strong>{{ t('labs.recipe.warnings_title') }}</strong>
                  <ul>
                    <li v-for="w in t(`labs.${family}.recipe_warnings`).split('\n')" :key="w">{{ w }}</li>
                  </ul>
                </div>
              </div>
            </div>
            <p v-else class="muted"><i class="pi pi-spin pi-spinner" /></p>
          </TabPanel>
        </TabPanels>
      </Tabs>
    </div>
  </section>
</template>

<style scoped>
.lab-back {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 4px;
  font-size: 0.82rem;
  color: var(--muted);
  text-decoration: none;
}
.lab-back:hover {
  color: var(--primary);
}
.lab-banner {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 16px;
  padding: 14px 16px;
  border-radius: 12px;
  border: 1px solid var(--badge-line);
  background: var(--badge-bg);
}
.lab-banner.is-warn {
  border-color: var(--warning-line);
  background: var(--warning-bg);
}
.lab-banner p {
  flex: 1;
  min-width: 200px;
  margin: 0;
}
.lab-version {
  margin-left: 6px;
  padding: 1px 8px;
  border-radius: 999px;
  vertical-align: middle;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--badge-text);
  background: var(--badge-bg);
  border: 1px solid var(--badge-line);
}
.lab-option {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.85rem;
  color: var(--muted);
}
.lab-banner-icon {
  font-size: 1.3rem;
  color: var(--badge-text);
}
.lab-banner.is-warn .lab-banner-icon {
  color: var(--warning-text);
}
.lab-columns {
  display: grid;
  grid-template-columns: minmax(300px, 1fr) minmax(340px, 1.2fr);
  gap: 20px;
  margin-top: 12px;
  align-items: start;
}
@media (max-width: 960px) {
  .lab-columns {
    grid-template-columns: 1fr;
  }
}
.lab-guide,
.lab-side {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}
.lab-card {
  padding: 16px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: var(--panel-strong);
}
.lab-card h3,
.lab-card h4 {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 12px;
  font-size: 0.92rem;
  font-weight: 700;
}
.lab-card h4 .pi,
.lab-card h3 .pi {
  color: var(--muted);
  font-size: 0.85rem;
}

/* Vertical stepper: numbered marks joined by a rail. */
.lab-steps {
  list-style: none;
  margin: 0;
  padding: 0;
}
.lab-step {
  position: relative;
  display: grid;
  grid-template-columns: 32px minmax(0, 1fr);
  gap: 12px;
  padding-bottom: 14px;
}
.lab-step:not(:last-child)::before {
  content: '';
  position: absolute;
  left: 15px;
  top: 34px;
  bottom: 2px;
  width: 2px;
  border-radius: 2px;
  background: var(--line);
}
.lab-step.is-done:not(:last-child)::before {
  background: var(--success-line);
}
.lab-step-mark {
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--muted);
  border: 2px solid var(--line);
  background: var(--panel);
}
.lab-step.is-done .lab-step-mark {
  color: var(--success-text);
  border-color: var(--success-line);
  background: var(--success-bg);
}
.lab-step.is-current .lab-step-mark {
  color: #fff;
  border-color: var(--primary);
  background: var(--primary);
  box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary) 22%, transparent);
}
.lab-step-main {
  min-width: 0;
}
.lab-step.is-current .lab-step-main {
  padding: 12px 14px;
  border: 1px solid color-mix(in srgb, var(--primary) 45%, var(--line));
  border-radius: 12px;
  background: var(--panel-strong);
}
.lab-step-head {
  all: unset;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  min-height: 32px;
  font-weight: 600;
  cursor: pointer;
}
.lab-step.is-current .lab-step-head {
  min-height: auto;
  font-size: 1rem;
}
.lab-step-head .pi {
  font-size: 0.75rem;
  color: var(--muted);
}
.lab-step.is-locked .lab-step-head {
  cursor: default;
  color: var(--muted);
}
.lab-step-head:focus-visible {
  outline: 2px solid var(--primary);
  outline-offset: 2px;
  border-radius: 4px;
}
.lab-step-body p {
  margin: 8px 0;
  line-height: 1.55;
  color: var(--label);
}
.lab-step-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 12px 0 4px;
  padding: 0;
  list-style: none;
}
/* Multi-action steps read as a numbered to-do list, the next button highlighted. */
.lab-step-actions.is-sequence {
  flex-direction: column;
  gap: 10px;
}
.lab-step-actions.is-sequence li {
  display: grid;
  grid-template-columns: 24px 1fr;
  column-gap: 10px;
  align-items: center;
  padding: 10px 12px;
  border: 1px solid var(--line);
  border-radius: 8px;
}
.lab-step-actions.is-sequence li > .p-button {
  justify-self: start;
}
.lab-step-actions.is-sequence li.is-next {
  border-color: var(--primary);
  background: color-mix(in srgb, var(--primary) 6%, transparent);
}
.lab-step-actions.is-sequence li.is-done {
  opacity: 0.7;
}
.lab-substep-mark {
  display: grid;
  place-items: center;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  border: 1px solid var(--line);
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--muted);
}
.is-next .lab-substep-mark {
  border-color: var(--primary);
  background: var(--primary);
  color: var(--p-primary-contrast-color, #fff);
}
.is-done .lab-substep-mark {
  border-color: var(--success-line);
  color: var(--success-text);
}
.lab-step-body .lab-substep-text {
  grid-column: 2;
  margin: 6px 0 0;
  font-size: 0.85rem;
}
.lab-result {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  margin: 12px 0 0 !important;
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--success-line);
  background: var(--success-bg);
  color: var(--success-text) !important;
}
.lab-result .pi {
  margin-top: 3px;
}
.lab-result.is-bad {
  border-color: var(--danger-line);
  background: var(--danger-bg);
  color: var(--danger-text) !important;
}
.lab-free-inputs {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 12px;
}
.lab-free-inputs label {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.82rem;
  color: var(--muted);
}
.lab-card > p {
  margin: 0;
}
.lab-log ul {
  list-style: none;
  padding: 0;
  margin: 0;
  max-height: 240px;
  overflow: auto;
  font-size: 0.82rem;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.lab-log li {
  display: flex;
  gap: 10px;
  padding-left: 10px;
  border-left: 2px solid var(--success-line);
}
.lab-log li.is-bad {
  border-left-color: var(--danger-line);
  color: var(--danger-text);
}
.lab-log time {
  flex: none;
  color: var(--muted);
  font-variant-numeric: tabular-nums;
}
.lab-diagram-card {
  padding-bottom: 8px;
}
.lab-connections {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.lab-connections li {
  display: grid;
  grid-template-columns: 84px 1fr auto;
  align-items: center;
  gap: 8px;
  padding: 4px 4px 4px 10px;
  border-radius: 8px;
  border: 1px solid var(--line);
  background: var(--panel);
  font-size: 0.82rem;
}
.lab-conn-node {
  font-weight: 600;
}
.lab-connections code {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--code);
}
.lab-connect > p {
  margin: 0 0 10px;
  font-size: 0.85rem;
  line-height: 1.5;
}
.lab-connect .lab-option {
  margin-bottom: 6px;
}
.lab-connect .lab-connect-hint {
  font-size: 0.8rem;
}
.lab-connections li {
  grid-template-columns: 110px 1fr auto;
}
.lab-conn-node {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.lab-conn-role {
  font-weight: 500;
  font-size: 0.72rem;
  color: var(--muted);
}
.lab-conn-role.is-primary,
.lab-conn-role.is-router {
  color: var(--primary);
}
.lab-conn-account {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 4px 12px;
  margin: 12px 0 0;
  font-size: 0.82rem;
}
.lab-conn-account dt {
  color: var(--muted);
}
.lab-conn-account dd {
  margin: 0;
}
.lab-conn-account code,
.lab-snippet-code code {
  color: var(--code);
}
.lab-snippet {
  margin-top: 12px;
  font-size: 0.82rem;
}
.lab-snippet summary {
  cursor: pointer;
  font-weight: 600;
}
.lab-snippet p {
  margin: 6px 0;
}
.lab-snippet-code {
  display: flex;
  align-items: flex-start;
  gap: 4px;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--panel);
}
.lab-snippet-code pre {
  flex: 1;
  min-width: 0;
  margin: 0;
  padding: 10px;
  overflow-x: auto;
  font-size: 0.78rem;
}
.lab-connect-notes {
  margin: 12px 0 0;
  padding-left: 18px;
  font-size: 0.8rem;
  line-height: 1.5;
  color: var(--label);
}
.muted {
  color: var(--muted);
}
.lab-tabs {
  min-width: 0;
}
/* Long code lines and wide tables scroll inside their box instead of widening the page. */
.lab-tabs :deep(.p-tabpanels) {
  min-width: 0;
  padding-inline: 0;
}
.lab-tab-intro {
  margin: 4px 0 12px;
  font-size: 0.88rem;
  line-height: 1.55;
}
.lab-infra,
.lab-recipe {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.lab-table-wrap {
  overflow-x: auto;
  border: 1px solid var(--line);
  border-radius: 10px;
}
.lab-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
}
.lab-table th,
.lab-table td {
  padding: 10px 12px;
  text-align: left;
  vertical-align: middle;
  border-bottom: 1px solid var(--line);
  white-space: nowrap;
}
.lab-table tr:last-child td {
  border-bottom: none;
}
.lab-table th {
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--muted);
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.lab-table code {
  color: var(--code);
}
.lab-table-sub {
  display: block;
  margin-top: 2px;
  font-size: 0.76rem;
}
.lab-table-actions {
  text-align: right !important;
}
.lab-state-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  margin-right: 6px;
  border-radius: 50%;
  background: var(--muted);
}
.lab-state-dot.is-running {
  background: var(--success-text);
}
.lab-state-dot.is-stopped {
  background: var(--danger-text);
}
.lab-infra-image {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  font-size: 0.85rem;
}
.lab-infra-image code {
  color: var(--code);
}
.lab-infra-logs {
  align-self: flex-start;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.85rem;
}
.lab-recipe-legend {
  margin: 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: color-mix(in srgb, var(--primary) 6%, transparent);
  font-size: 0.84rem;
  line-height: 1.5;
}
.lab-recipe-steps {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 18px;
}
.lab-recipe-steps > li {
  display: grid;
  grid-template-columns: 32px 1fr;
  gap: 12px;
}
.lab-recipe-main {
  min-width: 0;
}
.lab-recipe-main h4 {
  margin: 4px 0 4px;
}
.lab-recipe-main > p {
  margin: 0 0 8px;
  font-size: 0.86rem;
  line-height: 1.55;
  color: var(--label);
}
.lab-recipe-node {
  display: inline-block;
  padding: 1px 8px;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 600;
  background: var(--line);
  color: var(--label);
}
.lab-recipe-node.is-primary,
.lab-recipe-node.is-router {
  background: color-mix(in srgb, var(--primary) 14%, transparent);
  color: var(--primary);
}
.lab-recipe-node.is-replica,
.lab-recipe-node.is-shard {
  background: var(--success-bg);
  color: var(--success-text);
}
.lab-recipe-block {
  margin-top: 8px;
}
.lab-recipe-file {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 4px;
  font-size: 0.78rem;
  color: var(--muted);
}
.lab-recipe-warn {
  align-items: flex-start;
  margin-bottom: 0;
}
.lab-recipe-warn ul {
  margin: 6px 0 0;
  padding-left: 18px;
  font-size: 0.84rem;
  line-height: 1.5;
}
</style>
