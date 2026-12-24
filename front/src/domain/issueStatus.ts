// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * The domain of the status of an issue.
 *
 * The status of an issue is one domain: the filter of the list, the
 * select of the detail, the badge of the list and the badge of the
 * detail read their options and their colour from here. A status cannot
 * be added to one of them and forgotten in the others.
 */

/**
 * The status of an issue: the status of an event plus `archived`.
 *
 * An issue is the group of the events that share a fingerprint, and a
 * group can be archived. An event cannot.
 */
export type IssueStatus = 'open' | 'in_progress' | 'resolved' | 'ignored' | 'archived'

/** The status of an event: the status of an issue without `archived`. */
export type Status = Exclude<IssueStatus, 'archived'>

export interface IssueStatusDomain {
  /** The label the admin reads. */
  label: string
  /** The colour of the badge that carries the status. */
  color: string
}

/** Every status of an issue, with its label and its colour. */
export const ISSUE_STATUSES: Record<IssueStatus, IssueStatusDomain> = {
  open: { label: 'Abierto', color: 'danger' },
  in_progress: { label: 'En progreso', color: 'warning' },
  resolved: { label: 'Resuelto', color: 'success' },
  ignored: { label: 'Ignorado', color: 'medium' },
  archived: { label: 'Archivado', color: 'medium' },
}

/** The statuses of an issue, in the order the admin reads them. */
export const ISSUE_STATUS_VALUES = Object.keys(ISSUE_STATUSES) as IssueStatus[]

/** The label of a status. */
export function issueStatusLabel(status: IssueStatus | Status | string): string {
  return ISSUE_STATUSES[status as IssueStatus]?.label ?? String(status)
}

/**
 * The colour of the badge that carries a status.
 *
 * A status the domain does not know is painted as a neutral one: the
 * badge of an unknown status is not a red one.
 */
export function issueStatusColor(status: IssueStatus | Status | string | null | undefined): string {
  if (!status) return 'medium'
  return ISSUE_STATUSES[status as IssueStatus]?.color ?? 'medium'
}
