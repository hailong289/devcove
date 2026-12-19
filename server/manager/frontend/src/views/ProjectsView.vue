<script setup>
import { computed, onActivated, onDeactivated, onMounted, onUnmounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Checkbox from 'primevue/checkbox'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'

const { t, locale } = useI18n()
const router = useRouter()
const { data, applyBootstrap, showToast, translateApiError, siteUrl } = useManager()

const projects = ref([])
const sourceRoot = ref('')
const displaySourceRoot = computed(() => sourceRoot.value || data.source_dir || './server/source')
const loading = ref(true)
const measuringFolders = ref(new Set())
const searchQuery = ref('')
const statusFilter = ref('all')
let sizeAbortController = null

const deleteDialogOpen = ref(false)
const deletingProject = ref(null)
const deletingBusy = ref(false)
const deleteConfirmName = ref('')
const deleteOpts = ref({
  delete_files: true,
  delete_sites: true,
  delete_workers: true,
})

const FRAMEWORK_LABELS = {
  laravel: 'Laravel',
  symfony: 'Symfony',
  wordpress: 'WordPress',
  codeigniter: 'CodeIgniter',
  cakephp: 'CakePHP',
  drupal: 'Drupal',
  magento: 'Magento',
  yii: 'Yii',
  plain: 'PHP',
  php: 'PHP',
}

function frameworkLabel(fw) {
  return FRAMEWORK_LABELS[String(fw || '').toLowerCase()] || fw || 'PHP'
}

function formatBytes(bytes, estimated = false) {
  if (bytes === null || bytes === undefined) return '—'
  const n = Number(bytes)
  if (!Number.isFinite(n) || n < 0) return '—'
  const prefix = estimated ? '~' : ''
  if (n < 1024) return `${prefix}${n} B`
  if (n < 1024 * 1024) return `${prefix}${(n / 1024).toFixed(1)} KB`
  if (n < 1024 * 1024 * 1024) return `${prefix}${(n / (1024 * 1024)).toFixed(1)} MB`
  return `${prefix}${(n / (1024 * 1024 * 1024)).toFixed(2)} GB`
}

function projectSizeLabel(proj) {
  if (proj.size_bytes === null || proj.size_bytes === undefined) {
    return measuringFolders.value.has(proj.folder) ? '…' : '—'
  }
  return formatBytes(proj.size_bytes, proj.size_estimated)
}

function formatTime(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString(locale.value)
}

function phpLabelFromContainer(container) {
  if (!container) return ''
  const match = Object.values(data.php_controllers?.targets || {}).find((tgt) => tgt?.container === container)
  return match?.label || container.replace(/_container$/, '')
}

function siteHref(site) {
  if (!site?.domain_name) return ''
  const srv = site.key ? data.servers?.[site.key] : null
  return siteUrl(site.domain_name, site.ssl_enabled === true, srv || { WEB_SERVER: site.web_server })
}

const kpi = computed(() => {
  let linked = 0
  let orphan = 0
  let totalBytes = 0
  let measuredCount = 0
  let anyEstimated = false
  for (const proj of projects.value) {
    if (proj.orphan) orphan += 1
    else linked += 1
    if (proj.size_bytes !== null && proj.size_bytes !== undefined) {
      totalBytes += Number(proj.size_bytes)
      measuredCount += 1
    }
    if (proj.size_estimated) anyEstimated = true
  }
  const stillMeasuring = measuringFolders.value.size > 0
  const allMissing = projects.value.length > 0 && measuredCount === 0
  return {
    total: projects.value.length,
    linked,
    orphan,
    totalSize: allMissing ? (stillMeasuring ? '…' : '—') : formatBytes(totalBytes, anyEstimated || stillMeasuring),
    measuringSizes: stillMeasuring,
  }
})

const filterOptions = computed(() => [
  { key: 'all', label: t('projects.filter_all'), count: kpi.value.total, tone: 'is-all' },
  { key: 'linked', label: t('projects.filter_linked'), count: kpi.value.linked, tone: 'is-ok' },
  { key: 'orphan', label: t('projects.filter_orphan'), count: kpi.value.orphan, tone: 'is-warn' },
])

const filteredProjects = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return projects.value.filter((proj) => {
    if (statusFilter.value === 'linked' && proj.orphan) return false
    if (statusFilter.value === 'orphan' && !proj.orphan) return false
    if (!q) return true
    const haystack = [
      proj.folder,
      proj.framework,
      ...(proj.sites || []).map((s) => `${s.domain_name} ${s.app_name}`),
      ...(proj.workspaces || []),
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()
    return haystack.includes(q)
  })
})

