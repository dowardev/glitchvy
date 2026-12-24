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

  /**
   * The failure of each operation, on its own.
   *
   * The list, the detail and the status change are three operations
   * that can fail apart: a shared failure told the admin that the list
   * failed when the detail of an issue did, and the list blamed itself
   * for a failure that was not its own. Each operation owns its
   * failure, and only its own.
   */
  const listError = ref<string | null>(null)
  const detailError = ref<string | null>(null)
  const statusError = ref<string | null>(null)

  // The cursor of the page that failed: the retry asks for the same
  // page, so the admin does not lose the position of the list.
  const failedListCursor = ref<string | undefined>(undefined)

  // The request that owns the list and the one that owns the detail are
  // the last ones started: an older response must not publish over a
  // newer one, or the view shows results and cursors of another query.
  let listRequestId = 0
  let detailRequestId = 0
  let statusRequestId = 0

  /**
   * The order of the requests of the store, not the wall clock.
   *
   * A read is compared with the confirmations that happened while it was
   * in flight, and the clock of the device can move backwards. The store
   * counts its own requests instead, so the comparison always follows the
   * order in which the requests were made.
   */
  let publicationOrder = 0

  function nextPublicationOrder(): number {
    publicationOrder += 1
    return publicationOrder
  }

  /**
   * The changes of one issue reach the server one after the other.
   *
   * Two changes of the same issue in flight at the same time can reach
   * the server in the wrong order, and the server applies the last one it
   * receives. The changes of an issue are queued, so the last change the
   * admin asked for is the last one the server applies. The changes of
   * different issues do not wait for each other.
   */
  const statusQueues = new Map<number, Promise<void>>()

  /**
   * The number of issues whose status changes are still queued.
   *
   * The queue of an issue is released as soon as its change settles,
   * so the store does not keep the chain of every issue the admin ever
   * touched for the whole life of the session. Two pending changes of
   * one issue are one queued issue: the second one waits for the first.
   */
  const queuedStatusIssues = ref(0)

  /**
   * The status change of an issue owns the state of that issue.
   *
   * The last change the admin asked for is the one that is published,
   * and a change of another issue does not cancel it. A confirmed
   * answer is never thrown away because a newer change is pending or
   * fails: it is the state the server confirmed, and only a newer
   * confirmed answer replaces it.
   *
   * The confirmed status and the order in which it was confirmed are
   * kept, so a response that was requested before the confirmation
   * cannot publish an older status over it.
   */
  const statusRequests = new Map<
    number,
    { id: number; published: number; status?: IssueStatus; confirmedAt?: number }
  >()

  /**
   * The status the server confirmed after a request was issued.
   *
   * A list or detail response can carry the status from before a change
   * that the server confirmed later: the confirmation owns the state.
   */
  function confirmedStatusAfter(id: number, requestedAt: number): IssueStatus | undefined {
    const request = statusRequests.get(id)
    if (!request || request.published <= 0) return undefined
    if (request.status === undefined || request.confirmedAt === undefined) return undefined
    if (request.confirmedAt < requestedAt) return undefined
    return request.status
  }

  async function fetchPage(cursor?: string): Promise<void> {
    const requestId = ++listRequestId
    const requestedAt = nextPublicationOrder()
    loading.value = true
    listError.value = null
    try {
      const requestFilters = { ...filters.value }
      if (cursor) {
        requestFilters.cursor = cursor
      }
      const response: CursorPage<IssueSummary> = await api.listIssues(requestFilters)
      if (requestId !== listRequestId) return
      list.value = response.data.map(issue => {
        const confirmed = confirmedStatusAfter(issue.id, requestedAt)
        return confirmed && confirmed !== issue.status ? { ...issue, status: confirmed } : issue
      })
      nextCursor.value = response.next_cursor
      prevCursor.value = response.prev_cursor
      failedListCursor.value = undefined
    } catch (err) {
      if (requestId === listRequestId) {
        listError.value = isGlitchvyApiError(err) ? err.message : 'Error de conexión'
        failedListCursor.value = cursor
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
    const requestedAt = nextPublicationOrder()
    detailLoading.value = true
    detailError.value = null
    try {
      const loaded: IssueDetail = await api.getIssue(id)
      if (requestId !== detailRequestId) return
      const confirmed = confirmedStatusAfter(id, requestedAt)
      detail.value = confirmed ? { ...loaded, status: confirmed } : loaded
    } catch (err) {
      if (requestId === detailRequestId) {
        detailError.value = isGlitchvyApiError(err) ? err.message : 'Error al cargar el detalle'
      }
      throw err
    } finally {
      if (requestId === detailRequestId) {
        detailLoading.value = false
      }
    }
  }

  function setStatus(id: number, status: IssueStatus): Promise<void> {
    const requestId = ++statusRequestId
    const previous = statusQueues.get(id) ?? Promise.resolve()
    // The change waits for the previous change of the same issue, and
    // runs even when that one failed.
    const change = previous.then(
      () => changeStatus(id, status, requestId),
      () => changeStatus(id, status, requestId),
    )
    const queued = change.catch(() => undefined)
    statusQueues.set(id, queued)
    queuedStatusIssues.value = statusQueues.size
    // The entry of the issue is released when this change settles, but
    // only when it is still the one that is stored: a successor that was
    // queued in the meantime owns the entry now.
    queued.then(() => {
      if (statusQueues.get(id) === queued) {
        statusQueues.delete(id)
        queuedStatusIssues.value = statusQueues.size
      }
    })
    return change
  }

  async function changeStatus(id: number, status: IssueStatus, requestId: number): Promise<void> {
    const previous = statusRequests.get(id)
    statusRequests.set(id, {
      id: requestId,
      published: previous?.published ?? 0,
      status: previous?.status,
      confirmedAt: previous?.confirmedAt,
    })
    statusError.value = null
    try {
      const updated = await api.updateIssueStatus(id, status)
      const request = statusRequests.get(id)
      if (!request) return
      // A newer answer that was already published owns the state: an
      // older answer that arrives late does not publish over it. Any
      // other confirmed answer publishes: the newest change of the issue
      // can fail, and that failure does not discard the state the
      // server confirmed.
      if (request.published >= requestId) return
      request.published = requestId
      request.status = updated.status
      request.confirmedAt = nextPublicationOrder()
      const index = list.value.findIndex(i => i.id === id)
      if (index !== -1) {
        list.value[index] = updated
      }
      if (detail.value?.id === id) {
        detail.value = { ...detail.value, status: updated.status }
      }
    } catch (err) {
      const request = statusRequests.get(id)
      if (request && request.id === requestId) {
        statusError.value = isGlitchvyApiError(err) ? err.message : 'Error al actualizar el estado'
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

  return {
    list,
    nextCursor,
    prevCursor,
    filters,
    detail,
    loading,
    detailLoading,
    listError,
    detailError,
    statusError,
    failedListCursor,
    queuedStatusIssues,
    fetchPage,
    loadDetail,
    setStatus,
    setFilters,
    replaceFilters,
    clearDetail,
  }
})
