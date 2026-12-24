// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { IonBadge } from '@ionic/vue'

vi.mock('@/api/client', () => ({
  api: {
    listIssues: vi.fn(),
    getIssue: vi.fn(),
    updateIssueStatus: vi.fn(),
    listProjects: vi.fn(),
  },
  isGlitchvyApiError: vi.fn((err: unknown) => err instanceof Error && 'status' in err),
  GlitchvyApiError: class extends Error {
    constructor(public status: number, public code: string, message: string) {
      super(message)
      this.name = 'GlitchvyApiError'
    }
  },
}))

import { api } from '@/api/client'
import IssueFilters from '@/components/IssueFilters.vue'
import IssueListItem from '@/components/IssueListItem.vue'
import IssueDetailView from '@/views/IssueDetailView.vue'
import type { IssueStatus, IssueSummary } from '@/types'

// The shared domain of the issue statuses is the single source of the
// options of the two selects and of the colour of the two badges. The
// import is inside the tests: a table that does not exist yet fails
// the tests that need it, and not the whole suite.
async function loadStatusDomain() {
  return await import('@/domain/issueStatus')
}

const navManager = {
  canGoBack: () => false,
  goBack: vi.fn(),
  goForward: vi.fn(),
  handleNavigate: vi.fn(),
}

const globalMount = {
  provide: { navManager },
}

// The expectations of this file are written down literally on purpose:
// a test that compares the colour of a badge with the colour of the
// table proves nothing, because a table that is wrong everywhere
// agrees with itself.
const EXPECTED_STATUSES = [
  { value: 'open', label: 'Abierto', color: 'danger' },
  { value: 'in_progress', label: 'En progreso', color: 'warning' },
  { value: 'resolved', label: 'Resuelto', color: 'success' },
  { value: 'ignored', label: 'Ignorado', color: 'medium' },
  { value: 'archived', label: 'Archivado', color: 'medium' },
]

function makeIssue(overrides: Partial<IssueSummary> = {}): IssueSummary {
  return {
    id: 1,
    project_id: 1,
    project: { id: 1, name: 'Glitchvy' },
    fingerprint: 'TypeError:app/Http/Controllers/HomeController@index',
    title: 'TypeError: Undefined variable $foo',
    level: 'error',
    status: 'open',
    count: 12,
    users_affected: 4,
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

describe('the domain of the issue statuses', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    vi.mocked(api.listProjects).mockResolvedValue([])
  })

  it('the table knows every issue status', async () => {
    const { ISSUE_STATUSES } = await loadStatusDomain()

    expect(Object.keys(ISSUE_STATUSES)).toEqual([
      'open',
      'in_progress',
      'resolved',
      'ignored',
      'archived',
    ])
  })

  it('the table carries the label and the colour of every status', async () => {
    const { ISSUE_STATUSES } = await loadStatusDomain()

    expect(ISSUE_STATUSES).toEqual({
      open: { label: 'Abierto', color: 'danger' },
      in_progress: { label: 'En progreso', color: 'warning' },
      resolved: { label: 'Resuelto', color: 'success' },
      ignored: { label: 'Ignorado', color: 'medium' },
      archived: { label: 'Archivado', color: 'medium' },
    })
  })

  it('the filter of the list offers the statuses of the table', async () => {
    const wrapper = mount(IssueFilters, {
      props: { modelValue: {}, hideProject: true },
      global: globalMount,
    })
    await flushPromises()

    // The status select is the second one: the level and the sort
    // surround it.
    const statusSelect = wrapper.findAll('ion-select')[1]
    const options = statusSelect.findAll('ion-select-option').map(option => option.attributes('value'))

    expect(options).toEqual(EXPECTED_STATUSES.map(status => status.value))
  })

  it('the detail of an issue offers the statuses of the table', async () => {
    vi.mocked(api.getIssue).mockResolvedValue({
      ...makeIssue(),
      events: [],
      events_truncated: false,
    })

    const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
    await flushPromises()

    const options = wrapper.findAll('ion-select-option').map(option => option.attributes('value'))

    expect(options).toEqual(EXPECTED_STATUSES.map(status => status.value))
  }, 30000)

  it('the list item paints a status with the colour of the table', async () => {
    for (const status of EXPECTED_STATUSES) {
      const wrapper = mount(IssueListItem, {
        props: { issue: makeIssue({ status: status.value as IssueStatus }) },
        global: globalMount,
      })

      // The second badge is the one of the status: the first one is
      // the level.
      const badge = wrapper.findAllComponents(IonBadge)[1]

      expect(badge.props('color')).toBe(status.color)
    }
  }, 30000)

  it('the detail of an issue paints a status with the colour of the table', async () => {
    for (const status of EXPECTED_STATUSES) {
      vi.mocked(api.getIssue).mockResolvedValueOnce({
        ...makeIssue({ status: status.value as IssueStatus }),
        events: [],
        events_truncated: false,
      })

      const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
      await flushPromises()

      const badge = wrapper.findAllComponents(IonBadge)[1]

      expect(badge.props('color')).toBe(status.color)
    }
  }, 30000)
})