const hasActiveFilter = computed(() => searchQuery.value.trim() !== '' || statusFilter.value !== 'all')

function clearFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
}

const canSubmitDelete = computed(() => {
  const proj = deletingProject.value
  if (!proj || deletingBusy.value) return false
  if (deleteConfirmName.value.trim() !== proj.folder) return false
  const hasFiles = deleteOpts.value.delete_files
  const hasSites = proj.sites?.length > 0 && deleteOpts.value.delete_sites
  const hasWorkers = proj.workers?.length > 0 && deleteOpts.value.delete_workers
  return Boolean(hasFiles || hasSites || hasWorkers)
})

function abortSizeHydration() {
  if (sizeAbortController) {
    sizeAbortController.abort()
    sizeAbortController = null
  }
  if (measuringFolders.value.size > 0) {
    measuringFolders.value = new Set()
  }
}

async function hydrateSizes({ force = false } = {}) {
  abortSizeHydration()
  const targets = projects.value
    .filter((proj) => force || proj.size_bytes === null || proj.size_bytes === undefined || proj.size_stale)
    .map((proj) => proj.folder)
  if (targets.length === 0) return

  const controller = new AbortController()
  sizeAbortController = controller
  measuringFolders.value = new Set(targets)
  let cursor = 0

  async function worker() {
    while (cursor < targets.length && !controller.signal.aborted) {
      const folder = targets[cursor++]
      try {
        const qs = force ? '?force=1' : ''
        const res = await apiGet(`/api/projects/${encodeURIComponent(folder)}/size${qs}`, {
          signal: controller.signal,
        })
        if (controller.signal.aborted) return
        const idx = projects.value.findIndex((p) => p.folder === folder)
        if (idx !== -1) {
          projects.value[idx] = {
            ...projects.value[idx],
            size_bytes: res.size_bytes,
            size_estimated: Boolean(res.size_estimated),
            size_stale: false,
          }
          if (deletingProject.value?.folder === folder) {
            deletingProject.value = projects.value[idx]
          }
        }
      } catch {
        // Ignore aborted or transient single-folder size errors; the list stays usable.
      } finally {
        const next = new Set(measuringFolders.value)
        next.delete(folder)
        measuringFolders.value = next
      }
    }
  }

  const concurrency = Math.min(2, targets.length)
  await Promise.all(Array.from({ length: concurrency }, () => worker()))
}

async function load({ silent = false, forceSizes = false } = {}) {
  if (!silent) loading.value = true
  try {
    const res = await apiGet('/api/projects')
    projects.value = res.projects || []
    if (res.source_root) sourceRoot.value = res.source_root
    loading.value = false
    hydrateSizes({ force: forceSizes })
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
    loading.value = false
  }
}

function openDelete(proj) {
  deletingProject.value = proj
  deleteConfirmName.value = ''
  deleteOpts.value = {
    delete_files: true,
    delete_sites: (proj.sites?.length || 0) > 0,
    delete_workers: (proj.workers?.length || 0) > 0,
  }
  deleteDialogOpen.value = true
}

async function submitDelete() {
  const proj = deletingProject.value
  if (!proj || !canSubmitDelete.value) return
  deletingBusy.value = true
  try {
    const res = await apiSend(
      'DELETE',
      `/api/projects/${encodeURIComponent(proj.folder)}`,
      {
        confirm_name: deleteConfirmName.value.trim(),
        delete_files: deleteOpts.value.delete_files,
        delete_sites: (proj.sites?.length || 0) > 0 && deleteOpts.value.delete_sites,
        delete_workers: (proj.workers?.length || 0) > 0 && deleteOpts.value.delete_workers,
      },
      { timeout: 120000 },
    )
    projects.value = res.projects || []
    if (res.source_root) sourceRoot.value = res.source_root
    if (res.bootstrap) applyBootstrap(res.bootstrap)
    deleteDialogOpen.value = false
    deletingProject.value = null
    showToast('success', t(res.message_key || 'projects.deleted', res.message_parameters || { folder: proj.folder }))
    hydrateSizes({ force: false })
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    deletingBusy.value = false
  }
}

