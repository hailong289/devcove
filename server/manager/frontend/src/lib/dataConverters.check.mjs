import assert from 'node:assert/strict'
import { createHmac, webcrypto } from 'node:crypto'
import { parseJson, stringifyJson } from './dataTools.js'
const stringifyJsonCompact = (v) => stringifyJson(v, { indent: 0 })
import {
  buildCurl,
  canonicalString,
  convertTimes,
  csvToJson,
  decodeBase64,
  decodeJwt,
  decodeUrl,
  encodeBase64,
  generateIds,
  generateLaravelRules,
  generatePhpClasses,
  generateTypeScript,
  hmac,
  inferSchema,
  jsonToCsv,
  jsonToQuery,
  jsonToSql,
  nextCronRuns,
  parseCron,
  parseUrls,
  sqlTableToJson,
  queryToJson,
  timestampHint,
  validateSchema,
  verifyJwt,
} from './dataConverters.js'

globalThis.crypto ??= webcrypto
const json = (text) => parseJson(text).value
const code = (fn) => {
  try {
    fn()
  } catch (error) {
    return error.code
  }
  return ''
}

// Signatures match node's own HMAC.
const payload = '{"shop_id": 17, "amount": 500000, "order_id": 84839485459162726459, "note": "", "extra": {"b": 1, "a": 2}}'
assert.equal(canonicalString(payload, 'query'), 'amount=500000&extra={"b":1,"a":2}&note=&order_id=84839485459162726459&shop_id=17')
assert.equal(canonicalString(payload, 'query', { skipEmpty: true }), 'amount=500000&extra={"b":1,"a":2}&order_id=84839485459162726459&shop_id=17')
assert.equal(canonicalString(payload, 'json-sorted'), '{"amount":500000,"extra":{"a":2,"b":1},"note":"","order_id":84839485459162726459,"shop_id":17}')
assert.equal(canonicalString(' raw ', 'raw'), ' raw ')
assert.equal(code(() => canonicalString('[1]', 'query')), 'need_object')
assert.equal(await hmac('hello', 'secret'), createHmac('sha256', 'secret').update('hello').digest('hex'))
assert.equal(await hmac('xin chào', 'k', 'SHA-512', 'base64'), createHmac('sha512', 'k').update('xin chào').digest('base64'))

// Base64 and URL, UTF-8 safe.
assert.equal(encodeBase64('Tiếng Việt'), Buffer.from('Tiếng Việt').toString('base64'))
assert.equal(decodeBase64(encodeBase64('a?b>c', { urlSafe: true })), 'a?b>c')
assert.equal(decodeBase64('eyJhIjoxfQ'), '{"a":1}')
assert.equal(code(() => decodeBase64('***')), 'bad_base64')
assert.equal(decodeUrl('a%20b+c%C3%A1'), 'a b cá')
assert.equal(code(() => decodeUrl('%E0%A4%A')), 'bad_url_encoding')

// JWT.
const jwt = `${encodeBase64('{"alg":"HS256"}', { urlSafe: true })}.${encodeBase64('{"sub":"1","exp":1700000000}', { urlSafe: true })}.sig`
const decoded = decodeJwt(`Bearer ${jwt}`)
assert.deepEqual([decoded.header.alg, decoded.payload.sub, decoded.expired, decoded.signature], ['HS256', '1', true, 'sig'])
assert.match(decoded.times.exp, /^2023-11-1\d /)
assert.equal(code(() => decodeJwt('nope')), 'bad_jwt')

// Timestamps.
const [seconds, millis, mysql, bad] = convertTimes('1702134852\n1702134852000\n2023-12-09 22:14:12\nhello')
assert.equal(seconds.millis, 1702134852000)
assert.equal(millis.seconds, 1702134852)
assert.equal(mysql.ok, true)
assert.equal(bad.ok, false)
assert.ok(timestampHint(1702134852))
assert.equal(timestampHint(45000), '')

// CSV round trip with quoting.
const rows = json('[{"sku":"SP01","name":"Bánh, ngọt","note":"say \\"hi\\""},{"sku":"SP02","qty":2}]')
const csv = jsonToCsv(rows)
assert.equal(csv, 'sku,name,note,qty\nSP01,"Bánh, ngọt","say ""hi""",\nSP02,,,2')
assert.deepEqual(csvToJson(csv), [{ sku: 'SP01', name: 'Bánh, ngọt', note: 'say "hi"', qty: '' }, { sku: 'SP02', name: '', note: '', qty: '2' }])
assert.deepEqual(csvToJson('a;b\r\n1;"x\ny"\r\n'), [{ a: '1', b: 'x\ny' }])
assert.equal(code(() => jsonToCsv([1, 2])), 'need_rows')

