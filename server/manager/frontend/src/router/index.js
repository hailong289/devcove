import { createRouter, createWebHistory } from 'vue-router'
import HomeView from '../views/HomeView.vue'
import { apiGet, setCsrfToken } from '../api'
import { applySessionPayload, authState } from '../lib/authState'
import { DATA_TOOLS, DATA_TOOLS_LAST_KEY } from '../lib/dataTools'

// Home is the landing page; every other view loads on first visit.
const CronView = () => import('../views/CronView.vue')
const DomainsView = () => import('../views/DomainsView.vue')
const PhpVersionsView = () => import('../views/PhpVersionsView.vue')
const PhpControllerView = () => import('../views/PhpControllerView.vue')
const PhpVersionCatalogView = () => import('../views/PhpVersionCatalogView.vue')
const PhpVersionDetailView = () => import('../views/PhpVersionDetailView.vue')
const PhpRunView = () => import('../views/PhpRunView.vue')
const NginxView = () => import('../views/NginxView.vue')
const ApacheView = () => import('../views/ApacheView.vue')
const AccessView = () => import('../views/AccessView.vue')
const DashboardView = () => import('../views/DashboardView.vue')
const ActivityLogView = () => import('../views/ActivityLogView.vue')
const ConfigHistoryView = () => import('../views/ConfigHistoryView.vue')
const DoctorView = () => import('../views/DoctorView.vue')
const WorkspacesView = () => import('../views/WorkspacesView.vue')
const ProjectsView = () => import('../views/ProjectsView.vue')
const ProjectWizardView = () => import('../views/ProjectWizardView.vue')
const MailView = () => import('../views/MailView.vue')
const ServicesView = () => import('../views/ServicesView.vue')
const LabsView = () => import('../views/LabsView.vue')
const LabDetailView = () => import('../views/LabDetailView.vue')
const ComposeYamlView = () => import('../views/ComposeYamlView.vue')
const PhpComposeYamlView = () => import('../views/PhpComposeYamlView.vue')
const ComposerView = () => import('../views/ComposerView.vue')
const ServiceLogsView = () => import('../views/ServiceLogsView.vue')
const SourceLogsView = () => import('../views/SourceLogsView.vue')
const SupervisorView = () => import('../views/SupervisorView.vue')
const TerminalView = () => import('../views/TerminalView.vue')
const SiteEnvView = () => import('../views/SiteEnvView.vue')
const DataToolsView = () => import('../views/DataToolsView.vue')

const BASE = '/server-manage/'

