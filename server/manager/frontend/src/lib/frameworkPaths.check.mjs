import assert from 'node:assert/strict'
import {
  CREATE_COMMANDS,
  SOURCE_PREFIX,
  appFolderName,
  buildDocRoot,
  buildProjectDir,
  buildServerPath,
  detectFramework,
  hostPathFor,
  joinServerPath,
  splitServerPath,
} from './frameworkPaths.js'

assert.equal(appFolderName('my-shop'), 'my-shop')
assert.equal(appFolderName('  My Shop!  '), 'My-Shop')
assert.equal(appFolderName(''), 'my-app')
assert.equal(appFolderName('---', 'fallback'), 'fallback')

assert.equal(buildProjectDir(SOURCE_PREFIX, 'shop'), '/var/www/source/shop')
assert.equal(buildDocRoot('laravel'), 'public')
assert.equal(buildDocRoot('wordpress'), '')
assert.equal(buildDocRoot('yii'), 'web')
assert.equal(buildServerPath(SOURCE_PREFIX, 'shop', 'laravel'), '/var/www/source/shop/public')
assert.equal(buildServerPath(SOURCE_PREFIX, 'blog', 'wordpress'), '/var/www/source/blog')
assert.equal(buildServerPath(SOURCE_PREFIX, 'shop', 'custom'), null)
assert.equal(hostPathFor('/var/www/source/shop/public', SOURCE_PREFIX, '/Users/me/code'), '/Users/me/code/shop/public')
assert.equal(hostPathFor('/var/www/source/shop', SOURCE_PREFIX, './server/source/'), './server/source/shop')
assert.equal(hostPathFor('/var/www/sourcery/x', SOURCE_PREFIX, '/h'), '/var/www/sourcery/x')
assert.equal(hostPathFor('', SOURCE_PREFIX, '/h'), '')

assert.equal(joinServerPath('/var/www/source/shop', 'public'), '/var/www/source/shop/public')
assert.equal(joinServerPath('/var/www/source/shop/', '/web/'), '/var/www/source/shop/web')
assert.equal(joinServerPath('/var/www/source/shop', ''), '/var/www/source/shop')

assert.deepEqual(splitServerPath('/var/www/source/shop/public'), {
  projectDir: '/var/www/source/shop',
  docRoot: 'public',
})
assert.deepEqual(splitServerPath('/var/www/source/blog'), {
  projectDir: '/var/www/source/blog',
  docRoot: '',
})

assert.equal(detectFramework('/var/www/source/shop/public', SOURCE_PREFIX), 'laravel')
assert.equal(detectFramework('/var/www/source/app/web', SOURCE_PREFIX), 'yii')
assert.equal(detectFramework('/var/www/source/app/webroot', SOURCE_PREFIX), 'cakephp')
assert.equal(detectFramework('/var/www/source/blog', SOURCE_PREFIX), 'plain')
assert.equal(detectFramework('/var/www/source/a/b/c', SOURCE_PREFIX), 'custom')

assert.ok(CREATE_COMMANDS.laravel.includes('laravel/laravel'))
assert.ok(CREATE_COMMANDS.wordpress.includes('wordpress.org'))
assert.equal(CREATE_COMMANDS.plain, undefined)

console.log('frameworkPaths checks passed')