// Query strings, PHP style.
assert.equal(jsonToQuery(json('{"a":1,"b":{"c":"x y","d":[1,2]},"ok":true,"n":null}')), 'a=1&b[c]=x%20y&b[d][0]=1&b[d][1]=2&ok=1')
assert.deepEqual(queryToJson('https://x.test/cb?a=1&b[c]=x+y&tags[]=p&tags[]=q#frag'), { a: '1', b: { c: 'x y' }, tags: ['p', 'q'] })

// Code generation.
const sample = json('{"order_id": 84839485459162726459, "shop": {"name": "An"}, "items": [{"sku": "A", "price": 1}, {"sku": "B", "price": 1.5, "note": null}], "paid": true}')
const ts = generateTypeScript(sample)
assert.ok(ts.includes('export interface Root {\n  order_id: string\n  shop: Shop\n  items: Item[]\n  paid: boolean\n}'))
assert.ok(ts.includes('export interface Item {\n  sku: string\n  price: number\n  note?: null\n}'))
const php = generatePhpClasses(sample)
assert.ok(php.includes('public readonly string $orderId,'))
assert.ok(php.includes("orderId: (string) $data['order_id'],"))
assert.ok(php.includes("items: array_map(static fn (array $item): Item => Item::fromArray($item), $data['items'] ?? []),"))
assert.ok(php.indexOf('public readonly mixed $note = null') > php.indexOf('public readonly float $price'))
const rules = generateLaravelRules(sample)
assert.ok(rules.includes("'order_id' => 'required|string',"))
assert.ok(rules.includes("'items.*.price' => 'required|numeric',"))
assert.ok(rules.includes("'items.*.note' => 'sometimes|nullable',"))

// curl quoting.
assert.equal(buildCurl({ method: 'POST', url: 'https://a.test', headers: 'X-Sign: 1', body: `{"q":"it's"}` }), `curl -X POST 'https://a.test' \\\n  -H 'Content-Type: application/json' \\\n  -H 'X-Sign: 1' \\\n  --data-raw '{"q":"it'\\''s"}'`)

// JSON Schema: inferred schema accepts its sample, catches type and required problems.
const schema = inferSchema(sample)
assert.deepEqual(validateSchema(sample, schema), [])
assert.deepEqual(schema.properties.items.items.required, ['sku', 'price'])
const broken = json('{"shop": {"name": 5}, "items": [], "paid": "yes", "extra": 1}')
assert.deepEqual(
  validateSchema(broken, { ...schema, additionalProperties: false }).map((e) => `${e.code}@${e.path}`),
  ['required@$', 'type@$.shop.name', 'type@$.paid', 'additional@$'],
)
assert.deepEqual(validateSchema(json('{"a": 3}'), json('{"$defs":{"n":{"type":"integer","maximum":2}},"properties":{"a":{"$ref":"#/$defs/n"}}}')).map((e) => e.code), ['maximum'])
assert.deepEqual(validateSchema('x', json('{"anyOf":[{"type":"integer"},{"enum":["y"]}]}')).map((e) => e.code), ['anyOf'])

// JWT signatures: HS256 against node's HMAC; RS256 is not ours to check.
const unsigned = `${encodeBase64('{"alg":"HS256","typ":"JWT"}', { urlSafe: true })}.${encodeBase64('{"sub":"42"}', { urlSafe: true })}`
const signed = `${unsigned}.${createHmac('sha256', 's3cret').update(unsigned).digest('base64url')}`
assert.equal(await verifyJwt(signed, 's3cret'), true)
assert.equal(await verifyJwt(signed, 'wrong'), false)
assert.equal(await verifyJwt(`${encodeBase64('{"alg":"RS256"}', { urlSafe: true })}.e30.x`, 's3cret'), null)

