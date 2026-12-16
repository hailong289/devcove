<script setup>
import { computed, onActivated, onDeactivated, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { useTabActive } from '../lib/routeTabs'
import {
  ACTIVITY_CATEGORIES,
  ACTIVITY_STATUSES,
  activityActionLabel,
  categoryIcon,
  categorySeverity,
  formatActivityMessage,
  shortRequestId,
  statusSeverity,
} from '../lib/activityLog'

const FAST_POLL_MS = 4000
const IDLE_POLL_MS = 15000

const { t, te, locale } = useI18n()
const { showToast, translateApiError } = useManager()
const tabActive = useTabActive()

const activity = ref({
  entries: [],
  total: 0,
  stored_total: 0,
  limit: 100,
  offset: 0,
  max_entries: 500,
  counts: { all: 0, running: 0, success: 0, failed: 0 },
})
const loading = ref(true)
const refreshing = ref(false)
const clearing = ref(false)
const category = ref('all')
const status = ref('all')
const query = ref('')
const selectedId = ref('')
const detail = ref(null)
const detailLoading = ref(false)
const detailError = ref('')

let pollTimer = null
let searchTimer = null

const categoryOptions = computed(() =>
  ACTIVITY_CATEGORIES.map((value) => ({
    value,
    label: t(`activity.category.${value}`),
  })),
)

const statusOptions = computed(() =>
  ACTIVITY_STATUSES.map((value) => ({
    value,
    label: `${t(`activity.status.${value}`)} (${activity.value.counts?.[value] ?? 0})`,
  })),
)

const hasRunning = computed(() => (activity.value.counts?.running ?? 0) > 0)

const selectedEntry = computed(
  () => activity.value.entries.find((item) => item.id === selectedId.value) || detail.value?.entry || null,
)

function formatTimestamp(iso, full = false) {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  if (full) {
    return date.toLocaleString(locale.value, {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    })
  }
  const sameDay = date.toDateString() === new Date().toDateString()
  return sameDay
    ? date.toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' })
    : date.toLocaleString(locale.value, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const params = new URLSearchParams()
    if (category.value !== 'all') params.set('category', category.value)
    if (status.value !== 'all') params.set('status', status.value)
    if (query.value.trim()) params.set('q', query.value.trim())
    params.set('limit', '200')
    const result = await apiGet(`/api/activity-logs?${params}`)
    activity.value = result.activity
    if (selectedId.value) {
      const stillThere = activity.value.entries.find((item) => item.id === selectedId.value)
      if (stillThere && detail.value?.entry) {
        const statusChanged = detail.value.entry.status !== stillThere.status
        detail.value = { ...detail.value, entry: stillThere }
        if (statusChanged || stillThere.status === 'running') {
          await loadDetail(stillThere.id, { silent: true })
        }
      }
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
    schedulePoll()
  }
}

async function refreshNow() {
  refreshing.value = true
  try {
    await load({ silent: true })
    if (selectedId.value) {
      await loadDetail(selectedId.value, { silent: true })
    }
  } finally {
    refreshing.value = false
  }
}

async function loadDetail(id, { silent = false } = {}) {
  if (!id) return
  if (!silent) {
    detailLoading.value = true
    detailError.value = ''
  }
  try {
    const result = await apiGet(`/api/activity-logs/${encodeURIComponent(id)}`)
    if (selectedId.value === id) {
      detail.value = result
      detailError.value = ''
    }
  } catch (error) {
    if (selectedId.value === id) {
      detailError.value = translateApiError(error)
    }
  } finally {
    if (!silent) detailLoading.value = false
  }
}

async function selectEntry(entry) {
  selectedId.value = entry.id
  detail.value = { entry, action_log: null }
  await loadDetail(entry.id)
}

async function copyRequestId(requestId) {
  if (!requestId) return
  try {
    await navigator.clipboard.writeText(requestId)
    showToast('success', t('activity.request_id_copied'))
  } catch {
    showToast('failure', t('tunnel.copy_failed'))
  }
}

async function clearLog() {
  const confirmed = await confirmDialog(t('activity.clear_confirm'), {
    acceptLabel: t('activity.clear'),
    rejectLabel: t('action.cancel'),
    acceptSeverity: 'danger',
  })
  if (!confirmed) return
  clearing.value = true
  try {
    const result = await apiSend('DELETE', '/api/activity-logs', {})
    activity.value = result.activity
    selectedId.value = ''
    detail.value = null
    detailError.value = ''
    showToast('success', t(result.message_key || 'activity.cleared'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    clearing.value = false
  }
}

function stopPoll() {
  if (pollTimer) {
    clearTimeout(pollTimer)
    pollTimer = null
  }
}

function schedulePoll() {
  stopPoll()
  if (!tabActive.value) return
  const interval = hasRunning.value ? FAST_POLL_MS : IDLE_POLL_MS
  pollTimer = setTimeout(() => {
    if (document.visibilityState === 'visible' && tabActive.value && !clearing.value) {
      load({ silent: true })
    } else {
      schedulePoll()
    }
  }, interval)
}

watch([category, status], () => {
  load({ silent: true })
})

watch(query, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => load({ silent: true }), 250)
})

onMounted(() => {
  load()
})

onActivated(() => {
  load({ silent: true })
})

onDeactivated(() => {
  stopPoll()
})

onUnmounted(() => {
  stopPoll()
  clearTimeout(searchTimer)
})
</script>

<template>
  <section class="panel activity-page">
    <div class="panel-heading">
      <div>
        <h2>{{ t('activity.title') }}</h2>
        <p>{{ t('activity.subtitle') }}</p>
      </div>
      <div class="panel-heading-actions">
        <Button
          type="button"
          icon="pi pi-refresh"
          severity="secondary"
          outlined
          size="small"
          :label="t('activity.refresh')"
          :loading="refreshing"
          @click="refreshNow"
        />
        <Button
          type="button"
          icon="pi pi-trash"
          severity="danger"
          outlined
          size="small"
          :label="t('activity.clear')"
          :loading="clearing"
          :disabled="clearing || activity.stored_total === 0"
          @click="clearLog"
        />
      </div>
    </div>

    <div class="panel-body activity-body">
      <Message severity="info" :closable="false" class="activity-notice">
        {{ t('activity.scope_notice', { max: activity.max_entries }) }}
      </Message>

      <div class="activity-toolbar">
        <SelectButton
          v-model="status"
          :options="statusOptions"
          option-label="label"
          option-value="value"
          :allow-empty="false"
          size="small"
        />
        <div class="activity-toolbar-right">
          <Select
            v-model="category"
            :options="categoryOptions"
            option-label="label"
            option-value="value"
            size="small"
            class="activity-category-select"
            :aria-label="t('activity.filter_category')"
          />
          <InputText
            v-model="query"
            size="small"
            class="activity-search"
            :placeholder="t('activity.search_placeholder')"
          />
          <span class="activity-counter">
            {{ t('activity.stored_count', { shown: activity.total, stored: activity.stored_total, max: activity.max_entries }) }}
          </span>
        </div>
      </div>

      <div class="activity-split">
        <div class="activity-list-pane">
          <p v-if="loading && activity.entries.length === 0" class="status-line">
            {{ t('activity.loading') }}
          </p>
          <p v-else-if="activity.entries.length === 0" class="status-line">
            {{ activity.stored_total === 0 ? t('activity.empty') : t('activity.empty_filtered') }}
          </p>
          <div v-else class="activity-table-wrap">
            <table class="activity-table">
              <thead>
                <tr>
                  <th>{{ t('activity.col_time') }}</th>
                  <th>{{ t('activity.col_category') }}</th>
                  <th>{{ t('activity.col_action') }}</th>
                  <th>{{ t('activity.col_target') }}</th>
                  <th>{{ t('activity.col_request_id') }}</th>
                  <th>{{ t('activity.col_status') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="item in activity.entries"
                  :key="item.id"
                  :class="{ 'is-selected': item.id === selectedId }"
                  tabindex="0"
                  @click="selectEntry(item)"
                  @keydown.enter.prevent="selectEntry(item)"
                >
                  <td class="activity-cell-time" :title="formatTimestamp(item.timestamp, true)">
                    {{ formatTimestamp(item.timestamp) }}
                  </td>
                  <td>
                    <Tag
                      :value="t(`activity.category.${item.category}`)"
                      :severity="categorySeverity(item.category)"
                      :icon="`pi ${categoryIcon(item.category)}`"
                      rounded
                    />
                  </td>
                  <td class="activity-cell-action">
                    <strong>{{ activityActionLabel(t, te, item.action) }}</strong>
                    <small v-if="formatActivityMessage(t, te, item)" class="activity-cell-msg">
                      {{ formatActivityMessage(t, te, item) }}
                    </small>
                  </td>
                  <td class="activity-cell-target">
                    <code>{{ item.target || '—' }}</code>
                  </td>
                  <td class="activity-cell-req">
                    <button
                      v-if="item.request_id"
                      type="button"
                      class="activity-req-btn"
                      :title="item.request_id"
                      @click.stop="copyRequestId(item.request_id)"
                    >
                      <code>{{ shortRequestId(item.request_id) }}</code>
                    </button>
                    <span v-else>—</span>
                  </td>
                  <td>
                    <Tag
                      :value="t(`activity.status.${item.status}`)"
                      :severity="statusSeverity(item.status)"
                      :icon="item.status === 'running' ? 'pi pi-spin pi-spinner' : undefined"
                      rounded
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <aside class="activity-detail-pane">
          <div v-if="!selectedEntry" class="activity-detail-empty">
            <i class="pi pi-history" aria-hidden="true" />
            <p>{{ t('activity.pick_entry') }}</p>
          </div>
          <div v-else class="activity-detail-card">
            <header class="activity-detail-head">
              <div>
                <h3>{{ activityActionLabel(t, te, selectedEntry.action) }}</h3>
                <code class="activity-detail-slug">{{ selectedEntry.action }}</code>
              </div>
              <Tag
                :value="t(`activity.status.${selectedEntry.status}`)"
                :severity="statusSeverity(selectedEntry.status)"
                :icon="selectedEntry.status === 'running' ? 'pi pi-spin pi-spinner' : undefined"
                rounded
              />
            </header>

            <dl class="activity-detail-meta">
              <dt>{{ t('activity.col_target') }}</dt>
              <dd><code>{{ selectedEntry.target || '—' }}</code></dd>

              <dt>{{ t('activity.col_category') }}</dt>
              <dd>{{ t(`activity.category.${selectedEntry.category}`) }}</dd>

              <dt>{{ t('activity.col_request_id') }}</dt>
              <dd class="activity-detail-req">
                <code>{{ selectedEntry.request_id || '—' }}</code>
                <Button
                  v-if="selectedEntry.request_id"
                  type="button"
                  icon="pi pi-copy"
                  text
                  rounded
                  size="small"
                  :aria-label="t('tunnel.copy')"
                  @click="copyRequestId(selectedEntry.request_id)"
                />
              </dd>

              <dt>{{ t('activity.detail_started') }}</dt>
              <dd>{{ formatTimestamp(selectedEntry.timestamp, true) }}</dd>

              <dt>{{ t('activity.detail_updated') }}</dt>
              <dd>{{ formatTimestamp(selectedEntry.updated_at || selectedEntry.timestamp, true) }}</dd>

              <dt>{{ t('activity.detail_endpoint') }}</dt>
              <dd>
                <code>{{ selectedEntry.method }} {{ selectedEntry.path || '—' }}</code>
                <span v-if="selectedEntry.http_status" class="activity-http-badge">
                  HTTP {{ selectedEntry.http_status }}
                </span>
              </dd>

              <template v-if="formatActivityMessage(t, te, selectedEntry)">
                <dt>{{ t('activity.detail_result') }}</dt>
                <dd>{{ formatActivityMessage(t, te, selectedEntry) }}</dd>
              </template>
            </dl>

            <div class="activity-detail-log">
              <div class="activity-detail-log-head">
                <strong>{{ t('activity.detail_action_log') }}</strong>
                <small v-if="detail?.action_log?.source">{{ detail.action_log.source }}</small>
              </div>
              <p v-if="detailLoading" class="status-line">{{ t('activity.loading') }}</p>
              <p v-else-if="detailError" class="p-error">{{ detailError }}</p>
              <pre v-else-if="detail?.action_log?.content" class="activity-log-pre">{{ detail.action_log.content }}</pre>
              <p v-else class="status-line">
                {{
                  selectedEntry.action_log_ref
                    ? t('activity.detail_log_empty')
                    : t('activity.detail_log_none')
                }}
              </p>
            </div>
          </div>
        </aside>
      </div>
    </div>
  </section>
</template>