const router = createRouter({
  history: createWebHistory(BASE),
  routes: [
    {
      path: '/',
      name: 'home',
      component: HomeView,
      meta: { titleKey: 'nav.home', manager: true },
    },
    {
      path: '/terminal/:serverKey',
      name: 'terminal',
      component: TerminalView,
      meta: { titleKey: 'terminal.page_title', manager: true },
    },
    {
      path: '/sites/:serverKey/env',
      name: 'site-env',
      component: SiteEnvView,
      meta: { titleKey: 'site_tools.title', manager: true },
    },
    {
      path: '/domains',
      name: 'domains',
      component: DomainsView,
      meta: { titleKey: 'nav.domains', manager: true },
    },
    {
      path: '/logs/:serverKey?',
      name: 'logs',
      component: SourceLogsView,
      meta: { titleKey: 'nav.logs', manager: true },
    },
    {
      path: '/source-logs/:serverKey',
      redirect: (to) => ({ name: 'logs', params: { serverKey: to.params.serverKey } }),
    },
    {
      path: '/cron',
      name: 'cron',
      component: CronView,
      meta: { titleKey: 'nav.cron', manager: true },
    },
    {
      path: '/nginx',
      name: 'nginx',
      component: NginxView,
      meta: { titleKey: 'nav.nginx', manager: true },
    },
    {
      path: '/apache',
      name: 'apache',
      component: ApacheView,
      meta: { titleKey: 'apache.title', manager: true },
    },
    {
      path: '/dashboard',
      name: 'dashboard',
      component: DashboardView,
      meta: { titleKey: 'dashboard.title', manager: true },
    },
    {
      path: '/activity',
      name: 'activity',
      component: ActivityLogView,
      meta: { titleKey: 'activity.title', manager: true },
    },
    {
      path: '/config-history',
      name: 'config-history',
      component: ConfigHistoryView,
      meta: { titleKey: 'config_history.title', manager: true },
    },
    {
      path: '/doctor',
      name: 'doctor',
      component: DoctorView,
      meta: { titleKey: 'doctor.title', manager: true },
    },
    {
      path: '/workspaces',
      name: 'workspaces',
      component: WorkspacesView,
      meta: { titleKey: 'workspaces.title', manager: true },
    },
    {
      path: '/projects',
      name: 'projects',
      component: ProjectsView,
      meta: { titleKey: 'projects.title', manager: true },
    },
    {
      path: '/wizard',
      name: 'project-wizard',
      component: ProjectWizardView,
      meta: { titleKey: 'wizard.title', manager: true },
    },
    {
      path: '/mail',
      name: 'mail',
      component: MailView,
      meta: { titleKey: 'mail.title', manager: true },
    },
    {
      path: '/web-access',
      name: 'web-access',
      component: AccessView,
      meta: { titleKey: 'access.title', manager: true },
    },
    {
      path: '/php-controller',
      name: 'php-controller',
      component: PhpControllerView,
      meta: { titleKey: 'nav.php_controller', manager: true },
    },
    {
      path: '/services',
      name: 'services',
      component: ServicesView,
      meta: { titleKey: 'nav.services', manager: true },
    },
    {
      path: '/labs',
      name: 'labs',
      component: LabsView,
      meta: { titleKey: 'nav.labs', manager: true },
    },
    {
      path: '/labs/:id',
      name: 'lab-detail',
      component: LabDetailView,
      meta: { titleKey: 'nav.labs', manager: true },
    },
    {
      path: '/services/compose',
      name: 'compose-yaml',
      component: ComposeYamlView,
      meta: { titleKey: 'services.manage_compose_yaml', manager: true },
    },
    {
      path: '/services/compose-files/:name/logs',
      name: 'compose-file-logs',
      component: ServiceLogsView,
      meta: { titleKey: 'services.logs_page_title', manager: true, logsKind: 'compose' },
    },
    {
      path: '/services/:service/logs',
      name: 'service-logs',
      component: ServiceLogsView,
      meta: { titleKey: 'services.logs_page_title', manager: true, logsKind: 'infra' },
    },
    {
      path: '/php-versions',
      name: 'php-versions',
      component: PhpVersionsView,
      meta: { titleKey: 'nav.php_versions', manager: true },
    },
    {
      path: '/php-versions/compose',
      name: 'php-compose-yaml',
      component: PhpComposeYamlView,
      meta: { titleKey: 'php_controller.manage_yaml', manager: true },
    },
    {
      path: '/php-versions/composer',
      name: 'php-composer',
      component: ComposerView,
      meta: { titleKey: 'composer.title', manager: true },
    },
    {
      path: '/php-versions/catalog',
      name: 'php-version-catalog',
      component: PhpVersionCatalogView,
      meta: { titleKey: 'nav.php_catalog', manager: true },
    },
    {
      path: '/php-versions/:service/supervisor',
      name: 'php-version-supervisor',
      component: SupervisorView,
      meta: { titleKey: 'supervisor.title', manager: true },
    },
    {
      path: '/php-versions/:service/run',
      name: 'php-version-run',
      component: PhpRunView,
      meta: { titleKey: 'php_controller.run_page_title', manager: true },
    },
    {
      path: '/php-versions/:service/logs',
      name: 'php-version-logs',
      component: ServiceLogsView,
      meta: { titleKey: 'php_controller.logs_page_title', manager: true, logsKind: 'php' },
    },
    {
      path: '/php-versions/:service',
      name: 'php-version-detail',
      component: PhpVersionDetailView,
      meta: { titleKey: 'nav.php_versions', manager: true },
    },
    {
      path: '/tools',
      redirect: () => {
        let last = ''
        try {
          last = localStorage.getItem(DATA_TOOLS_LAST_KEY) || ''
        } catch (_) {}
        return `/tools/${DATA_TOOLS.some((item) => item.id === last) ? last : DATA_TOOLS[0].id}`
      },
    },
    {
      path: '/tools/:tool',
      name: 'data-tool',
      component: DataToolsView,
      meta: { titleKey: 'nav.data_tools', manager: true },
    },
    {
      path: '/supervisor',
      redirect: '/php-versions',
    },
    {
      path: '/compose',
      redirect: '/services/compose',
    },
    {
      path: '/:pathMatch(.*)*',
      redirect: '/',
    },
  ],
})

async function ensureSession() {
  if (authState.ready) return
  const session = await apiGet('/api/session')
  if (session.csrf_token) setCsrfToken(session.csrf_token)
  applySessionPayload(session)
}

router.beforeEach(async (to) => {
  try {
    await ensureSession()
  } catch (_) {
    applySessionPayload({})
  }

  return true
})

const CHUNK_RELOAD_KEY = 'devcove.chunk_reload_at'

function reloadForStaleChunk(targetPath = '') {
  try {
    const last = Number(sessionStorage.getItem(CHUNK_RELOAD_KEY) || 0)
    if (Date.now() - last < 10_000) return
    sessionStorage.setItem(CHUNK_RELOAD_KEY, String(Date.now()))
  } catch (_) {}
  if (targetPath) {
    window.location.assign(targetPath)
  } else {
    window.location.reload()
  }
}

router.onError((error, to) => {
  const msg = String(error?.message || error || '')
  if (/Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(msg)) {
    const dest = to?.fullPath ? `${BASE}${to.fullPath === '/' ? '' : to.fullPath}` : ''
    reloadForStaleChunk(dest)
  }
})

if (typeof window !== 'undefined') {
  window.addEventListener('vite:preloadError', (event) => {
    event.preventDefault()
    reloadForStaleChunk()
  })
}

export default router

export { BASE as MANAGE_BASE }
