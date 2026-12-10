import assert from 'node:assert/strict'
import { parseProgress } from './pullProgress.js'

assert.deepEqual(parseProgress(''), { phase: '', step: 0, total: 0, percent: null })
assert.equal(parseProgress('pecl install redis\nbuilding...').percent, null)
assert.deepEqual(parseProgress('#2 [internal] load build definition from x.Dockerfile'), {
  phase: 'prepare',
  step: 0,
  total: 0,
  percent: 0,
})

// FROM step is not build; layer lines are pull
const pull = parseProgress(
  '#3 [internal] load metadata for docker.io/library/redis\n#5 [1/1] FROM docker.io/library/redis@sha256:abc\n#5 sha256:8a8a 4.14MB / 13.75MB 0.6s',
)
assert.equal(pull.phase, 'pull')
assert.equal(pull.percent, 5)

// build: 5 + 25 + 50 * 3/6
assert.deepEqual(parseProgress('#7 [3/6] RUN pecl install redis'), { phase: 'build', step: 3, total: 6, percent: 55 })
assert.equal(parseProgress('#9 [builder 2/4] RUN make').step, 2)

// never backwards: an earlier block reappearing keeps the furthest phase
assert.equal(parseProgress('#6 exporting to image\n#5 sha256:aa 1MB / 2MB').phase, 'export')
assert.equal(parseProgress('#6 exporting to image\n#5 sha256:aa 1MB / 2MB').percent, 80)
assert.equal(parseProgress(' Image x Built \n Container redis_container Creating ').phase, 'container')
assert.equal(parseProgress(' Container redis_container Creating ').percent, 90)

// compose image pull (php-7.4 log shape)
const composePull = parseProgress(
  ' Image long301001/multi-php-docker:php-7.4 Pulling \n 8b69b75bf99e Pulling fs layer 0B\n 1e95c511fb12 Downloading 8.389MB',
)
assert.equal(composePull.phase, 'pull')
assert.equal(composePull.percent, 5)

// classic builder (nginx log shape): Step 1/7 FROM is not build
assert.equal(parseProgress(' Image multi-php-local:nginx Building \nSending build context to Docker daemon  524.5kB').phase, 'prepare')
assert.equal(parseProgress('Step 1/7 : FROM nginx:alpine').phase, '')
assert.deepEqual(parseProgress('Step 1/7 : FROM nginx:alpine\nStep 2/7 : RUN apk add'), {
  phase: 'build',
  step: 2,
  total: 7,
  percent: 44,
})
assert.equal(parseProgress('Step 7/7 : CMD x\nSuccessfully built bb9e3fa2b060').phase, 'export')

console.log('pullProgress ok')
