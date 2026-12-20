// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, isGlitchvyApiError } from '@/api/client'
import type { IssueSummary, IssueDetail, IssueFilters, IssueStatus, CursorPage } from '@/types'

export const useIssuesStore = defineStore('issues', () => {
  const list = ref<IssueSummary[]>([])
  const nextCursor = ref<string | null>(null)
  const prevCursor = ref<string | null>(null)
  const filters = ref<IssueFilters>({})
  const detail = ref<IssueDetail | null>(null)
  const loading = ref(false)
  const detailLoading = ref(false)
  const error = ref<string | null>(null)

  // The request that owns the list and the one that owns the detail are
  // the last ones started: an older response must not publish over a
  // newer one, or the view shows results and cursors of another query.
  let listRequestId = 0
  let detailRequestId = 0
  let statusRequestId = 0

  async function fetchPage(cursor?: string): Promise<void> {
    const requestId = ++listRequestId
    loading.value = true
    error.value = null
    try {
      const requestFilters = { ...filters.value }
      if (cursor) {
        requestFilters.cursor = cursor
      }
      const response: CursorPage<IssueSummary> = await api.listIssues(requestFilters)
      if (requestId !== listRequestId) return
      list.value = response.data
      nextCursor.value = response.next_cursor
      prevCursor.value = response.prev_cursor
    } catch (err) {
      if (requestId === listRequestId) {
        error.value = isGlitchvyApiError(err) ? err.message : 'Error de conexión'
      }
      throw err
    } finally {
      if (requestId === listRequestId) {
        loading.value = false
      }
    }
  }

  async function loadDetail(id: number): Promise<void> {
    const requestId = ++detailRequestId
    detailLoading.value = true
    error.value = null
    try {
      const loaded: IssueDetail = await api.getIssue(id)
      if (requestId !== detailRequestId) return
      detail.value = loaded
    } catch (err) {
      if (requestId === detailRequestId) {
        error.value = isGlitchvyApiError(err) ? err.message : 'Error al cargar el detalle'
      }
      throw err
    } finally {
      if (requestId === detailRequestId) {
        detailLoading.value = false
      }
    }
  }

  async function setStatus(id: number, status: IssueStatus): Promise<void> {
    // The status change owns the state like the other requests do: the
    // last change the admin asked for is the one that is published, and
    // an older answer cannot overwrite it.
    const requestId = ++statusRequestId
    error.value = null
    try {
      const updated = await api.updateIssueStatus(id, status)
      if (requestId !== statusRequestId) return
      const index = list.value.findIndex(i => i.id === id)
      if (index !== -1) {
        list.value[index] = updated
      }
      if (detail.value?.id === id) {
        detail.value = { ...detail.value, status: updated.status }
      }
    } catch (err) {
      if (requestId === statusRequestId) {
        error.value = isGlitchvyApiError(err) ? err.message : 'Error al actualizar el estado'
      }
      throw err
    }
  }

  function setFilters(partial: Partial<IssueFilters>): void {
    filters.value = { ...filters.value, ...partial }
  }

  /**
   * Replaces the filters of the store instead of merging them.
   *
   * The store outlives the view, so a filter of a previous visit would
   * survive the mount and the request would send a filter that the
   * controls of the view no longer show.
   */
  function replaceFilters(next: IssueFilters): void {
    filters.value = { ...next }
  }

  function clearDetail(): void {
    detail.value = null
  }

  function clearError(): void {
    error.value = null
  }

  return {
    list,
    nextCursor,
    prevCursor,
    filters,
    detail,
    loading,
    detailLoading,
    error,
    fetchPage,
    loadDetail,
    setStatus,
    setFilters,
    replaceFilters,
    clearDetail,
    clearError,
  }
})
