/** Builds a `php artisan …` line from the Site tools form, quoted for sh. */

export function shellQuote(value) {
  const text = String(value)
  return /^[A-Za-z0-9_\-.,:/=@%+]+$/.test(text) ? text : `'${text.replace(/'/g, `'\\''`)}'`
}

/**
 * @param {{name: string, arguments: Array<{name: string, array: boolean}>, options: Array<{name: string, accept_value: boolean}>}} command
 * @param {Record<string, string>} args argument name => text (array arguments: whitespace-separated)
 * @param {Record<string, string|boolean>} opts option name => value (flags: true)
 */
export function buildArtisanCommand(command, args = {}, opts = {}) {
  const parts = ['php', 'artisan', command.name]
  for (const option of command.options || []) {
    const value = opts[option.name]
    if (option.accept_value) {
      if (value !== undefined && value !== null && String(value).trim() !== '') parts.push(`--${option.name}=${shellQuote(String(value).trim())}`)
    } else if (value === true) {
      parts.push(`--${option.name}`)
    }
  }
  for (const argument of command.arguments || []) {
    const value = String(args[argument.name] ?? '').trim()
    if (!value) continue
    if (argument.array) parts.push(...value.split(/\s+/).map(shellQuote))
    else parts.push(shellQuote(value))
  }
  return parts.join(' ')
}
