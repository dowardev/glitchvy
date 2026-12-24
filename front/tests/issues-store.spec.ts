// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'

vi.mock('@/api/client', () => ({
  api: {
    listIssues: vi.fn(),
    getIssue: vi.fn(),
    updateIssueStatus: vi.fn(),
  },
  isGlitchvyApiError: vi.fn((err: unknown) => err instanceof Error && 'status' in err),
  GlitchvyApiError: class extends Error {
    constructor(public status: number, public code: string, message: string) {
      super(message)
      this.name = 'GlitchvyApiError'
    }
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1 } }),
}))

import { api } from '@/api/client'
import { useIssuesStore } from '@/stores/issues'
import type { CursorPage, IssueDetail, IssueSummary } from '@/types'

function makeIssue(overrides: Partial<IssueSummary> = {}): IssueSummary {
  return {
    id: 1,
    project_id: 1,
    project: { id: 1, name: 'Glitchvy' },
    fingerprint: 'TypeError:app/Http/Controllers/HomeController@index',
    title: 'TypeError: Undefined variable $foo',
    level: 'error',
    status: 'open',
    count: 5,
    users_affected: 3,
    message: 'Undefined variable $foo',
    type: 'TypeError',
    first_seen_at: '2026-12-01T10:00:00+00:00',
    last_seen_at: '2026-12-02T10:00:00+00:00',
    last_error_report_id: 9,
    created_at: '2026-12-01T10:00:00+00:00',
    updated_at: '2026-12-02T10:00:00+00:00',
    ...overrides,
  }
}