// SQL INSERT: quoting, NULL / DEFAULT, big ints, nested JSON.
assert.equal(
  jsonToSql(json(`[{"id": 84839485459162726459, "name": "O'Neil \\\\ An", "ok": true, "meta": {"a": 1}}, {"id": 2, "name": null}]`), 'order`s'),
  "INSERT INTO `order``s` (`id`, `name`, `ok`, `meta`) VALUES\n  (84839485459162726459, 'O''Neil \\\\ An', 1, '{\"a\":1}'),\n  (2, NULL, DEFAULT, DEFAULT);",
)
assert.equal(jsonToSql(json('{"a": "x\\ny"}'), 't'), "INSERT INTO `t` (`a`) VALUES\n  ('x\\ny');")
assert.equal(code(() => jsonToSql(json('[1]'))), 'need_rows')
assert.equal(jsonToSql(Array.from({ length: 501 }, (_, i) => ({ i }))).split('INSERT').length - 1, 2)

// IDs: shapes, UUIDv7 / ULID carry the current time, random strings stay in their alphabet.
const before = Date.now()
const [v4] = generateIds('uuid4')
const [v7] = generateIds('uuid7')
const [u] = generateIds('ulid')
assert.match(v4, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
assert.match(v7, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
assert.ok(Math.abs(parseInt(v7.replace(/-/g, '').slice(0, 12), 16) - before) < 1000)
assert.match(u, /^[0-9A-HJKMNP-TV-Z]{26}$/)
assert.ok(Math.abs([...u.slice(0, 10)].reduce((n, c) => n * 32 + '0123456789ABCDEFGHJKMNPQRSTVWXYZ'.indexOf(c), 0) - before) < 1000)
assert.equal(generateIds('random', 3, { length: 40, alphabet: 'hex' }).filter((s) => /^[0-9a-f]{40}$/.test(s)).length, 3)
assert.equal(generateIds('uuid4', 5000).length, 1000)

// Cron: fields, names, Vixie day rule, next runs.
const cron = parseCron('*/15 9-17 * * mon-fri  php /var/www/artisan schedule:run')
assert.equal(cron.command, 'php /var/www/artisan schedule:run')
assert.deepEqual(cron.fields.map((f) => f.values.length), [4, 9, 31, 12, 5])
assert.deepEqual(parseCron('0 0 * * 7').fields[4].values, [0])
assert.deepEqual(parseCron('5/20 * * * *').fields[0].values, [5, 25, 45])
assert.equal(parseCron('@daily').expression, '@daily')
assert.equal(code(() => parseCron('61 * * * *')), 'cron_invalid')
assert.equal(code(() => parseCron('@reboot run.sh')), 'cron_reboot')
const from = new Date(2026, 11, 18, 17, 50) // a Friday
assert.deepEqual(nextCronRuns(cron, from, 3).map((d) => [d.getDate(), d.getHours(), d.getMinutes()]), [[21, 9, 0], [21, 9, 15], [21, 9, 30]])
// Day 1 OR Monday when both are restricted.
assert.deepEqual(nextCronRuns(parseCron('0 0 1 * 1'), new Date(2026, 11, 1, 12), 2).map((d) => d.getDate()), [7, 14])
assert.deepEqual(nextCronRuns(parseCron('0 0 30 2 *'), from), [])

// URL parts.
assert.deepEqual(parseUrls('https://u:p%40ss@shop.test:8443/cb/x%20y?order[id]=7&tags[]=a#done'), { scheme: 'https', user: 'u', password: 'p@ss', host: 'shop.test', port: 8443, path: '/cb/x y', query: { order: { id: '7' }, tags: ['a'] }, fragment: 'done' })
assert.equal(parseUrls('http://a.test\nhttp://b.test/').length, 2)
assert.equal(code(() => parseUrls('not a url')), 'bad_url')

// SQL tables: MySQL CLI box and tab-separated.
const box = '+----+----------+-------+------------------------+-------+\n| id | phone    | price | big                    | note  |\n+----+----------+-------+------------------------+-------+\n|  1 | 09012345 | 45000.00 | 84839485459162726459 | NULL  |\n+----+\n1 row in set (0.00 sec)'
assert.equal(stringifyJsonCompact(sqlTableToJson(box)), '[{"id":1,"phone":"09012345","price":45000.00,"big":84839485459162726459,"note":null}]')
assert.deepEqual(sqlTableToJson('a\tb\nx y\t-3\n'), [{ a: 'x y', b: -3 }])
assert.equal(code(() => sqlTableToJson('hello')), 'need_sql_table')

console.log('dataConverters checks passed')
