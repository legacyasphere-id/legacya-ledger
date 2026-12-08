export function formatIdr(value: number | null | undefined): string {
  const num = Number(value ?? 0)
  if (!Number.isFinite(num)) return 'Rp 0'
  const abs = Math.abs(Math.trunc(num))
  const formatted = abs.toLocaleString('id-ID')
  return num < 0 ? `-Rp ${formatted}` : `Rp ${formatted}`
}

export function formatConfidence(conf: number | null | undefined): string {
  if (conf === null || conf === undefined) return 'N/A'
  return `${Math.round(Number(conf) * 100)}%`
}
