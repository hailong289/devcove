import assert from 'node:assert/strict'
import { decodePixels, makeQr, qrPixels } from './qr.js'

async function roundTrip(text, level) {
  const qr = await makeQr(text, level)
  const { data, width } = qrPixels(qr.dark, 4)
  return decodePixels(data, width, width)
}

for (const level of ['L', 'H']) {
  const text = 'Xin chào 🚀 https://devcove.test/?a=1&b=đ'
  assert.equal(await roundTrip(text, level), text, `UTF-8 round trip at level ${level}`)
}
assert.match((await makeQr('x')).svg, /^<svg[^>]*viewBox/)
await assert.rejects(makeQr('x'.repeat(3000), 'H'), { code: 'qr_too_long' })

console.log('qr checks passed')
