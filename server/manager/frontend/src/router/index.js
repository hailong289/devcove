import { createRouter, createWebHistory } from 'vue-router'
import CronView from '../views/CronView.vue'
import DomainsView from '../views/DomainsView.vue'
import HomeView from '../views/HomeView.vue'
import PhpVersionsView from '../views/PhpVersionsView.vue'
import PhpControllerView from '../views/PhpControllerView.vue'
import PhpVersionCatalogView from '../views/PhpVersionCatalogView.vue'
import PhpVersionDetailView from '../views/PhpVersionDetailView.vue'
import PhpRunView from '../views/PhpRunView.vue'
import NginxView from '../views/NginxView.vue'
import ApacheView from '../views/ApacheView.vue'
import AccessView from '../views/AccessView.vue'
import DashboardView from '../views/DashboardView.vue'
import ServicesView from '../views/ServicesView.vue'
import ComposeYamlView from '../views/ComposeYamlView.vue'
import PhpComposeYamlView from '../views/PhpComposeYamlView.vue'
import ComposerView from '../views/ComposerView.vue'
import ServiceLogsView from '../views/ServiceLogsView.vue'
import SourceLogsView from '../views/SourceLogsView.vue'
import SupervisorView from '../views/SupervisorView.vue'
import TerminalView from '../views/TerminalView.vue'
import { apiGet, setCsrfToken } from '../api'
import { applySessionPayload, authState } from '../lib/authState'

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
      path: '/domains',
      name: 'domains',
      component: DomainsView,
      meta: { titleKey: 'nav.domains', manager: true },
    },
    {
      path: '/source-logs/:serverKey',
      name: 'source-logs',
      component: SourceLogsView,
      meta: { titleKey: 'source_logs.title', manager: true },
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

export default router

export { BASE as MANAGE_BASE }
