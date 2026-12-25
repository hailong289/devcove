<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { nodeLabel } from '../lib/labs'

const props = defineProps({
  /** definition.nodes merged with topology.nodes (state, metrics) */
  nodes: { type: Array, required: true },
  links: { type: Array, required: true },
})

const { t } = useI18n()

const W = 640
const BOX_W = 150
const BOX_H = 76
const TOP_Y = 16
const BOTTOM_Y = 176

const layout = computed(() => {
  const top = props.nodes.filter((n) => n.role === 'primary' || n.role === 'router')
  const bottom = props.nodes.filter((n) => !top.includes(n))
  const place = (row, y) =>
    row.map((n, i) => ({ ...n, x: (W / (row.length + 1)) * (i + 1) - BOX_W / 2, y }))
  return [...place(top, TOP_Y), ...place(bottom, BOTTOM_Y)]
})

const byKey = computed(() => Object.fromEntries(layout.value.map((n) => [n.key, n])))

const lines = computed(() =>
  props.links
    .map((link) => {
      const a = byKey.value[link.from]
      const b = byKey.value[link.to]
      if (!a || !b) return null
      const x1 = a.x + BOX_W / 2
      const y1 = a.y + BOX_H
      const x2 = b.x + BOX_W / 2
      const y2 = b.y - 4
      const down = b.state === 'running' && a.state === 'running'
      return { ...link, x1, y1, x2, y2, mx: (x1 + x2) / 2, my: (y1 + y2) / 2, down }
    })
    .filter(Boolean),
)

function stateClass(state) {
  if (state === 'running') return 'ok'
  if (state === 'stopped') return 'down'
  return 'missing'
}

function metric(node) {
  const m = node.metrics || {}
  if (node.state !== 'running') return ''
  if (node.role === 'replica') {
    const replicating = m.streaming ?? (m.io && m.sql)
    if (!replicating) return t('labs.metric.not_replicating')
    const parts = []
    if (m.rows !== null && m.rows !== undefined) parts.push(t('labs.metric.rows', { n: m.rows }))
    if (m.behind !== null && m.behind !== undefined) parts.push(t('labs.metric.behind', { n: m.behind }))
    return parts.join(' · ')
  }
  if (m.rows !== null && m.rows !== undefined) return t('labs.metric.rows', { n: m.rows })
  if (m.documents !== null && m.documents !== undefined) return t('labs.metric.documents', { n: m.documents })
  if (m.shards !== null && m.shards !== undefined) return t('labs.metric.shards', { n: m.shards })
  return ''
}
</script>

<template>
  <svg class="lab-diagram" :viewBox="`0 0 ${W} 270`" role="img" :aria-label="t('nav.labs')">
    <defs>
      <marker id="lab-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
        <path d="M0,0 L10,5 L0,10 z" class="arrow-head" />
      </marker>
    </defs>
    <g v-for="line in lines" :key="`${line.from}-${line.to}`" :class="['link', { 'link--down': !line.down }]">
      <line :x1="line.x1" :y1="line.y1" :x2="line.x2" :y2="line.y2" marker-end="url(#lab-arrow)" />
      <text :x="line.mx" :y="line.my" text-anchor="middle" class="link-label">{{ t(`labs.link.${line.kind}`) }}</text>
    </g>
    <g v-for="node in layout" :key="node.key" :class="['node', `node--${stateClass(node.state)}`, `node--${node.role}`]">
      <rect :x="node.x" :y="node.y" :width="BOX_W" :height="BOX_H" rx="10" />
      <text :x="node.x + BOX_W / 2" :y="node.y + 22" text-anchor="middle" class="node-title">{{ nodeLabel(node.key) }}</text>
      <circle :cx="node.x + 14" :cy="node.y + 40" r="4" class="dot" />
      <text :x="node.x + 24" :y="node.y + 44" class="node-sub">:{{ node.host_port }} · {{ t(`labs.state.${node.state === 'running' || node.state === 'stopped' ? node.state : 'missing'}`) }}</text>
      <text :x="node.x + BOX_W / 2" :y="node.y + 64" text-anchor="middle" class="node-metric">{{ metric(node) }}</text>
    </g>
  </svg>
</template>

<style scoped>
.lab-diagram {
  width: 100%;
  height: auto;
  max-height: 320px;
}
rect {
  fill: var(--panel-strong);
  stroke: var(--line);
  stroke-width: 2;
}
.node--primary rect,
.node--router rect {
  stroke: var(--primary);
}
.node--down rect {
  stroke: var(--danger-text);
  stroke-dasharray: 5 4;
}
.node--missing {
  opacity: 0.55;
}
text {
  fill: var(--text);
  font-size: 13px;
}
.node-title {
  font-weight: 600;
}
.node-sub,
.node-metric,
.link-label {
  fill: var(--muted);
  font-size: 11.5px;
}
.dot {
  fill: var(--muted);
}
.node--ok .dot {
  fill: var(--success-text);
}
.node--down .dot {
  fill: var(--danger-text);
}
.link line {
  stroke: var(--primary);
  stroke-width: 2;
}
.link--down line {
  stroke: var(--muted);
  stroke-dasharray: 4 4;
}
.arrow-head {
  fill: var(--primary);
}
.link-label {
  paint-order: stroke;
  stroke: var(--panel);
  stroke-width: 4px;
}
</style>
