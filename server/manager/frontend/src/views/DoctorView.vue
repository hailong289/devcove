<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Message from 'primevue/message'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const { t, te, locale } = useI18n()
const router = useRouter()
const {
  data,
  phpAction,
  infraAction,
  writeDomainHostsAdmin,
  showToast,
  translateApiError,
} = useManager()

const report = ref(null)
const loading = ref(true)
const exporting = ref(false)
const actingKey = ref('')
// null, not '': the Select treats '' as no selection and renders an empty box.
const siteFilter = ref(null)

const siteOptions = computed(() => {
  const opts = [{ value: null, label: t('doctor.all_sites') }]
  for (const [key, server] of Object.entries(data.servers || {})) {
    if (server?.ENABLED === false) continue
    opts.push({
      value: key,
      label: server?.DOMAIN_NAME || server?.APP_NAME || key,
    })
  }
  return opts
})

function severityOf(status) {
  if (status === 'ok') return 'success'
  if (status === 'warn') return 'warn'
  return 'danger'
}

function scopeLabel(scope) {
  const key = `doctor.scope.${scope}`
  return te(key) ? t(key) : scope
}

function formatTime(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString(locale.value)
}

async function runDoctor() {
  loading.value = true
  try {
    const params = new URLSearchParams()
    if (siteFilter.value) params.set('site', siteFilter.value)
    const res = await apiGet(`/api/doctor${params.size ? `?${params}` : ''}`)
    report.value = res.doctor
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

async function exportReport(mode = 'download') {
  exporting.value = true
  try {
    const params = new URLSearchParams()
    if (siteFilter.value) params.set('site', siteFilter.value)
    const res = await apiGet(`/api/doctor/export${params.size ? `?${params}` : ''}`)
    const json = JSON.stringify(res.report, null, 2)
    if (mode === 'copy') {
      await navigator.clipboard.writeText(json)
      showToast('success', t('doctor.report_copied'))
      return
    }
    const blob = new Blob([json], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `devcove-doctor-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.json`
    link.click()
    URL.revokeObjectURL(url)
    showToast('success', t('doctor.report_downloaded'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    exporting.value = false
  }
}

async function applyRemedy(remedy, key) {
  if (!remedy) return
  if (remedy.type === 'open_route' && remedy.route) {
    router.push(remedy.route)
    return
  }

  const label = remedy.label_key ? t(remedy.label_key, remedy.label_params || {}) : t('doctor.apply_fix')
  const confirmed = await confirmDialog(t('doctor.remedy_confirm', { action: label }), {
    acceptLabel: label,
    rejectLabel: t('action.cancel'),
    acceptSeverity: 'primary',
  })
  if (!confirmed) return

  actingKey.value = key
  try {
    if (remedy.type === 'start_php' && remedy.service) {
      await phpAction(remedy.service, 'start')
    } else if (remedy.type === 'restart_php' && remedy.service) {
      await phpAction(remedy.service, 'restart')
    } else if (remedy.type === 'start_infra' && remedy.service) {
      await infraAction(remedy.service, 'start')
    } else if (remedy.type === 'start_nginx') {
      await apiSend('POST', '/api/nginx/actions/start', {})
      showToast('success', t('nginx.action_requested'))
    } else if (remedy.type === 'write_hosts' && remedy.domain) {
      await writeDomainHostsAdmin(remedy.domain)
    }
    await runDoctor()
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    actingKey.value = ''
  }
}

onMounted(() => runDoctor())
</script>

<template>
  <section class="panel doctor-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('doctor.title') }}</h2>
        </div>
        <div class="panel-heading-actions">
          <Select
            v-model="siteFilter"
            :options="siteOptions"
            option-label="label"
            option-value="value"
            :placeholder="t('doctor.all_sites')"
            :aria-label="t('doctor.all_sites')"
            size="small"
            @change="runDoctor"
          />
          <Button
            type="button"
            icon="pi pi-refresh"
            size="small"
            :label="t('doctor.run')"
            :loading="loading"
            @click="runDoctor"
          />
          <Button
            type="button"
            icon="pi pi-copy"
            severity="secondary"
            outlined
            size="small"
            :label="t('doctor.copy_report')"
            :loading="exporting"
            @click="exportReport('copy')"
          />
          <Button
            type="button"
            icon="pi pi-download"
            severity="secondary"
            outlined
            size="small"
            :label="t('doctor.export_report')"
            :loading="exporting"
            @click="exportReport('download')"
          />
        </div>
      </div>
    </div>

    <div class="panel-body doctor-body">
      <Message severity="info" :closable="false">
        {{ t('doctor.scope_legend') }}
      </Message>

      <p v-if="loading && !report" class="status-line">{{ t('doctor.running') }}</p>

      <template v-else-if="report">
        <div class="doctor-summary">
          <article class="doctor-stat is-ok">
            <strong>{{ report.summary.ok }}</strong>
            <span>{{ t('doctor.status_ok') }}</span>
          </article>
          <article class="doctor-stat is-warn">
            <strong>{{ report.summary.warn }}</strong>
            <span>{{ t('doctor.status_warn') }}</span>
          </article>
          <article class="doctor-stat is-error">
            <strong>{{ report.summary.error }}</strong>
            <span>{{ t('doctor.status_error') }}</span>
          </article>
          <div class="doctor-meta">
            <span>{{ t('doctor.generated_at', { time: formatTime(report.generated_at), ms: report.duration_ms }) }}</span>
          </div>
        </div>

        <div class="doctor-section">
          <h3>{{ t('doctor.section_system') }}</h3>
          <ul class="doctor-check-list">
            <li v-for="check in report.checks" :key="check.id" class="doctor-check-row">
              <div class="doctor-check-main">
                <Tag :value="t(`doctor.status_${check.status}`)" :severity="severityOf(check.status)" rounded />
                <Tag :value="scopeLabel(check.scope)" severity="secondary" rounded />
                <div>
                  <strong>{{ t(check.title_key, check.title_params || {}) }}</strong>
                  <p class="doctor-check-msg">{{ t(check.message_key, check.parameters || {}) }}</p>
                </div>
              </div>
              <Button
                v-if="check.remedy"
                type="button"
                size="small"
                outlined
                :label="t(check.remedy.label_key, check.remedy.label_params || {})"
                :loading="actingKey === check.id"
                @click="applyRemedy(check.remedy, check.id)"
              />
            </li>
          </ul>
        </div>

        <div class="doctor-section">
          <h3>{{ t('doctor.section_sites') }}</h3>
          <p v-if="report.sites.length === 0" class="status-line">{{ t('doctor.no_sites') }}</p>
          <div v-else class="doctor-site-grid">
            <article v-for="site in report.sites" :key="site.key" class="doctor-site-card">
              <header class="doctor-site-head">
                <div>
                  <strong>{{ site.domain || site.app_name }}</strong>
                  <small>{{ site.app_name }} · {{ site.php_service || 'PHP' }}</small>
                </div>
                <Tag :value="t(`doctor.status_${site.status}`)" :severity="severityOf(site.status)" rounded />
              </header>

              <p class="doctor-diagnosis">
                {{ t(site.diagnosis_key, site.diagnosis_params || {}) }}
              </p>

              <ol class="doctor-chain">
                <li v-for="step in site.chain" :key="step.id" :class="`is-${step.status}`">
                  <span class="doctor-chain-label">{{ t(`doctor.chain.${step.id}`) }}</span>
                  <code>{{ step.detail }}</code>
                  <small class="doctor-chain-scope">{{ scopeLabel(step.scope) }}</small>
                </li>
              </ol>

              <footer v-if="site.remedy" class="doctor-site-foot">
                <Button
                  type="button"
                  size="small"
                  :label="t(site.remedy.label_key, site.remedy.label_params || {})"
                  :loading="actingKey === site.key"
                  @click="applyRemedy(site.remedy, site.key)"
                />
              </footer>
            </article>
          </div>
        </div>
      </template>
    </div>
  </section>
</template>
