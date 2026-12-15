export const actions = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const
export type Action = typeof actions[number]
export const reasons = ['ok', 'missing_field', 'invalid_email', 'bad_date', 'ends_before_start',
  'stale_source', 'duplicate_in_file', 'role_conflict_in_file']

export type Row = {
  line: number
  action: Action
  reason: string
  detail: string | null
  normalized: Record<string, string>
  before: Record<string, string> | null
  raw: string[]
}

export type Summary = {
  preview_id: string
  total: number
  summary: Record<Action, number>
  expires_at: string
}
export type Page = Summary & {
  page: number
  page_size: number
  matched: number
  rows: Row[]
  header: string[]
}
export type Filters = { action: Action | ''; reason: string; page: number }
export const initial: Filters = { action: '', reason: '', page: 1 }

export class ApiError extends Error {
  constructor(public status: number, message: string) {
    super(message)
  }
}

async function request<T>(path: string, options?: RequestInit): Promise<T> {
  const response = await fetch('/api/previews' + path, options)
  if (!response.ok) {
    const error = await response.json().catch(() => null)
    throw new ApiError(response.status, error?.error || 'Request failed (' + response.status + ').')
  }
  return response.json()
}

export function upload(file: File) {
  const body = new FormData()
  body.append('file', file)
  return request<Summary>('', { method: 'POST', body })
}

export function change(id: string, operation: 'apply' | 'refresh') {
  return request<Summary>('/' + id + '/' + operation, { method: 'POST' })
}

export function read(id: string, filters: Filters) {
  const params = new URLSearchParams({ page: String(filters.page), page_size: '25' })
  if (filters.action) params.set('action', filters.action)
  if (filters.reason) params.set('reason', filters.reason)
  return request<Page>('/' + id + '?' + params)
}
