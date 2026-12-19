<script setup>
import { computed, defineAsyncComponent, onActivated, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Message from 'primevue/message'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const MonacoDiff = defineAsyncComponent(() => import('../components/MonacoDiff.vue'))

const KINDS = ['all', 'sites', 'php_ini', 'compose', 'nginx', 'apache']

const { t, locale } = useI18n()
const { showToast, translateApiError } = useManager()

const history = ref({ targets: [], total_revisions: 0, max_revisions_per_target: 30 })
const loading = ref(true)
const kind = ref('all')
const selectedTargetId = ref('')
const selectedRevisionId = ref('')
const diff = ref(null)
const diffLoading = ref(false)
const diffError = ref('')
const restoring = ref(false)
const applyOnRestore = ref(false)
const inlineDiff = ref(false)
const lastHint = ref('')

const kindOptions = computed(() =>
  KINDS.map((value) => ({
    value,
    label: t(`config_history.kind.${value}`),
  })),
)

const selectedTarget = computed(
  () => history.value.targets.find((item) => item.target_id === selectedTargetId.value) || null,
)

const diffOptions = computed(() => ({
  readOnly: true,
  originalEditable: false,
  renderSideBySide: !inlineDiff.value,
}))

function formatTime(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString(locale.value, {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  })
}

function formatBytes(bytes) {
  if (!bytes || bytes < 1024) return `${bytes || 0} B`
  return `${(bytes / 1024).toFixed(1)} KB`
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const params = new URLSearchParams()
    if (kind.value !== 'all') params.set('kind', kind.value)
    const res = await apiGet(`/api/config-history?${params}`)
    history.value = res.history
    if (selectedTargetId.value && !selectedTarget.value) {
      selectedTargetId.value = ''
      selectedRevisionId.value = ''
      diff.value = null
    }
    if (!selectedTargetId.value && history.value.targets.length > 0) {
      await selectTarget(history.value.targets[0])
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

async function selectTarget(target) {
  selectedTargetId.value = target.target_id
  applyOnRestore.value = false
  lastHint.value = ''
  const firstRev = target.revisions?.[0]
  if (firstRev) {
    await selectRevision(firstRev.id)
  } else {
    selectedRevisionId.value = ''
    diff.value = null
  }
}

async function selectRevision(revisionId) {
  if (!selectedTargetId.value || !revisionId) return
  selectedRevisionId.value = revisionId
  diffLoading.value = true
  diffError.value = ''
  try {
    const params = new URLSearchParams({
      target: selectedTargetId.value,
      revision: revisionId,
    })
    const res = await apiGet(`/api/config-history/diff?${params}`)
    if (selectedRevisionId.value === revisionId) {
      diff.value = res.diff
    }
  } catch (error) {
    diffError.value = translateApiError(error)
    diff.value = null
  } finally {
    diffLoading.value = false
  }
}

async function restoreRevision() {
  if (!diff.value || !diff.value.valid || restoring.value) return
  const msgKey = diff.value.external_modified
    ? 'config_history.restore_confirm_external'
    : 'config_history.restore_confirm'
  const confirmed = await confirmDialog(
    t(msgKey, { file: diff.value.relative_path, time: formatTime(diff.value.revision.created_at) }),
    {
      acceptLabel: t('config_history.restore'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: 'warn',
    },
  )
  if (!confirmed) return

  restoring.value = true
  lastHint.value = ''
  try {
    const res = await apiSend('POST', '/api/config-history/restore', {
      target_id: diff.value.target_id,
      revision_id: diff.value.revision.id,
      apply: diff.value.supports_apply ? applyOnRestore.value : false,
      expected_hash: diff.value.current_hash || '',
    })
    showToast('success', t(res.message_key, res.message_parameters || {}))
    if (res.result?.restart_hint) {
      lastHint.value = t(res.result.restart_hint)
    }
    if (res.history) {
      history.value = res.history
    } else {
      await load({ silent: true })
    }
    await selectRevision(selectedRevisionId.value)
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    restoring.value = false
  }
}

watch(kind, () => load({ silent: true }))

onMounted(() => load())
onActivated(() => load({ silent: true }))
</script>

<template>
  <section class="panel config-history-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('config_history.title') }}</h2>
          <p>{{ t('config_history.subtitle') }}</p>
        </div>
        <div class="panel-heading-actions">
          <Select
            v-model="kind"
            :options="kindOptions"
            option-label="label"
            option-value="value"
            size="small"
            :aria-label="t('config_history.filter_kind')"
          />
          <Button
            type="button"
            icon="pi pi-refresh"
            severity="secondary"
            outlined
            size="small"
            :label="t('activity.refresh')"
            :loading="loading"
            @click="load()"
          />
        </div>
      </div>
    </div>

    <div class="panel-body config-history-body">
      <Message v-if="lastHint" severity="info" :closable="true" @close="lastHint = ''">
        {{ lastHint }}
      </Message>

      <div class="config-history-grid">
        <aside class="config-history-files">
          <div class="config-history-pane-head">
            <strong>{{ t('config_history.files_title') }}</strong>
            <small>{{ t('config_history.total_revisions', { count: history.total_revisions }) }}</small>
          </div>
          <p v-if="loading && history.targets.length === 0" class="status-line">{{ t('config_history.loading') }}</p>
          <p v-else-if="history.targets.length === 0" class="status-line">{{ t('config_history.empty') }}</p>
          <ul v-else class="config-history-list">
            <li
              v-for="item in history.targets"
              :key="item.target_id"
              :class="{ 'is-selected': item.target_id === selectedTargetId }"
              tabindex="0"
              @click="selectTarget(item)"
              @keydown.enter.prevent="selectTarget(item)"
            >
              <div class="config-history-file-row">
                <code>{{ item.relative_path }}</code>
                <Tag :value="String(item.revision_count)" severity="secondary" rounded />
              </div>
              <div class="config-history-file-meta">
                <span>{{ t(`config_history.kind.${item.kind}`) }}</span>
                <Tag
                  v-if="item.external_modified"
                  :value="t('config_history.external_modified')"
                  severity="warn"
                  rounded
                />
              </div>
            </li>
          </ul>
        </aside>

        <div class="config-history-revisions">
          <div class="config-history-pane-head">
            <strong>{{ t('config_history.revisions_title') }}</strong>
            <small v-if="selectedTarget">{{ selectedTarget.relative_path }}</small>
          </div>
          <p v-if="!selectedTarget" class="status-line">{{ t('config_history.pick_file') }}</p>
          <ul v-else class="config-history-list">
            <li
              v-for="rev in selectedTarget.revisions"
              :key="rev.id"
              :class="{ 'is-selected': rev.id === selectedRevisionId }"
              tabindex="0"
              @click="selectRevision(rev.id)"
              @keydown.enter.prevent="selectRevision(rev.id)"
            >
              <div class="config-history-file-row">
                <span>{{ formatTime(rev.created_at) }}</span>
                <Tag
                  :value="rev.reason === 'pre_rollback' ? t('config_history.reason_pre_rollback') : t('config_history.reason_save')"
                  :severity="rev.reason === 'pre_rollback' ? 'info' : 'secondary'"
                  rounded
                />
              </div>
              <div class="config-history-file-meta">
                <code>{{ rev.hash.slice(0, 10) }}</code>
                <span>{{ formatBytes(rev.size) }}</span>
              </div>
            </li>
          </ul>
        </div>

        <div class="config-history-diff-pane">
          <div v-if="!diff && !diffLoading && !diffError" class="activity-detail-empty">
            <i class="pi pi-undo" aria-hidden="true" />
            <p>{{ t('config_history.pick_revision') }}</p>
          </div>
          <p v-else-if="diffLoading" class="status-line">{{ t('config_history.loading') }}</p>
          <p v-else-if="diffError" class="p-error">{{ diffError }}</p>
          <template v-else-if="diff">
            <div class="config-history-diff-bar">
              <div>
                <strong>{{ diff.relative_path }}</strong>
                <small class="config-history-diff-legend">
                  {{ t('config_history.diff_legend', { time: formatTime(diff.revision.created_at) }) }}
                </small>
              </div>
              <div class="config-history-diff-actions">
                <label class="config-history-inline-toggle">
                  <Checkbox v-model="inlineDiff" binary />
                  <span>{{ t('config_history.inline_diff') }}</span>
                </label>
                <label v-if="diff.supports_apply" class="config-history-inline-toggle">
                  <Checkbox v-model="applyOnRestore" binary />
                  <span>{{ t('config_history.apply_reload') }}</span>
                </label>
                <Button
                  type="button"
                  icon="pi pi-undo"
                  severity="warn"
                  size="small"
                  :label="t('config_history.restore')"
                  :loading="restoring"
                  :disabled="!diff.valid || restoring"
                  @click="restoreRevision"
                />
              </div>
            </div>

            <Message v-if="diff.external_modified" severity="warn" :closable="false">
              {{ t('config_history.external_warning') }}
            </Message>
            <Message v-if="diff.secrets_masked" severity="info" :closable="false">
              {{ t('config_history.secrets_masked') }}
            </Message>
            <Message v-if="!diff.valid" severity="error" :closable="false">
              {{ t('config_history.invalid_snapshot', { detail: diff.validation_error }) }}
            </Message>

            <div class="config-history-monaco">
              <MonacoDiff
                :original="diff.snapshot_content"
                :modified="diff.current_content"
                :options="diffOptions"
              />
            </div>
          </template>
        </div>
      </div>
    </div>
  </section>
</template>
