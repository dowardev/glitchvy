// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/api/client', () => ({
  api: {
    listIssues: vi.fn(),
    getIssue: vi.fn(),
    updateIssueStatus: vi.fn(),
    listErrors: vi.fn(),
    getError: vi.fn(),
    updateStatus: vi.fn(),
    listProjects: vi.fn(),
    createProject: vi.fn(),
    listApiKeys: vi.fn(),
    createApiKey: vi.fn(),
    screenshotUrl: vi.fn(),
    login: vi.fn(),
    logout: vi.fn(),
    getMe: vi.fn(),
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
import IssueListItem from '@/components/IssueListItem.vue'
import IssueFilters from '@/components/IssueFilters.vue'
import IssueListView from '@/views/IssueListView.vue'
import IssueDetailView from '@/views/IssueDetailView.vue'
import ErrorDetailView from '@/views/ErrorDetailView.vue'
import { useIssuesStore } from '@/stores/issues'
import type { IssueDetail, IssueSummary } from '@/types'

// The Ionic router is injected as `navManager`; the views only push
// routes with it.
const navManager = {
  canGoBack: () => false,
  goBack: vi.fn(),
  goForward: vi.fn(),
  handleNavigate: vi.fn(),
}

// The views are mounted without the Ionic plugin: the custom elements
// of Ionic are not registered in jsdom, but the markup and the text
// they carry are what these tests are about.
const globalMount = {
  provide: { navManager },
}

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

describe('issue views', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
  })

  it('the list item shows the title, the count of events, the users affected and the last seen', () => {
    const wrapper = mount(IssueListItem, {
      props: { issue: makeIssue() },
      global: globalMount,
    })

    const text = wrapper.text()
    expect(text).toContain('TypeError: Undefined variable $foo')
    expect(text).toContain('12 eventos')
    expect(text).toContain('4 usuarios')
    expect(text).toContain('visto')
  })

  it('the list view lists the issues and offers the sort', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [makeIssue()],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    expect(wrapper.text()).toContain('TypeError: Undefined variable $foo')
    expect(wrapper.text()).toContain('Issues')

    const sorts = wrapper.findAll('ion-select-option')
      .map(option => option.attributes('value'))
    expect(sorts).toContain('count')
    expect(sorts).toContain('users_affected')
    expect(sorts).toContain('last_seen_at')
  })

  it('a filter change asks the API again with the new query parameters', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    await wrapper.findComponent(IssueFilters).vm.$emit('update:modelValue', {
      level: 'error',
      sort: 'count',
    })
    await flushPromises()

    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.objectContaining({ level: 'error', sort: 'count' }),
    )
  })

  it('a list scoped to a project asks for that project and does not leave it', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { props: { projectId: 7 }, global: globalMount })
    await flushPromises()

    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.objectContaining({ project_id: 7 }),
    )

    // A filter change does not take the list to another project.
    await wrapper.findComponent(IssueFilters).vm.$emit('update:modelValue', {
      level: 'error',
      project_id: 9,
      sort: 'count',
    })
    await flushPromises()

    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.objectContaining({ project_id: 7, level: 'error', sort: 'count' }),
    )
  })

  it('the retry of the list does not send the click event as a cursor', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockRejectedValue(new Error('boom'))

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    await wrapper.find('ion-button[fill="outline"]').trigger('click')
    await flushPromises()

    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ cursor: expect.anything() }),
    )
  })

  it('the retry of a failed page asks for the page that failed', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValueOnce({
      data: [makeIssue()],
      next_cursor: 'cursor-2',
      prev_cursor: null,
    })
    vi.mocked(api.listIssues).mockRejectedValueOnce(new Error('boom'))

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    // The admin asks for the next page and it fails.
    const nextButton = wrapper.findAll('ion-button').find(b => b.text().includes('Siguiente'))
    await nextButton!.trigger('click')
    await flushPromises()

    await wrapper.find('ion-button[fill="outline"]').trigger('click')
    await flushPromises()

    // The retry asks for the page that failed, not for the first one.
    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.objectContaining({ cursor: 'cursor-2' }),
    )
  })

  it('the list does not keep the filters of a previous visit', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    await wrapper.findComponent(IssueFilters).vm.$emit('update:modelValue', {
      level: 'error',
      sort: 'count',
    })
    await flushPromises()
    wrapper.unmount()

    mount(IssueListView, { global: globalMount })
    await flushPromises()

    expect(api.listIssues).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ level: expect.anything() }),
    )
  })

  it('a failed request keeps the issues on screen and shows the failure', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValueOnce({
      data: [makeIssue()],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    expect(wrapper.text()).toContain('TypeError: Undefined variable $foo')

    vi.mocked(api.listIssues).mockRejectedValueOnce(new Error('boom'))
    await wrapper.findComponent(IssueFilters).vm.$emit('update:modelValue', {
      level: 'error',
      sort: 'count',
    })
    await flushPromises()

    // The failure of a request does not take the issues that are
    // already loaded off the screen: the admin still sees them, and
    // the failure is told apart from them.
    expect(wrapper.text()).toContain('TypeError: Undefined variable $foo')
    expect(wrapper.text()).toContain('Error de conexión')
  })

  it('the failure of the detail is not shown as the failure of the list', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [makeIssue()],
      next_cursor: null,
      prev_cursor: null,
    })
    vi.mocked(api.getIssue).mockRejectedValueOnce(new Error('boom'))

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    // The detail of an issue fails in the store the list reads from.
    const store = useIssuesStore()
    await store.loadDetail(1).catch(() => undefined)
    await flushPromises()

    // The list does not blame itself for a detail that failed: the
    // failure of the detail belongs to the detail.
    expect(wrapper.text()).not.toContain('Error al cargar el detalle')
  })

  it('the failure of the status change is not shown as the failure of the list', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [makeIssue()],
      next_cursor: null,
      prev_cursor: null,
    })
    vi.mocked(api.updateIssueStatus).mockRejectedValueOnce(new Error('boom'))

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    // The status change of an issue fails in the store the list reads from.
    const store = useIssuesStore()
    await store.setStatus(1, 'resolved').catch(() => undefined)
    await flushPromises()

    // The list does not blame itself for a status change that failed:
    // the failure belongs to the status change.
    expect(wrapper.text()).not.toContain('Error al actualizar el estado')
  })

  it('the filter of the list has one owner for its update event', async () => {
    vi.mocked(api.listProjects).mockResolvedValue([])
    vi.mocked(api.listIssues).mockResolvedValue({
      data: [],
      next_cursor: null,
      prev_cursor: null,
    })

    const wrapper = mount(IssueListView, { global: globalMount })
    await flushPromises()

    // The parent applies the change of the filters once: a second owner
    // of the same event writes the filters of the list a second time.
    const filters = wrapper.findComponent(IssueFilters)
    const handlers = filters.vm.$.vnode.props['onUpdate:modelValue']
    expect(Array.isArray(handlers) ? handlers.length : 1).toBe(1)
  })

  it('the detail view shows the failure of a status update', async () => {
    vi.mocked(api.getIssue).mockResolvedValue({
      ...makeIssue(),
      events: [],
      events_truncated: false,
    })
    vi.mocked(api.updateIssueStatus).mockRejectedValue(new Error('boom'))

    const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
    await flushPromises()

    await wrapper.find('ion-select').trigger('ionChange', { detail: { value: 'resolved' } })
    await flushPromises()

    expect(wrapper.text()).toContain('Error al actualizar el estado')
  })

  it('the detail view shows the issue and the stack trace and the context of the latest event', async () => {
    const detail: IssueDetail = {
      ...makeIssue(),
      events: [
        {
          id: 9,
          project_id: 1,
          event_id: 'evt-9',
          environment: 'production',
          level: 'error',
          message: 'Undefined variable $foo',
          type: 'TypeError',
          status: 'open',
          count: 1,
          first_seen_at: '2026-12-02T10:00:00+00:00',
          last_seen_at: '2026-12-02T10:00:00+00:00',
          stack_trace: '#0 app/Http/Controllers/HomeController.php(12)',
          breadcrumbs: [],
          context: { user_id: 7 },
          tags: {},
          screenshots: [],
        },
        {
          id: 8,
          project_id: 1,
          event_id: 'evt-8',
          environment: 'staging',
          level: 'error',
          message: 'Undefined variable $foo',
          type: 'TypeError',
          status: 'open',
          count: 1,
          first_seen_at: '2026-12-01T10:00:00+00:00',
          last_seen_at: '2026-12-01T10:00:00+00:00',
          stack_trace: null,
          breadcrumbs: [],
          context: {},
          tags: {},
          screenshots: [],
        },
      ],
      events_truncated: true,
    }
    vi.mocked(api.getIssue).mockResolvedValue(detail)

    const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
    await flushPromises()

    const text = wrapper.text()
    expect(text).toContain('TypeError: Undefined variable $foo')
    expect(text).toContain('12')
    expect(text).toContain('4')
    expect(text).toContain('TypeError:app/Http/Controllers/HomeController@index')
    // The latest event is expanded: its stack trace and its context are
    // in the DOM without a click.
    expect(text).toContain('#0 app/Http/Controllers/HomeController.php(12)')
    expect(text).toContain('user_id')
    expect(text).toContain('production')
  })

  it('the detail view offers every issue status', async () => {
    vi.mocked(api.getIssue).mockResolvedValue({
      ...makeIssue(),
      events: [],
      events_truncated: false,
    })

    const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
    await flushPromises()

    const statuses = wrapper.findAll('ion-select-option')
      .map(option => option.attributes('value'))
    expect(statuses).toEqual(expect.arrayContaining(['open', 'in_progress', 'resolved', 'ignored', 'archived']))
  })

  it('the detail view does not show the previous issue when the load of the new one fails', async () => {
    vi.mocked(api.getIssue).mockResolvedValue({
      ...makeIssue({ id: 1 }),
      events: [],
      events_truncated: false,
    })

    const wrapper = mount(IssueDetailView, { props: { id: '1' }, global: globalMount })
    await flushPromises()

    expect(wrapper.text()).toContain('TypeError: Undefined variable $foo')

    vi.mocked(api.getIssue).mockRejectedValue(new Error('boom'))
    await wrapper.setProps({ id: '2' })
    await flushPromises()

    // The issue of the previous route is not shown under the id of the
    // new one, and the error is shown instead.
    expect(wrapper.text()).not.toContain('TypeError: Undefined variable $foo')
    expect(wrapper.text()).toContain('Error al cargar el detalle')
  })

  it('the event detail shows the status of its issue next to the event status', async () => {
    vi.mocked(api.getError).mockResolvedValue({
      id: 9,
      project_id: 1,
      event_id: 'evt-9',
      environment: 'production',
      level: 'error',
      message: 'Undefined variable $foo',
      type: 'TypeError',
      status: 'open',
      issue_id: 1,
      issue_status: 'in_progress',
      count: 1,
      first_seen_at: '2026-12-02T10:00:00+00:00',
      last_seen_at: '2026-12-02T10:00:00+00:00',
      stack_trace: null,
      breadcrumbs: [],
      context: {},
      tags: {},
      screenshots: [],
    })

    const wrapper = mount(ErrorDetailView, { props: { id: '9' }, global: globalMount })
    await flushPromises()

    expect(wrapper.text()).toContain('issue: in_progress')
  })
})
