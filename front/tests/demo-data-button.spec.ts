// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const present = vi.fn()

vi.mock('@/api/client', () => ({
  api: {
    listProjects: vi.fn(),
    createProject: vi.fn(),
    listApiKeys: vi.fn(),
    createApiKey: vi.fn(),
    seedDemoData: vi.fn(),
    listIssues: vi.fn(),
    getIssue: vi.fn(),
    updateIssueStatus: vi.fn(),
    listErrors: vi.fn(),
    getError: vi.fn(),
    updateStatus: vi.fn(),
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

// The toast is the way the SPA tells the outcome of the seeding, so the
// test watches it. The rest of Ionic is the real one: the views are
// mounted without the Ionic plugin, but the custom elements are not
// what these tests are about.
vi.mock('@ionic/vue', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@ionic/vue')>()

  return {
    ...actual,
    toastController: {
      create: vi.fn(() => ({ present })),
    },
  }
})

import { toastController } from '@ionic/vue'
import { api } from '@/api/client'
import ProjectListView from '@/views/ProjectListView.vue'
import type { Project } from '@/types'

const navManager = {
  canGoBack: () => false,
  goBack: vi.fn(),
  goForward: vi.fn(),
  handleNavigate: vi.fn(),
}

const globalMount = {
  provide: { navManager },
}

function makeProject(overrides: Partial<Project> = {}): Project {
  return {
    id: 1,
    name: 'Demo App',
    slug: 'demo-app',
    created_at: '2026-12-01T10:00:00+00:00',
    updated_at: '2026-12-01T10:00:00+00:00',
    ...overrides,
  }
}

describe('the demo data button of the projects view', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    present.mockResolvedValue(undefined)
    // resetAllMocks() also drops the implementation of the mocked
    // controller, so it is put back here.
    vi.mocked(toastController.create).mockImplementation(
      () => Promise.resolve({ present } as unknown as HTMLIonToastElement),
    )
    vi.mocked(api.listProjects).mockResolvedValue([makeProject()])
  })

  afterEach(() => {
    vi.unstubAllEnvs()
  })

  it('does not exist outside the development environment', async () => {
    vi.stubEnv('DEV', false)
    vi.mocked(api.seedDemoData).mockResolvedValue({
      project: { id: 1, name: 'Demo App', slug: 'demo-app' },
      issues: 7,
      events: 100,
    })

    const wrapper = mount(ProjectListView, { global: globalMount })
    await flushPromises()

    expect(wrapper.find('[data-testid="seed-demo-data"]').exists()).toBe(false)
  })

  it('seeds the demo data of the admin and reloads the projects', async () => {
    vi.stubEnv('DEV', true)
    vi.mocked(api.seedDemoData).mockResolvedValue({
      project: { id: 1, name: 'Demo App', slug: 'demo-app' },
      issues: 7,
      events: 100,
    })

    const wrapper = mount(ProjectListView, { global: globalMount })
    await flushPromises()

    const button = wrapper.find('[data-testid="seed-demo-data"]')
    expect(button.exists()).toBe(true)

    await button.trigger('click')
    await flushPromises()

    expect(api.seedDemoData).toHaveBeenCalledTimes(1)
    // The projects are read again, so the demo project appears in the list.
    expect(api.listProjects).toHaveBeenCalledTimes(2)

    const toast = vi.mocked(toastController.create).mock.calls[0][0]
    expect(toast?.message).toContain('7 issues')
    expect(toast?.message).toContain('100 eventos')
    expect(toast?.color).toBe('success')
    expect(present).toHaveBeenCalled()
  })

  it('warns when the demo data could not be seeded', async () => {
    vi.stubEnv('DEV', true)
    vi.mocked(api.seedDemoData).mockRejectedValue(new Error('The demo data is not available in this environment.'))

    const wrapper = mount(ProjectListView, { global: globalMount })
    await flushPromises()

    await wrapper.find('[data-testid="seed-demo-data"]').trigger('click')
    await flushPromises()

    const toast = vi.mocked(toastController.create).mock.calls[0][0]
    expect(toast?.message).toContain('not available')
    expect(toast?.color).toBe('danger')
  })
})
