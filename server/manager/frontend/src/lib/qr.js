// QR encode/decode for Data tools. Both libraries load on first use so other pages never pay for them.

export const QR_LEVELS = ['L', 'M', 'Q', 'H']
const QUIET_ZONE = 4

/** @returns {Promise<{ size: number, dark: boolean[][], svg: string }>} */
export async function makeQr(text, level = 'M') {
  const { default: qrcode } = await import('qrcode-generator')
  // The default byte mode keeps only the low byte of each char; QR readers expect UTF-8.
  qrcode.stringToBytes = (s) => Array.from(new TextEncoder().encode(s))
  const qr = qrcode(0, QR_LEVELS.includes(level) ? level : 'M')
  qr.addData(text)
  try {
    qr.make()
  } catch {
    const error = new Error('qr_too_long')
    error.code = 'qr_too_long'
    throw error
  }
  const size = qr.getModuleCount()
  const dark = Array.from({ length: size }, (_, r) => Array.from({ length: size }, (_, c) => qr.isDark(r, c)))
  return { size, dark, svg: qr.createSvgTag({ cellSize: 8, margin: QUIET_ZONE * 8, scalable: true }) }
}

/** RGBA pixels of the code with its quiet zone, `scale` px per module. */
export function qrPixels(dark, scale) {
  const width = (dark.length + QUIET_ZONE * 2) * scale
  const data = new Uint8ClampedArray(width * width * 4).fill(255)
  dark.forEach((row, r) =>
    row.forEach((on, c) => {
      if (!on) return
      for (let y = 0; y < scale; y++) {
        const start = (((r + QUIET_ZONE) * scale + y) * width + (c + QUIET_ZONE) * scale) * 4
        for (let x = 0; x < scale; x++) data[start + x * 4] = data[start + x * 4 + 1] = data[start + x * 4 + 2] = 0
      }
    }),
  )
  return { data, width }
}

export async function qrPngBlob(dark, scale = 10) {
  const { data, width } = qrPixels(dark, scale)
  const canvas = document.createElement('canvas')
  canvas.width = canvas.height = width
  canvas.getContext('2d').putImageData(new ImageData(data, width, width), 0, 0)
  return new Promise((resolve) => canvas.toBlob(resolve, 'image/png'))
}

export async function decodePixels(data, width, height) {
  const { default: jsQR } = await import('jsqr')
  return jsQR(data, width, height, { inversionAttempts: 'attemptBoth' })?.data ?? null
}

/** Every QR code found in the image (BarcodeDetector when the browser has it, else jsQR: first code only). */
export async function readQr(blob) {
  let bitmap
  try {
    bitmap = await createImageBitmap(blob)
  } catch {
    // SVG and damaged files: DOMException codes would read as our error codes.
    throw Object.assign(new Error('qr_bad_image'), { code: 'qr_bad_image' })
  }
  try {
    if ('BarcodeDetector' in window) {
      try {
        const found = await new window.BarcodeDetector({ formats: ['qr_code'] }).detect(bitmap)
        if (found.length) return found.map((code) => code.rawValue)
      } catch {
        // Unsupported format on this platform: fall through to jsQR.
      }
    }
    // jsQR is slow on huge photos; 1600px keeps codes readable.
    const ratio = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height))
    const width = Math.max(1, Math.round(bitmap.width * ratio))
    const height = Math.max(1, Math.round(bitmap.height * ratio))
    const canvas = document.createElement('canvas')
    canvas.width = width
    canvas.height = height
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    ctx.drawImage(bitmap, 0, 0, width, height)
    const text = await decodePixels(ctx.getImageData(0, 0, width, height).data, width, height)
    return text === null ? [] : [text]
  } finally {
    bitmap.close()
  }
}
