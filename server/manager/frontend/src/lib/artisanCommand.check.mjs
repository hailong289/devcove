import assert from 'node:assert/strict'
import { buildArtisanCommand, shellQuote } from './artisanCommand.js'

assert.equal(shellQuote('abc-1,2'), 'abc-1,2')
assert.equal(shellQuote("it's here"), `'it'\\''s here'`)
assert.equal(shellQuote('$(rm -rf /)'), `'$(rm -rf /)'`)

const cmd = {
  name: 'einvoice:reset-published',
  arguments: [{ name: 'ids', array: true }, { name: 'note', array: false }],
  options: [{ name: 'shop_id', accept_value: true }, { name: 'dry-run', accept_value: false }, { name: 'chunk', accept_value: true }],
}
assert.equal(
  buildArtisanCommand(cmd, { ids: ' 1  2 ', note: 'a b' }, { shop_id: '145', 'dry-run': true, chunk: '  ' }),
  "php artisan einvoice:reset-published --shop_id=145 --dry-run 1 2 'a b'",
)
assert.equal(buildArtisanCommand({ name: 'migrate' }), 'php artisan migrate')
console.log('artisanCommand ok')
