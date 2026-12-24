// Example inputs behind "Use sample data". A tool with several input formats keys them by direction (or codec-direction).

const ORDER = `{
  "id": 1024,
  "customer": { "name": "Nguyễn Lan", "email": "lan@example.test" },
  "items": [
    { "sku": "SP001", "qty": 2, "price": 45000 },
    { "sku": "SP002", "qty": 1, "price": 120000 }
  ],
  "paid": true
}`
const ORDER_CHANGED = `{
  "id": 1024,
  "customer": { "name": "Nguyễn Lan", "phone": "0901234567" },
  "items": [
    { "sku": "SP001", "qty": 3, "price": 45000 },
    { "sku": "SP002", "qty": 1, "price": 120000 }
  ],
  "paid": false
}`
const ROWS = `[
  { "sku": "SP001", "name": "Áo thun", "price": 45000, "stock": 12 },
  { "sku": "SP002", "name": "Quần jean", "price": 120000, "stock": 0 }
]`
const XML = `<order id="1024"><customer>Nguyễn Lan</customer><items><item sku="SP001" qty="2">45000</item><item sku="SP002" qty="1">120000</item></items></order>`
const HTML = `<div class="order"><h2>Đơn #1024</h2><table><tr><th>SKU</th><th>Giá</th></tr><tr><td>SP001</td><td>45.000 ₫</td></tr><tr><td>SP002</td><td>120.000 ₫</td></tr></table><a href="/orders/1024">Xem đơn</a> <a href="/help">Trợ giúp</a></div>`
const JWT =
  'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiI0MiIsIm5hbWUiOiJOZ3V5ZW4gTGFuIiwicm9sZSI6ImFkbWluIiwiaWF0IjoxNzY2MDE2MDAwLCJleHAiOjE3OTc1NTIwMDB9.DvSBCu5EsluJpBtZdSsWWFnAimTyoTmUJKccC8jBf0c'

export const DATA_TOOL_SAMPLES = {
  'json-format': ORDER.replace(/\s+/g, ' '),
  'json-tree': ORDER,
  'json-escape': { unescape: '"{\\"id\\":1024,\\"paid\\":true}"', escape: ORDER },
  'json-diff': [ORDER, ORDER_CHANGED],
  'json-path': ORDER,
  'json-schema': ORDER,
  'json-php': { 'json-php': ORDER, 'php-json': "['id' => 1024, 'tags' => ['new', 'vip'], 'paid' => true]" },
  'json-serialize': { 'json-serialize': ORDER, 'serialize-json': 'a:2:{s:2:"id";i:1024;s:4:"paid";b:1;}' },
  'json-yaml': { 'json-yaml': ORDER, 'yaml-json': 'id: 1024\ncustomer:\n  name: Nguyễn Lan\ntags:\n  - new\n  - vip\npaid: true\n' },
  'json-csv': { 'json-csv': ROWS, 'csv-json': 'sku,name,price,stock\nSP001,Áo thun,45000,12\nSP002,Quần jean,120000,0\n' },
  'json-query': { 'json-query': ORDER, 'query-json': 'page=2&filter[status]=paid&filter[ids][]=1&filter[ids][]=2&sort=-created_at' },
  'json-codegen': ORDER,
  'json-curl': ORDER,
  'json-sql': {
    'json-sql': ROWS,
    'sql-json': '+-------+-----------+--------+\n| sku   | name      | price  |\n+-------+-----------+--------+\n| SP001 | Áo thun   |  45000 |\n| SP002 | Quần jean | 120000 |\n+-------+-----------+--------+',
  },
  'json-hmac': '{ "order_id": "DH1024", "amount": 150000, "currency": "VND", "note": "" }',
  'json-jwt': JWT,
  'json-base64': {
    'base64-decode': 'eyJpZCI6MTAyNCwicGFpZCI6dHJ1ZX0=',
    'url-decode': 'https%3A%2F%2Fshop.test%2Fsearch%3Fq%3D%C3%A1o%20thun',
    encode: 'Áo thun SP001 – 45.000 ₫',
  },
  'json-time': '1766016000\n1766016000123\n2026-12-18 09:30:00',
  'text-hash': 'hello world',
  'qr-make': 'https://shop.test/orders/1024',
  'text-diff': ['APP_ENV=local\nAPP_DEBUG=true\nDB_HOST=mysql\n', 'APP_ENV=production\nAPP_DEBUG=false\nDB_HOST=mysql\nCACHE_STORE=redis\n'],
  'text-regex': 'SP001 x2, SP002 x1, SP010 x5',
  'text-cron': '*/15 9-17 * * 1-5 php artisan schedule:run\n0 2 * * * /usr/local/bin/backup.sh',
  'text-url': 'https://shop.test/orders?page=2&sort=-created_at#items',
  'md-preview':
    '# Cài đặt dự án\n\nChạy các lệnh sau trong thư mục **source**:\n\n```bash\ncomposer install\nphp artisan migrate --seed\n```\n\n## Biến môi trường\n\n| Biến | Ví dụ | Ghi chú |\n|---|---|---|\n| `APP_ENV` | local | |\n| `DB_HOST` | mysql | Tên service trong compose |\n\n- [x] Tạo database\n- [ ] Cấu hình mail\n\n> Xem thêm [tài liệu Laravel](https://laravel.com/docs).\n',
  'xml-format': XML,
  'xml-json': { 'xml-json': XML, 'json-xml': ORDER },
  'xml-xpath': XML,
  'html-format': HTML,
  'html-json': HTML,
  'html-extract': HTML,
  'html-entities': { decode: '&lt;b&gt;Gi&aacute; 45.000&nbsp;&#8363;&lt;/b&gt;', encode: '<b>Giá 45.000 ₫</b>' },
}

/** The sample for a tool with its current options: a string, or [A, B] for two-input tools; null when there is none. */
export function sampleFor(id, opts = {}) {
  const sample = DATA_TOOL_SAMPLES[id]
  if (!sample || typeof sample === 'string' || Array.isArray(sample)) return sample ?? null
  return sample[`${opts.codec}-${opts.direction}`] ?? sample[opts.direction] ?? null
}