describe('issues store', () => {
  let issuesStore: ReturnType<typeof useIssuesStore>

  // Lets the pending promises of the store settle.
  const flush = () => new Promise(resolve => setTimeout(resolve, 0))

  beforeEach(() => {
    setActivePinia(createPinia())
    issuesStore = useIssuesStore()
    vi.resetAllMocks()
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  it('initializes with empty state', () => {
    expect(issuesStore.list).toEqual([])
    expect(issuesStore.nextCursor).toBeNull()
    expect(issuesStore.prevCursor).toBeNull()
    expect(issuesStore.filters).toEqual({})
    expect(issuesStore.detail).toBeNull()
    expect(issuesStore.loading).toBe(false)
    expect(issuesStore.detailLoading).toBe(false)
    expect(issuesStore.listError).toBeNull()
    expect(issuesStore.detailError).toBeNull()
    expect(issuesStore.statusError).toBeNull()
  })

  it('fetches page successfully and keeps the cursors', async () => {
    const issue = makeIssue()
    const mockResponse = {
      data: [issue],
      next_cursor: 'next123',
      prev_cursor: 'prev123',
    }
    vi.mocked(api.listIssues).mockResolvedValueOnce(mockResponse)

    await issuesStore.fetchPage()

    expect(issuesStore.list).toEqual(mockResponse.data)
    expect(issuesStore.nextCursor).toBe('next123')
    expect(issuesStore.prevCursor).toBe('prev123')
    expect(issuesStore.loading).toBe(false)
    expect(issuesStore.listError).toBeNull()
  })

  it('sends the cursor of the requested page', async () => {
    vi.mocked(api.listIssues).mockResolvedValueOnce({ data: [], next_cursor: null, prev_cursor: null })

    await issuesStore.fetchPage('cursor-2')

    expect(api.listIssues).toHaveBeenCalledWith(
      expect.objectContaining({ cursor: 'cursor-2' }),
    )
  })

  it('applies filters, including the sort, when fetching', async () => {
    vi.mocked(api.listIssues).mockResolvedValueOnce({ data: [], next_cursor: null, prev_cursor: null })

    issuesStore.setFilters({ level: 'error', status: 'open', search: 'test', project_id: 1, sort: 'count' })
    await issuesStore.fetchPage()

    expect(api.listIssues).toHaveBeenCalledWith(
      expect.objectContaining({
        level: 'error',
        status: 'open',
        search: 'test',
        project_id: 1,
        sort: 'count',
      })
    )
  })

  it('handles fetch error', async () => {
    const error = new Error('Network error')

    vi.mocked(api.listIssues).mockRejectedValueOnce(error)

    await expect(issuesStore.fetchPage()).rejects.toThrow()

    expect(issuesStore.listError).toBe('Error de conexión')
    expect(issuesStore.loading).toBe(false)
  })

  it('loads the detail with its events', async () => {
    const detail = {
      ...makeIssue(),
      events: [
        {
          id: 9,
          project_id: 1,
          event_id: 'evt-9',
          environment: 'production',
          level: 'error' as const,
          message: 'Undefined variable $foo',
          type: 'TypeError',
          status: 'open' as const,
          count: 1,
          first_seen_at: '2026-12-02T10:00:00+00:00',
          last_seen_at: '2026-12-02T10:00:00+00:00',
          stack_trace: 'stack trace',
          breadcrumbs: [],
          context: {},
          tags: {},
          screenshots: [],
        },
      ],
      events_truncated: false,
    }
    vi.mocked(api.getIssue).mockResolvedValueOnce(detail)

    await issuesStore.loadDetail(1)

    expect(issuesStore.detail).toEqual(detail)
    expect(issuesStore.detail?.events).toHaveLength(1)
    expect(issuesStore.detailLoading).toBe(false)
    expect(issuesStore.detailError).toBeNull()
  })

  it('handles detail error', async () => {
    const error = new Error('Not found')

    vi.mocked(api.getIssue).mockRejectedValueOnce(error)

    await expect(issuesStore.loadDetail(1)).rejects.toThrow()

    expect(issuesStore.detailError).toBe('Error al cargar el detalle')
    expect(issuesStore.detailLoading).toBe(false)
  })

  it('updates the status of the issue in the store', async () => {
    const issue = makeIssue()
    issuesStore.list = [issue]
    issuesStore.detail = { ...issue, events: [], events_truncated: false }

    const updated = { ...issue, status: 'in_progress' as const }
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce(updated)

    await issuesStore.setStatus(1, 'in_progress')

    expect(api.updateIssueStatus).toHaveBeenCalledWith(1, 'in_progress')
    expect(issuesStore.list[0].status).toBe('in_progress')
    expect(issuesStore.detail?.status).toBe('in_progress')
    expect(issuesStore.statusError).toBeNull()
  })

  it('handles status update error', async () => {
    const error = new Error('Failed to update')

    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(error)

    await expect(issuesStore.setStatus(1, 'resolved')).rejects.toThrow()

    expect(issuesStore.statusError).toBe('Error al actualizar el estado')
  })

  it('an older list response does not publish over a newer one', async () => {
    const older = makeIssue({ id: 1 })
    const newer = makeIssue({ id: 2, title: 'Newer issue' })
    let resolveOlder!: (page: CursorPage<IssueSummary>) => void
    vi.mocked(api.listIssues).mockImplementationOnce(
      () => new Promise<CursorPage<IssueSummary>>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.listIssues).mockResolvedValueOnce({ data: [newer], next_cursor: 'new', prev_cursor: null })

    const first = issuesStore.fetchPage()
    await issuesStore.fetchPage()
    resolveOlder({ data: [older], next_cursor: 'old', prev_cursor: null })
    await first

    expect(issuesStore.list).toEqual([newer])
    expect(issuesStore.nextCursor).toBe('new')
  })

  it('an older detail response does not publish over a newer issue', async () => {
    const older = { ...makeIssue({ id: 1 }), events: [], events_truncated: false }
    const newer = { ...makeIssue({ id: 2 }), events: [], events_truncated: false }
    let resolveOlder!: (detail: IssueDetail) => void
    vi.mocked(api.getIssue).mockImplementationOnce(
      () => new Promise<IssueDetail>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.getIssue).mockResolvedValueOnce(newer)

    const first = issuesStore.loadDetail(1)
    await issuesStore.loadDetail(2)
    resolveOlder(older)
    await first

    expect(issuesStore.detail?.id).toBe(2)
  })

  it('the status of the last change the admin asked for is the one that is published', async () => {
    const issue = makeIssue()
    issuesStore.list = [issue]
    issuesStore.detail = { ...issue, events: [], events_truncated: false }

    let resolveOlder!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'ignored' as const })

    const first = issuesStore.setStatus(1, 'resolved')
    const second = issuesStore.setStatus(1, 'ignored')

    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    resolveOlder({ ...issue, status: 'resolved' as const })
    await first
    await second

    // The status of the last change the admin asked for is the one that
    // is shown: an older answer cannot publish over a newer one.
    expect(issuesStore.list[0].status).toBe('ignored')
    expect(issuesStore.detail?.status).toBe('ignored')
  })

  it('an older status failure does not publish its error over a newer one', async () => {
    const issue = makeIssue()
    issuesStore.list = [issue]
    issuesStore.detail = { ...issue, events: [], events_truncated: false }

    let rejectOlder!: (reason: Error) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>((_resolve, reject) => { rejectOlder = reject }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'ignored' as const })

    const first = issuesStore.setStatus(1, 'resolved')
    const second = issuesStore.setStatus(1, 'ignored')

    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    rejectOlder(new Error('boom'))
    await expect(first).rejects.toThrow()
    await second

    // The last change succeeded: its error is the only one that counts.
    expect(issuesStore.statusError).toBeNull()
    expect(issuesStore.list[0].status).toBe('ignored')
  })

  it('a status change of another issue does not cancel the one in flight', async () => {
    const first = makeIssue({ id: 1 })
    const second = makeIssue({ id: 2 })
    issuesStore.list = [first, second]
    issuesStore.detail = { ...first, events: [], events_truncated: false }

    let resolveOlder!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...second, status: 'ignored' as const })

    const pending = issuesStore.setStatus(1, 'resolved')
    await issuesStore.setStatus(2, 'ignored')
    resolveOlder({ ...first, status: 'resolved' as const })
    await pending

    // The change of issue 1 is not cancelled by the change of issue 2.
    expect(issuesStore.list[0].status).toBe('resolved')
    expect(issuesStore.list[1].status).toBe('ignored')
    expect(issuesStore.statusError).toBeNull()
  })

  it('a failed change does not discard the state the server confirmed before', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]
    issuesStore.detail = { ...issue, events: [], events_truncated: false }

    let resolveOlder!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(new Error('boom'))

    const pending = issuesStore.setStatus(1, 'resolved')
    const newer = issuesStore.setStatus(1, 'ignored')

    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    resolveOlder({ ...issue, status: 'resolved' as const })
    await pending
    await expect(newer).rejects.toThrow()
    expect(issuesStore.statusError).toBe('Error al actualizar el estado')

    // The newest change failed: the state the server confirmed before it
    // is the one that is shown.
    expect(issuesStore.list[0].status).toBe('resolved')
    expect(issuesStore.statusError).toBe('Error al actualizar el estado')
  })

  it('a confirmed change survives the failure of the next change of the same issue', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]
    issuesStore.detail = { ...issue, events: [], events_truncated: false }

    let resolveOlder!: (updated: IssueSummary) => void
    let rejectNewer!: (err: Error) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveOlder = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>((_resolve, reject) => { rejectNewer = reject }),
    )

    const older = issuesStore.setStatus(1, 'resolved')
    const newer = issuesStore.setStatus(1, 'ignored')

    // The server confirms the first change: the confirmation is not
    // thrown away.
    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    resolveOlder({ ...issue, status: 'resolved' as const })
    await older

    // The next change of the same issue fails afterwards.
    await vi.waitFor(() => expect(rejectNewer).toBeTypeOf('function'))
    rejectNewer(new Error('boom'))
    await expect(newer).rejects.toThrow()

    // The state the server confirmed is the one that is shown.
    expect(issuesStore.list[0].status).toBe('resolved')
    expect(issuesStore.statusError).toBe('Error al actualizar el estado')
  })

  it('a detail response requested before a confirmed change does not overwrite the confirmed status', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]

    let resolveDetail!: (detail: IssueDetail) => void
    vi.mocked(api.getIssue).mockImplementationOnce(
      () => new Promise<IssueDetail>(resolve => { resolveDetail = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'resolved' as const })

    const pendingDetail = issuesStore.loadDetail(1)
    await issuesStore.setStatus(1, 'resolved')

    // The detail was requested before the change: it can carry the status
    // from before the server confirmed it.
    resolveDetail({ ...issue, status: 'open' as const, events: [], events_truncated: false })
    await pendingDetail

    expect(issuesStore.detail?.status).toBe('resolved')
  })

  it('a list response requested before a confirmed change does not overwrite the confirmed status', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]

    let resolvePage!: (page: CursorPage<IssueSummary>) => void
    vi.mocked(api.listIssues).mockImplementationOnce(
      () => new Promise<CursorPage<IssueSummary>>(resolve => { resolvePage = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'resolved' as const })

    const pendingPage = issuesStore.fetchPage()
    await issuesStore.setStatus(1, 'resolved')

    resolvePage({ data: [makeIssue({ id: 1, status: 'open' })], next_cursor: null, prev_cursor: null })
    await pendingPage

    expect(issuesStore.list[0].status).toBe('resolved')
  })

  it('the status changes of one issue reach the server in the order the admin asked for', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]

    let resolveFirst!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveFirst = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'ignored' as const })

    const first = issuesStore.setStatus(1, 'resolved')
    const second = issuesStore.setStatus(1, 'ignored')

    // The second change waits for the first one: the server never holds
    // two changes of the same issue at the same time, so it cannot apply
    // them in the wrong order.
    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    expect(api.updateIssueStatus).toHaveBeenCalledTimes(1)

    resolveFirst({ ...issue, status: 'resolved' as const })
    await first
    await second

    expect(vi.mocked(api.updateIssueStatus).mock.calls.map(call => call[1])).toEqual(['resolved', 'ignored'])
    expect(issuesStore.list[0].status).toBe('ignored')
  })

  it('a confirmed status survives a stale response when the clock moves backwards', async () => {
    const issue = makeIssue({ id: 1 })
    issuesStore.list = [issue]

    let resolvePage!: (page: CursorPage<IssueSummary>) => void
    vi.mocked(api.listIssues).mockImplementationOnce(
      () => new Promise<CursorPage<IssueSummary>>(resolve => { resolvePage = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'resolved' as const })

    const now = vi.spyOn(Date, 'now')
    now.mockReturnValueOnce(1000)
    now.mockReturnValue(500)

    const pendingPage = issuesStore.fetchPage()
    await issuesStore.setStatus(1, 'resolved')

    resolvePage({ data: [makeIssue({ id: 1, status: 'open' })], next_cursor: null, prev_cursor: null })
    await pendingPage

    // The order of the requests is what decides, not the wall clock.
    expect(issuesStore.list[0].status).toBe('resolved')

    now.mockRestore()
  })

  it('the store releases the queue of an issue when its status change settles', async () => {
    const issue = makeIssue({ id: 1 })
    vi.mocked(api.updateIssueStatus).mockResolvedValueOnce({ ...issue, status: 'resolved' as const })

    await issuesStore.setStatus(1, 'resolved')
    await flush()

    expect(issuesStore.queuedStatusIssues).toBe(0)
  })

  it('the store releases the queue of an issue when its status change fails', async () => {
    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(new Error('boom'))

    await expect(issuesStore.setStatus(1, 'resolved')).rejects.toThrow()
    await flush()

    expect(issuesStore.queuedStatusIssues).toBe(0)
  })

  it('the queue of an issue is kept while a successor change is waiting', async () => {
    const issue = makeIssue({ id: 1 })
    let resolveFirst!: (updated: IssueSummary) => void
    let resolveSecond!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveFirst = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveSecond = resolve }),
    )

    const first = issuesStore.setStatus(1, 'resolved')
    const second = issuesStore.setStatus(1, 'ignored')

    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))
    expect(issuesStore.queuedStatusIssues).toBe(1)

    resolveFirst({ ...issue, status: 'resolved' as const })
    await first
    await flush()

    // The successor is still on its way to the server: the entry of the
    // issue belongs to it now.
    expect(issuesStore.queuedStatusIssues).toBe(1)

    resolveSecond({ ...issue, status: 'ignored' as const })
    await second
    await flush()

    expect(issuesStore.queuedStatusIssues).toBe(0)
  })

  it('the counter counts the issues with a pending change, not the changes', async () => {
    const issue = makeIssue({ id: 1 })
    const other = makeIssue({ id: 2 })
    let resolveFirst!: (updated: IssueSummary) => void
    let resolveSecond!: (updated: IssueSummary) => void
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveFirst = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockImplementationOnce(
      () => new Promise<IssueSummary>(resolve => { resolveSecond = resolve }),
    )
    vi.mocked(api.updateIssueStatus).mockResolvedValue({ ...issue, status: 'resolved' as const })

    const first = issuesStore.setStatus(1, 'resolved')
    const second = issuesStore.setStatus(1, 'ignored')

    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(1))

    // Two changes of one issue are one queued issue.
    expect(issuesStore.queuedStatusIssues).toBe(1)

    // The change of another issue waits for nothing.
    const otherChange = issuesStore.setStatus(2, 'open')
    await vi.waitFor(() => expect(api.updateIssueStatus).toHaveBeenCalledTimes(2))
    expect(issuesStore.queuedStatusIssues).toBe(2)

    resolveFirst({ ...issue, status: 'resolved' as const })
    resolveSecond({ ...other, status: 'open' as const })
    await first
    await second
    await otherChange
    await flush()
  })

  it('the failed page keeps its cursor for the retry', async () => {
    vi.mocked(api.listIssues).mockRejectedValue(new Error('boom'))

    await expect(issuesStore.fetchPage('cursor-2')).rejects.toThrow()

    expect(issuesStore.failedListCursor).toBe('cursor-2')
  })

  it('setFilters merges partial filters', () => {
    issuesStore.setFilters({ level: 'error' })
    issuesStore.setFilters({ status: 'open' })

    expect(issuesStore.filters).toEqual({ level: 'error', status: 'open' })
  })

  it('replaceFilters drops the filters of a previous visit', () => {
    issuesStore.setFilters({ level: 'error', search: 'old' })
    issuesStore.replaceFilters({ sort: 'count' })

    expect(issuesStore.filters).toEqual({ sort: 'count' })
  })

  it('clearDetail resets detail', () => {
    issuesStore.detail = { id: 1 } as any
    issuesStore.clearDetail()
    expect(issuesStore.detail).toBeNull()
  })

  it('the failure of the list is not the failure of the detail', async () => {
    vi.mocked(api.listIssues).mockRejectedValueOnce(new Error('boom'))

    await expect(issuesStore.fetchPage()).rejects.toThrow()

    expect(issuesStore.listError).toBe('Error de conexión')
    expect(issuesStore.detailError).toBeNull()
    expect(issuesStore.statusError).toBeNull()
  })

  it('the failure of the detail is not the failure of the list', async () => {
    vi.mocked(api.getIssue).mockRejectedValueOnce(new Error('boom'))

    await expect(issuesStore.loadDetail(1)).rejects.toThrow()

    expect(issuesStore.detailError).toBe('Error al cargar el detalle')
    expect(issuesStore.listError).toBeNull()
    expect(issuesStore.statusError).toBeNull()
  })

  it('a list request does not erase the failure of the detail', async () => {
    vi.mocked(api.getIssue).mockRejectedValueOnce(new Error('boom'))
    await expect(issuesStore.loadDetail(1)).rejects.toThrow()

    vi.mocked(api.listIssues).mockResolvedValueOnce({ data: [], next_cursor: null, prev_cursor: null })
    await issuesStore.fetchPage()

    // The failure of the detail is still the failure the admin has to
    // read: the list request does not take it away.
    expect(issuesStore.detailError).toBe('Error al cargar el detalle')
  })

  it('a list request does not erase the failure of the status change', async () => {
    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(new Error('boom'))
    await expect(issuesStore.setStatus(1, 'resolved')).rejects.toThrow()

    vi.mocked(api.listIssues).mockResolvedValueOnce({ data: [], next_cursor: null, prev_cursor: null })
    await issuesStore.fetchPage()

    // The failure of the status change is still the failure the admin
    // has to read: the list request does not take it away.
    expect(issuesStore.statusError).toBe('Error al actualizar el estado')
    expect(issuesStore.listError).toBeNull()
  })

  it('the failure of the status change is not the failure of the list', async () => {
    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(new Error('boom'))

    await expect(issuesStore.setStatus(1, 'resolved')).rejects.toThrow()

    expect(issuesStore.statusError).toBe('Error al actualizar el estado')
    expect(issuesStore.listError).toBeNull()
    expect(issuesStore.detailError).toBeNull()
  })

  it('a new detail load clears the failure of the previous one', async () => {
    vi.mocked(api.getIssue).mockRejectedValueOnce(new Error('boom'))
    await expect(issuesStore.loadDetail(1)).rejects.toThrow()

    vi.mocked(api.getIssue).mockResolvedValueOnce({ ...makeIssue(), events: [], events_truncated: false })
    await issuesStore.loadDetail(1)

    // Only the failure of its own operation is cleared.
    expect(issuesStore.detailError).toBeNull()
  })
})
