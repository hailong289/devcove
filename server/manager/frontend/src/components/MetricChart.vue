<script setup>
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

// One series over a fixed time window: [unix time, value] points. Gaps longer than 3 steps break the line.
const props = defineProps({
  points: { type: Array, default: () => [] },
  end: { type: Number, required: true },
  window: { type: Number, default: 3600 },
  step: { type: Number, default: 15 },
  // Smallest top of the y-axis, so an idle line is not stretched to full height.
  floor: { type: Number, default: 1 },
  format: { type: Function, required: true },
  label: { type: String, required: true },
})

const { t } = useI18n()
const W = 600
const H = 100

const start = computed(() => props.end - props.window)
const visible = computed(() => props.points.filter((p) => p[0] >= start.value))

function niceMax(value) {
  const magnitude = 10 ** Math.floor(Math.log10(value))
  return [1, 2, 2.5, 5, 10].map((m) => m * magnitude).find((m) => m >= value)
}

const yMax = computed(() => niceMax(Math.max(props.floor, ...visible.value.map((p) => p[1]))))
const x = (time) => ((time - start.value) / props.window) * W
const y = (value) => H - (value / yMax.value) * H

const path = computed(() => {
  let d = ''
  let previous = null
  for (const [time, value] of visible.value) {
    d += `${previous === null || time - previous > props.step * 3 ? 'M' : 'L'}${x(time).toFixed(1)},${y(value).toFixed(1)}`
    previous = time
  }
  return d
})

const latest = computed(() => visible.value[visible.value.length - 1] || null)
const peak = computed(() => Math.max(0, ...visible.value.map((p) => p[1])))
const summary = computed(() =>
  latest.value
    ? t('dashboard.chart_summary', { label: props.label, now: props.format(latest.value[1]), peak: props.format(peak.value) })
    : t('dashboard.no_points', { label: props.label }),
)

const hover = ref(null)
function onMove(event) {
  const rect = event.currentTarget.getBoundingClientRect()
  const time = start.value + ((event.clientX - rect.left) / rect.width) * props.window
  let best = null
  for (const point of visible.value) {
    if (!best || Math.abs(point[0] - time) < Math.abs(best[0] - time)) best = point
  }
  hover.value = best && Math.abs(best[0] - time) <= props.step * 4 ? best : null
}

const clock = (time) => new Date(time * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
const pct = (value, total) => `${(value / total) * 100}%`
</script>

<template>
  <figure class="metric-chart">
    <figcaption class="metric-chart-head">
      <span>{{ label }}</span>
      <strong>{{ latest ? format(latest[1]) : '—' }}</strong>
    </figcaption>
    <div class="metric-chart-body">
      <div class="metric-chart-y" aria-hidden="true">
        <span>{{ format(yMax) }}</span>
        <span>{{ format(yMax / 2) }}</span>
        <span>0</span>
      </div>
      <div class="metric-chart-plot" role="img" :aria-label="summary" @mousemove="onMove" @mouseleave="hover = null">
        <svg :viewBox="`0 0 ${W} ${H}`" preserveAspectRatio="none" aria-hidden="true">
          <line class="metric-chart-grid" x1="0" :x2="W" :y1="H / 2" :y2="H / 2" />
          <line class="metric-chart-grid" x1="0" :x2="W" y1="0.5" y2="0.5" />
          <line class="metric-chart-base" x1="0" :x2="W" :y1="H - 0.5" :y2="H - 0.5" />
          <path class="metric-chart-line" :d="path" />
          <line v-if="hover" class="metric-chart-cross" :x1="x(hover[0])" :x2="x(hover[0])" y1="0" :y2="H" />
        </svg>
        <template v-if="hover">
          <span class="metric-chart-dot" :style="{ left: pct(x(hover[0]), W), top: pct(y(hover[1]), H) }" />
          <span class="metric-chart-tip" :class="{ 'is-left': x(hover[0]) > W * 0.6 }" :style="{ left: pct(x(hover[0]), W) }">
            <strong>{{ format(hover[1]) }}</strong>
            <span>{{ clock(hover[0]) }}</span>
          </span>
        </template>
        <p v-if="!visible.length" class="metric-chart-empty">{{ t('dashboard.waiting') }}</p>
      </div>
    </div>
    <div class="metric-chart-x" aria-hidden="true">
      <span>{{ t('dashboard.minutes_ago', { n: window / 60 }) }}</span>
      <span>{{ t('dashboard.minutes_ago', { n: window / 120 }) }}</span>
      <span>{{ t('dashboard.now') }}</span>
    </div>
  </figure>
</template>
