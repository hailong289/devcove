<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import ProgressBar from 'primevue/progressbar'
import ProgressSpinner from 'primevue/progressspinner'
import Tag from 'primevue/tag'
import { useManager } from '../composables/useManager'
import { highlightLog } from '../lib/logHighlight'
import { PROGRESS_PHASES, parseProgress } from '../lib/pullProgress'

const { t } = useI18n()
const { pullProgress, dismissPullProgress, restorePullProgress, stateLabel } = useManager()

const logEl = ref(null)
const expanded = ref(false)
const now = ref(Date.now())
let clock = null

const dialogVisible = computed({
  get: () => !!(pullProgress.value && !pullProgress.value.dismissed && !pullProgress.value.minimized),
  set: (value) => {
    if (!value) dismissPullProgress()
  },
})

const pillVisible = computed(() => !!(pullProgress.value && !pullProgress.value.dismissed && pullProgress.value.minimized))

const title = computed(() => {
  const job = pullProgress.value
  if (!job) return ''
  if (job.action === 'pull-recreate') {
    return t('progress.pull_recreate_title', { service: job.label })
  }
  if (job.action === 'recreate') {
    return t('progress.recreate_title', { service: job.label })
  }
  if (job.action === 'install-ext') {
    return t('progress.ext_install_title', { service: job.label, extension: job.extension || '' })
  }
  if (job.action === 'uninstall-ext') {
    return t('progress.ext_uninstall_title', { service: job.label, extension: job.extension || '' })
  }
  return t('progress.pull_create_title', { service: job.label })
})

const stateClass = computed(() => {
  const state = pullProgress.value?.state
  if (state === 'busy') return 'is-busy'
  if (state === 'error' || pullProgress.value?.failed) return 'is-error'
  if (state === 'running' || state === 'stopped' || state === 'not_created') return 'is-done'
  return ''
})

const panelClass = computed(() => [stateClass.value, expanded.value ? 'is-expanded' : ''])

const dialogStyle = computed(() => ({
  width: expanded.value
    ? 'min(40rem, calc(100vw - 1.75rem))'
    : 'min(22rem, calc(100vw - 1.75rem))',
}))

const bodyText = computed(() => {
  const job = pullProgress.value
  if (!job) return ''
  if (job.content) return job.content
  if (job.loading || job.state === 'busy') return t('progress.waiting')
  return t('progress.empty')
})

const isBusy = computed(() => pullProgress.value?.state === 'busy')

// Closing only minimizes while something is still polling the job.
const closeMinimizes = computed(() => isBusy.value && !pullProgress.value?.timedOut)

const progress = computed(() => parseProgress(pullProgress.value?.content))

const barValue = computed(() => {
  if (!isBusy.value && stateClass.value !== 'is-error') return 100
  return progress.value.percent ?? 0
})

const indeterminate = computed(() => isBusy.value && progress.value.percent === null)

const phaseText = computed(() => {
  if (!isBusy.value) return stateClass.value === 'is-error' ? t('progress.ext_failed') : t('progress.phase_done')
  const { phase, step, total } = progress.value
  if (!phase) return t('progress.phase_running')
  const label = t(`progress.phase_${phase}`)
  return phase === 'build' && total ? `${label} (${step}/${total})` : label
})

const phaseChips = computed(() => {
  if (progress.value.percent === null) return []
  const current = isBusy.value ? PROGRESS_PHASES.indexOf(progress.value.phase) : PROGRESS_PHASES.length
  return PROGRESS_PHASES.map((key, index) => ({
    key,
    label: t(`progress.phase_${key}`),
    status: index < current ? 'done' : index === current ? 'active' : 'todo',
  }))
})

const elapsed = computed(() => {
  const job = pullProgress.value
  if (!job?.startedAt) return ''
  const seconds = Math.max(0, Math.floor(((job.finishedAt ?? now.value) - job.startedAt) / 1000))
  return `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`
})

const logHtml = computed(() => highlightLog(bodyText.value))

const extensionJob = computed(() => {
  const action = pullProgress.value?.action
  return action === 'install-ext' || action === 'uninstall-ext'
})

const jobStateLabel = computed(() => {
  const job = pullProgress.value
  if (!job?.state) return ''
  if (extensionJob.value && job.state !== 'busy') {
    return t(job.failed || job.state === 'error' ? 'progress.ext_failed' : 'progress.ext_done')
  }
  return stateLabel(job.state)
})

const jobStateSeverity = computed(() => {
  const job = pullProgress.value
  if (!job?.state) return 'contrast'
  if (extensionJob.value && job.state !== 'busy') {
    return job.failed || job.state === 'error' ? 'danger' : 'success'
  }
  return stateSeverity(job.state)
})