function attachSite(proj) {
  router.push({ name: 'home', query: { attach_folder: proj.folder } })
}

function openTerminal(site) {
  if (!site?.key) return
  router.push({ name: 'terminal', params: { serverKey: site.key } })
}

function openEnv(site) {
  if (!site?.key) return
  router.push({ name: 'site-env', params: { serverKey: site.key } })
}

onMounted(() => load())
onActivated(() => load({ silent: true }))
onDeactivated(() => abortSizeHydration())
onUnmounted(() => abortSizeHydration())
</script>

<template>
  <section class="panel projects-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <div class="projects-title-row">
            <h2>{{ t('projects.title') }}</h2>
            <Tag :value="displaySourceRoot" severity="secondary" rounded />
          </div>
          <p class="workspaces-subtitle">{{ t('projects.subtitle', { root: displaySourceRoot }) }}</p>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            icon="pi pi-refresh"
            severity="secondary"
            outlined
            size="small"
            :label="t('activity.refresh')"
            :loading="loading"
            @click="load({ forceSizes: true })"
          />
          <Button
            type="button"
            icon="pi pi-sparkles"
            size="small"
            :label="t('projects.new_wizard')"
            @click="router.push({ name: 'project-wizard' })"
          />
        </div>
      </div>
    </div>

    <div class="panel-body workspaces-body">
      <div v-if="projects.length > 0" class="workspaces-kpi-grid">
        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('projects.kpi_total') }}</span>
            <strong class="home-kpi-value">{{ kpi.total }}</strong>
          </div>
          <span class="home-kpi-icon is-primary" aria-hidden="true">
            <i class="pi pi-folder" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('projects.kpi_linked') }}</span>
            <strong class="home-kpi-value">{{ kpi.linked }} / {{ kpi.total }}</strong>
          </div>
          <span class="home-kpi-icon is-ok" aria-hidden="true">
            <i class="pi pi-globe" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('projects.kpi_orphan') }}</span>
            <strong class="home-kpi-value">{{ kpi.orphan }}</strong>
          </div>
          <span class="home-kpi-icon" :class="kpi.orphan > 0 ? 'is-warn' : 'is-ok'" aria-hidden="true">
            <i :class="['pi', kpi.orphan > 0 ? 'pi-exclamation-triangle' : 'pi-check-circle']" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('projects.kpi_size') }}</span>
            <strong class="home-kpi-value is-mono">{{ kpi.totalSize }}</strong>
          </div>
          <span class="home-kpi-icon is-primary" aria-hidden="true">
            <i class="pi pi-database" />
          </span>
        </div>
      </div>

      <div v-if="projects.length > 0" class="workspaces-toolbar">
        <div class="workspaces-search">
          <i class="pi pi-search workspaces-search-icon" aria-hidden="true" />
          <InputText
            v-model="searchQuery"
            :placeholder="t('projects.search_placeholder')"
            size="small"
            fluid
          />
          <Button
            v-if="searchQuery"
            type="button"
            icon="pi pi-times"
            severity="secondary"
            text
            rounded
            size="small"
            class="workspaces-search-clear"
            :aria-label="t('projects.clear_filters')"
            @click="searchQuery = ''"
          />
        </div>

        <div class="workspaces-filters" role="group" :aria-label="t('projects.title')">
          <button
            v-for="opt in filterOptions"
            :key="opt.key"
            type="button"
            class="home-site-filter"
            :class="opt.tone"
            :aria-pressed="statusFilter === opt.key"
            @click="statusFilter = opt.key"
          >
            <span class="home-site-filter-dot" aria-hidden="true" />
            <span>{{ opt.label }}</span>
            <span class="home-site-filter-count">{{ opt.count }}</span>
          </button>
        </div>
      </div>

      <div v-if="loading && projects.length === 0" class="workspace-grid" aria-busy="true">
        <div v-for="n in 2" :key="n" class="workspace-card workspace-card-skeleton">
          <div class="workspace-skel-line is-title" />
          <div class="workspace-skel-line is-sub" />
          <div class="workspace-skel-row" />
          <div class="workspace-skel-row" />
        </div>
      </div>

      <div v-else-if="projects.length === 0" class="home-empty-state workspace-empty-state">
        <span class="home-empty-icon" aria-hidden="true">
          <i class="pi pi-folder-open" />
        </span>
        <h3>{{ t('projects.empty_title') }}</h3>
        <p>{{ t('projects.empty', { root: displaySourceRoot }) }}</p>
        <div class="home-empty-actions">
          <Button
            type="button"
            icon="pi pi-sparkles"
            :label="t('projects.new_wizard')"
            @click="router.push({ name: 'project-wizard' })"
          />
        </div>
      </div>

      <div v-else-if="filteredProjects.length === 0" class="home-empty-state workspace-empty-state">
        <span class="home-empty-icon" aria-hidden="true">
          <i class="pi pi-filter-slash" />
        </span>
        <h3>{{ t('projects.no_match') }}</h3>
        <div v-if="hasActiveFilter" class="home-empty-actions">
          <Button
            type="button"
            severity="secondary"
            outlined
            size="small"
            icon="pi pi-times"
            :label="t('projects.clear_filters')"
            @click="clearFilters"
          />
        </div>
      </div>

      <div v-else class="workspace-grid">
        <Card
          v-for="proj in filteredProjects"
          :key="proj.folder"
          class="wizard-card project-card"
          :class="proj.orphan ? 'is-orphan' : 'is-linked'"
        >
          <template #content>
            <div class="project-card-inner">
              <header class="workspace-card-head">
                <div class="workspace-card-title">
                  <div class="project-name-row">
                    <h3 class="project-folder-name">{{ proj.folder }}</h3>
                    <Tag :value="frameworkLabel(proj.framework)" severity="secondary" rounded />
                    <Tag v-if="proj.has_env" value=".env" severity="secondary" />
                    <Tag v-if="proj.has_git" value="git" severity="secondary" />
                  </div>
                  <code class="project-rel-path">{{ proj.path }}</code>
                </div>
                <Tag
                  :value="
                    proj.orphan
                      ? t('projects.status_orphan')
                      : proj.sites.length > 1
                        ? t('projects.status_shared', { count: proj.sites.length })
                        : t('projects.status_linked')
                  "
                  :severity="proj.orphan ? 'warn' : 'success'"
                  rounded
                />
              </header>

              <div v-if="proj.sites?.length" class="workspace-sites">
                <a
                  v-for="site in proj.sites"
                  :key="site.key"
                  class="workspace-chip"
                  :href="siteHref(site) || undefined"
                  target="_blank"
                  rel="noreferrer"
                >
                  <i
                    :class="['pi', site.ssl_enabled ? 'pi-lock' : 'pi-globe', 'workspace-chip-lead']"
                    aria-hidden="true"
                  />
                  <span>{{ site.domain_name || site.app_name || site.key }}</span>
                  <small v-if="phpLabelFromContainer(site.php_container)" class="project-site-php">
                    · {{ phpLabelFromContainer(site.php_container) }}
                  </small>
                  <i v-if="siteHref(site)" class="pi pi-external-link workspace-chip-ext" aria-hidden="true" />
                </a>
              </div>
              <p v-else class="workspace-desc">{{ t('projects.orphan_hint') }}</p>

              <div class="project-meta-row">
                <span>
                  {{ t('projects.size_label') }}:
                  <strong>{{ projectSizeLabel(proj) }}</strong>
                </span>
                <span v-if="proj.updated_at">
                  {{ t('projects.updated_label') }}: {{ formatTime(proj.updated_at) }}
                </span>
                <span v-if="proj.workspaces?.length">
                  {{ t('projects.workspace_label') }}: <strong>{{ proj.workspaces.join(', ') }}</strong>
                </span>
              </div>

              <footer class="workspace-card-actions">
                <div class="workspace-card-actions-primary">
                  <Button
                    v-if="proj.orphan"
                    type="button"
                    size="small"
                    icon="pi pi-plus"
                    :label="t('projects.attach_site')"
                    @click="attachSite(proj)"
                  />
                  <template v-else>
                    <Button
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      icon="pi pi-desktop"
                      :label="t('palette.terminal')"
                      @click="openTerminal(proj.sites[0])"
                    />
                    <Button
                      v-if="proj.has_env"
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      icon="pi pi-file-edit"
                      :label="t('projects.edit_env')"
                      @click="openEnv(proj.sites[0])"
                    />
                  </template>
                </div>
                <Button
                  type="button"
                  size="small"
                  severity="danger"
                  outlined
                  icon="pi pi-trash"
                  :label="t('projects.delete_btn')"
                  @click="openDelete(proj)"
                />
              </footer>
            </div>
          </template>
        </Card>
      </div>
    </div>

    <Dialog
      v-model:visible="deleteDialogOpen"
      modal
      dismissable-mask
      :closable="!deletingBusy"
      :header="deletingProject ? t('projects.delete_title', { folder: deletingProject.folder }) : ''"
      :style="{ width: 'min(540px, 95vw)' }"
    >
      <div v-if="deletingProject" class="project-delete-form">
        <Message severity="error" :closable="false">
          <strong>{{ t('projects.delete_warning_title') }}</strong>
          <div class="project-delete-msg-sub">
            {{
              t('projects.delete_warning_desc', {
                path: deletingProject.path,
                size: formatBytes(deletingProject.size_bytes, deletingProject.size_estimated),
              })
            }}
          </div>
        </Message>

        <Message v-if="deletingProject.sites?.length > 1" severity="warn" :closable="false">
          <strong>{{ t('projects.delete_shared_title') }}</strong>
          <div class="project-delete-msg-sub">
            {{
              t('projects.delete_shared_desc', {
                count: deletingProject.sites.length,
                list: deletingProject.sites.map((s) => s.domain_name || s.app_name || s.key).join(', '),
              })
            }}
          </div>
        </Message>

        <div class="project-delete-options">
          <span class="wizard-section-label">{{ t('projects.delete_select_label') }}</span>

          <label class="project-delete-opt">
            <Checkbox v-model="deleteOpts.delete_files" binary />
            <span>
              <strong>{{ t('projects.delete_opt_files') }}</strong>
              <code>{{ deletingProject.path }}</code>
            </span>
          </label>

          <label v-if="deletingProject.sites?.length" class="project-delete-opt">
            <Checkbox v-model="deleteOpts.delete_sites" binary />
            <span>
              <strong>{{ t('projects.delete_opt_sites') }}</strong>
              <small>{{ deletingProject.sites.map((s) => s.domain_name || s.app_name || s.key).join(', ') }}</small>
            </span>
          </label>

          <label v-if="deletingProject.workers?.length" class="project-delete-opt">
            <Checkbox v-model="deleteOpts.delete_workers" binary />
            <span>
              <strong>{{ t('projects.delete_opt_workers') }}</strong>
              <code>{{ deletingProject.workers.map((w) => `${w.service}/${w.file}`).join(', ') }}</code>
            </span>
          </label>
        </div>

        <label class="workspace-field">
          <span>{{ t('projects.delete_confirm_label', { folder: deletingProject.folder }) }}</span>
          <InputText
            v-model="deleteConfirmName"
            :placeholder="deletingProject.folder"
            autocomplete="off"
            fluid
            @keydown.enter.prevent="submitDelete"
          />
        </label>
      </div>

      <template #footer>
        <Button
          type="button"
          severity="secondary"
          outlined
          :label="t('action.cancel')"
          :disabled="deletingBusy"
          @click="deleteDialogOpen = false"
        />
        <Button
          type="button"
          severity="danger"
          icon="pi pi-trash"
          :label="t('projects.delete_submit')"
          :loading="deletingBusy"
          :disabled="!canSubmitDelete"
          @click="submitDelete"
        />
      </template>
    </Dialog>
  </section>
</template>
