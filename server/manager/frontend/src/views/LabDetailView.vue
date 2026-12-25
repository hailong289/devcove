<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputNumber from 'primevue/inputnumber'
import Message from 'primevue/message'
import Select from 'primevue/select'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiSend } from '../api'
import LabDiagram from '../components/LabDiagram.vue'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { labFamily, nodeActionEnabled, nodeLabel, parseStepAction, resultMessage } from '../lib/labs'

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
let timer = null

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
const password = computed(() => (family.value === 'mongo' ? '' : 'root'))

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

function runStepAction(spec) {
  const { action, params } = parseStepAction(spec)
  if (action === 'insert_users') params.count = 1000
  if (action === 'find_user') params.userId = freeUserId.value
  return run(action, params)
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

async function call(method, path, success) {
  working.value = true
  try {
    const data = await apiSend(method, path)
    if (success) showToast('success', success)
    return data
  } catch (error) {
    showToast('error', translateApiError(error))
    return null
  } finally {
    working.value = false
  }
}

async function build() {
  if (await call('POST', `/api/labs/${id.value}/build`)) await load()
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
})
watch(id, () => {
  lab.value = null
  log.value = []
  load()
})
onMounted(load)
onUnmounted(() => clearTimeout(timer))
</script>

<template>
  <section class="panel lab-detail">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <RouterLink to="/labs" class="lab-back"><i class="pi pi-arrow-left" /> {{ t('labs.back') }}</RouterLink>
          <h2>{{ t(`labs.${family}.title`) }}</h2>
        </div>
        <div class="panel-heading-actions">
          <Button v-if="built" :label="t('labs.delete')" severity="danger" outlined icon="pi pi-trash" :disabled="working" @click="remove" />
        </div>
      </div>
    </div>

    <div v-if="lab" class="panel-body">
      <Message v-if="lab.outdated" severity="warn" :closable="false">{{ t('labs.outdated') }}</Message>

      <div v-if="lab.status === 'not_built'" class="lab-banner">
        <p>{{ t('labs.not_built_hint') }}</p>
        <Button :label="t('labs.build')" icon="pi pi-play" :loading="working" @click="build" />
      </div>
      <Message v-else-if="lab.status === 'building'" severity="info" :closable="false">
        <i class="pi pi-spin pi-spinner" /> {{ t('labs.building') }}
      </Message>
      <Message v-else-if="lab.status === 'error'" severity="error" :closable="false">
        {{ t('labs.build_failed') }}
        <RouterLink :to="`/services/compose-files/lab-${id}.yml/logs`">{{ t('labs.view_log') }}</RouterLink>
      </Message>
      <div v-else-if="lab.status === 'stopped' || (lab.status === 'partial' && !lab.setup_done)" class="lab-banner">
        <p>{{ lab.status === 'stopped' ? t('labs.cluster_stopped') : t('labs.cluster_partial') }}</p>
        <Button :label="t('labs.start_cluster')" icon="pi pi-play" :loading="working" @click="startCluster" />
        <Button v-if="lab.status === 'partial'" :label="t('labs.rebuild')" severity="secondary" outlined :disabled="working" @click="build" />
      </div>
      <Message v-else-if="lab.status === 'running' && !lab.setup_done" severity="info" :closable="false">
        <i class="pi pi-spin pi-spinner" /> {{ t('labs.setting_up') }}
      </Message>

      <div v-if="built" class="lab-columns">
        <div class="lab-guide">
          <template v-if="!freeMode">
            <ol class="lab-steps">
              <li
                v-for="(s, index) in steps"
                :key="s.key"
                :class="['lab-step', { 'lab-step--done': index < step, 'lab-step--current': index === step }]"
              >
                <button type="button" class="lab-step-head" :disabled="index > step" @click="toggle(index)">
                  <span class="lab-step-mark">{{ index < step ? '✅' : index + 1 }}</span>
                  {{ t(`labs.${family}.step.${s.key}.title`) }}
                </button>
                <div v-if="index === step || expanded.has(index)" class="lab-step-body">
                  <p>{{ t(`labs.${family}.step.${s.key}.body`) }}</p>
                  <div v-if="s.actions.length" class="lab-step-actions">
                    <Button
                      v-for="spec in s.actions"
                      :key="spec"
                      :label="actionLabel(parseStepAction(spec).action, parseStepAction(spec).params.node)"
                      size="small"
                      :loading="pending === parseStepAction(spec).action + (parseStepAction(spec).params.node || '')"
                      :disabled="stepButtonDisabled(spec)"
                      @click="runStepAction(spec)"
                    />
                  </div>
                  <p v-if="index === step && lastResult" :class="['lab-result', { 'lab-result--bad': !lastResult.ok }]">
                    {{ resultText(lastResult) }}
                  </p>
                </div>
              </li>
            </ol>
          </template>

          <template v-else>
            <h3>{{ t('labs.free_mode') }}</h3>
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
            <Button :label="t('labs.reset_guide')" text icon="pi pi-replay" :disabled="working" @click="resetGuide" />
          </template>

          <div v-if="log.length" class="lab-log">
            <h4>{{ t('labs.log_title') }}</h4>
            <ul>
              <li v-for="(entry, i) in log" :key="i" :class="{ 'lab-result--bad': !entry.ok }">
                <span class="muted">{{ entry.at }}</span> {{ entry.text }}
              </li>
            </ul>
          </div>
        </div>

        <div class="lab-side">
          <LabDiagram :nodes="nodes" :links="def.links" />
          <h4>{{ t('labs.connections') }}</h4>
          <ul class="lab-connections">
            <li v-for="c in def.connections" :key="c.node">
              <span>{{ nodeLabel(c.node) }}</span>
              <code>{{ c.uri }}</code>
              <Button icon="pi pi-copy" text size="small" :aria-label="t('labs.copy')" @click="copy(c.uri)" />
            </li>
          </ul>
          <p v-if="password" class="muted">{{ t('labs.passwords', { value: password }) }}</p>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.lab-back {
  font-size: 0.85rem;
  color: var(--muted);
  text-decoration: none;
}
.lab-banner {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 12px;
}
.lab-banner p {
  margin: 0;
}
.lab-columns {
  display: grid;
  grid-template-columns: minmax(280px, 1fr) minmax(320px, 1.3fr);
  gap: 20px;
  margin-top: 12px;
}
@media (max-width: 900px) {
  .lab-columns {
    grid-template-columns: 1fr;
  }
}
.lab-steps {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.lab-step {
  border: 1px solid var(--line);
  border-radius: 8px;
  padding: 10px 12px;
}
.lab-step--current {
  border-color: var(--primary);
  border-width: 2px;
}
.lab-step--done {
  opacity: 0.75;
}
.lab-step-head {
  all: unset;
  display: flex;
  gap: 8px;
  align-items: center;
  font-weight: 600;
  cursor: pointer;
  width: 100%;
}
.lab-step-head:disabled {
  cursor: default;
  color: var(--muted);
}
.lab-step-head:focus-visible {
  outline: 2px solid var(--primary);
  outline-offset: 2px;
}
.lab-step-mark {
  min-width: 1.4em;
  text-align: center;
}
.lab-step-body p {
  margin: 8px 0;
}
.lab-step-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 8px 0;
}
.lab-result {
  padding: 8px 10px;
  border-radius: 6px;
  background: var(--success-bg);
  color: var(--success-text);
}
.lab-result--bad {
  background: var(--danger-bg);
  color: var(--danger-text);
}
.lab-free-inputs {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.lab-free-inputs label {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.85rem;
}
.lab-log ul {
  list-style: none;
  padding: 0;
  margin: 0;
  font-size: 0.85rem;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.lab-log li.lab-result--bad {
  background: none;
}
.lab-connections {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.lab-connections li {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.85rem;
  flex-wrap: wrap;
}
.lab-connections code {
  word-break: break-all;
}
.muted {
  color: var(--muted);
}
</style>
