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
        <span class="lab-banner-icon"><i class="pi pi-play-circle" /></span>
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
      <div v-else-if="lab.status === 'stopped' || (lab.status === 'partial' && !lab.setup_done)" class="lab-banner is-warn">
        <span class="lab-banner-icon"><i class="pi pi-pause-circle" /></span>
        <p>{{ lab.status === 'stopped' ? t('labs.cluster_stopped') : t('labs.cluster_partial') }}</p>
        <Button :label="t('labs.start_cluster')" icon="pi pi-play" :loading="working" @click="startCluster" />
        <Button v-if="lab.status === 'partial'" :label="t('labs.rebuild')" severity="secondary" outlined :disabled="working" @click="build" />
      </div>
      <Message v-else-if="lab.status === 'running' && !lab.setup_done" severity="info" :closable="false">
        <i class="pi pi-spin pi-spinner" /> {{ t('labs.setting_up') }}
      </Message>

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
                  <p>{{ t(`labs.${family}.step.${s.key}.body`) }}</p>
                  <div v-if="s.actions.length" class="lab-step-actions">
                    <Button
                      v-for="spec in s.actions"
                      :key="spec"
                      :label="actionLabel(parseStepAction(spec).action, parseStepAction(spec).params.node)"
                      size="small"
                      :severity="index === step ? undefined : 'secondary'"
                      :loading="pending === parseStepAction(spec).action + (parseStepAction(spec).params.node || '')"
                      :disabled="stepButtonDisabled(spec)"
                      @click="runStepAction(spec)"
                    />
                  </div>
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
          <div class="lab-card">
            <h4><i class="pi pi-link" /> {{ t('labs.connections') }}</h4>
            <ul class="lab-connections">
              <li v-for="c in def.connections" :key="c.node">
                <span class="lab-conn-node">{{ nodeLabel(c.node) }}</span>
                <code>{{ c.uri }}</code>
                <Button icon="pi pi-copy" text rounded size="small" :aria-label="t('labs.copy')" @click="copy(c.uri)" />
              </li>
            </ul>
            <p v-if="password" class="muted lab-password"><i class="pi pi-key" /> {{ t('labs.passwords', { value: password }) }}</p>
          </div>
        </div>
      </div>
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
  grid-template-columns: 32px 1fr;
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
.lab-password {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 10px !important;
  font-size: 0.82rem;
}
.muted {
  color: var(--muted);
}
</style>