function stateSeverity(state) {
  if (state === 'running') return 'success'
  if (state === 'stopped') return 'secondary'
  if (state === 'error') return 'danger'
  if (state === 'busy') return 'info'
  return 'contrast'
}

function scrollLogToEnd() {
  nextTick(() => {
    const el = logEl.value
    if (el) el.scrollTop = el.scrollHeight
  })
}

function toggleExpanded() {
  expanded.value = !expanded.value
  scrollLogToEnd()
}

watch(dialogVisible, (visible) => {
  if (!visible) expanded.value = false
})

watch(() => pullProgress.value?.content, scrollLogToEnd)

watch(
  closeMinimizes,
  (busy) => {
    clearInterval(clock)
    clock = null
    if (!busy) return
    now.value = Date.now()
    clock = setInterval(() => {
      now.value = Date.now()
    }, 1000)
  },
  { immediate: true },
)

onBeforeUnmount(() => clearInterval(clock))
</script>

<template>
  <Dialog
    v-model:visible="dialogVisible"
    class="pull-progress-dialog"
    :class="panelClass"
    :modal="false"
    position="bottomright"
    :draggable="true"
    :dismissable-mask="false"
    :close-on-escape="true"
    :style="dialogStyle"
    :pt="{
      root: { 'data-tour': 'pull-progress-panel', role: 'status', 'aria-live': 'polite' },
    }"
  >
    <template #header>
      <div class="pull-progress-title-wrap">
        <ProgressSpinner
          v-if="isBusy"
          class="pull-progress-spinner"
          stroke-width="8"
          aria-hidden="true"
        />
        <span class="pull-progress-title">{{ title }}</span>
        <Tag
          v-if="pullProgress?.state"
          class="pull-progress-state"
          :value="jobStateLabel"
          :severity="jobStateSeverity"
          rounded
        />
        <span v-if="elapsed" class="pull-progress-elapsed">⏱ {{ elapsed }}</span>
      </div>
    </template>

    <template #closebutton="{ closeCallback }">
      <Button
        type="button"
        class="pull-progress-expand"
        :icon="expanded ? 'pi pi-window-minimize' : 'pi pi-window-maximize'"
        severity="secondary"
        text
        rounded
        :aria-label="expanded ? t('progress.collapse') : t('progress.expand')"
        :title="expanded ? t('progress.collapse') : t('progress.expand')"
        @click="toggleExpanded"
      />
      <Button
        type="button"
        :icon="closeMinimizes ? 'pi pi-minus' : 'pi pi-times'"
        severity="secondary"
        text
        rounded
        :aria-label="closeMinimizes ? t('progress.minimize') : t('progress.dismiss')"
        :title="closeMinimizes ? t('progress.minimize') : t('progress.dismiss')"
        @click="closeCallback"
      />
    </template>

    <div class="pull-progress-summary">
      <div class="pull-progress-phase">{{ phaseText }}</div>
      <ProgressBar
        class="pull-progress-bar"
        :mode="indeterminate ? 'indeterminate' : 'determinate'"
        :value="barValue"
        :show-value="!indeterminate"
      />
      <ol v-if="phaseChips.length" class="pull-progress-phases">
        <li v-for="chip in phaseChips" :key="chip.key" :class="`is-${chip.status}`">
          <i
            :class="
              chip.status === 'done' ? 'pi pi-check' : chip.status === 'active' ? 'pi pi-spin pi-spinner' : 'pi pi-circle'
            "
            aria-hidden="true"
          />
          {{ chip.label }}
        </li>
      </ol>
    </div>

    <!-- eslint-disable-next-line vue/no-v-html -- highlightLog escapes the log text -->
    <pre v-if="expanded" ref="logEl" class="pull-progress-log" v-html="logHtml" />
  </Dialog>

  <div v-if="pillVisible" class="pull-progress-pill" :class="stateClass" role="status" aria-live="polite">
    <button type="button" class="pull-progress-pill-main" :title="t('progress.restore')" @click="restorePullProgress">
      <i
        :class="isBusy ? 'pi pi-spin pi-spinner' : stateClass === 'is-error' ? 'pi pi-times-circle' : 'pi pi-check-circle'"
        aria-hidden="true"
      />
      <span class="pull-progress-pill-label">{{ pullProgress.label }} · {{ phaseText }}</span>
      <span class="pull-progress-pill-time">{{ elapsed }}</span>
      <ProgressBar
        class="pull-progress-pill-bar"
        :mode="indeterminate ? 'indeterminate' : 'determinate'"
        :value="barValue"
        :show-value="false"
      />
    </button>
    <Button
      v-if="!closeMinimizes"
      type="button"
      icon="pi pi-times"
      severity="secondary"
      text
      rounded
      size="small"
      :aria-label="t('progress.dismiss')"
      @click="dismissPullProgress"
    />
  </div>
</template>
