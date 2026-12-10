export const PROGRESS_PHASES = ['prepare', 'pull', 'build', 'export', 'container']

const WEIGHTS = { prepare: 5, pull: 25, build: 50, export: 10, container: 10 }

const MATCHERS = [
  ['prepare', /\[internal\] load | Image \S+ Building|Sending build context/],
  ['pull', /sha256:\w+ [\d.]+\w*B \/ | Image \S+ Pulling| Pulling fs layer| Downloading | Extracting | Pull complete/],
  ['export', /exporting to image| Image .* Built|Successfully built /],
  ['container', / Container \S+ (Creat|Start|Recreat)/],
]

// BuildKit `[n/m]` or classic `Step n/m :`. The FROM step precedes the layer
// downloads, so it is not a build step.
const BUILD_STEP_RE = /(?:\[(?:[\w.-]+ )?(\d+)\/(\d+)\] |Step (\d+)\/(\d+) : )(?!FROM\b)/

/**
 * Infer how far a docker compose build/create got from its log text.
 * Compose interleaves blocks, so the furthest phase seen wins.
 * @param {string} content
 */
export function parseProgress(content) {
  let index = -1
  let step = 0
  let total = 0
  for (const line of String(content || '').split(/\r\n|\n|\r/)) {
    const build = line.match(BUILD_STEP_RE)
    if (build) {
      const n = Number(build[1] ?? build[3])
      const m = Number(build[2] ?? build[4])
      if (m > 0 && (!total || n / m > step / total)) {
        step = n
        total = m
      }
      index = Math.max(index, PROGRESS_PHASES.indexOf('build'))
      continue
    }
    for (const [phase, re] of MATCHERS) {
      if (re.test(line)) index = Math.max(index, PROGRESS_PHASES.indexOf(phase))
    }
  }
  if (index < 0) return { phase: '', step: 0, total: 0, percent: null }

  const phase = PROGRESS_PHASES[index]
  let percent = PROGRESS_PHASES.slice(0, index).reduce((sum, key) => sum + WEIGHTS[key], 0)
  if (phase === 'build' && total) percent += (WEIGHTS.build * step) / total
  return { phase, step, total, percent: Math.round(percent) }
}
