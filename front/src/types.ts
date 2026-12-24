// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

export type Level = 'debug' | 'info' | 'warning' | 'error' | 'critical'

/**
 * The status of an event and the status of an issue live in the domain
 * of the statuses: the filter, the select and the badge of the admin
 * SPA read their options and their colour from there.
 */
import type { IssueStatus, Status } from '@/domain/issueStatus'

export type { IssueStatus, Status }

/** The columns the issue list can be sorted by. */
export type IssueSort = 'count' | 'users_affected' | 'first_seen_at' | 'last_seen_at'

export interface ErrorReportSummary {
  id: number
  project_id: number
  level: Level
  message: string
  type: string
  status: Status
  count: number
  last_seen_at: string
  first_seen_at: string
  /** The identifier of the event in the ingest payload. */
  event_id?: string
  /** The environment the event was reported from. */
  environment?: string
  /** The issue the event belongs to, when it was grouped. */
  issue_id?: number | null
  /**
   * The status of the issue the event belongs to. The detail endpoint
   * loads the relation, the list leaves it null.
   */
  issue_status?: IssueStatus | null
}

export interface ErrorReportDetail extends ErrorReportSummary {
  stack_trace: string | null
  breadcrumbs: Breadcrumb[]
  context: Record<string, unknown>
  tags: Record<string, string>
  screenshots: ScreenshotMeta[]
}

export interface CursorPage<T> {
  data: T[]
  next_cursor: string | null
  prev_cursor: string | null
}

/** The project a summary carries, when the relation was loaded. */
export interface IssueProject {
  id: number
  name: string
}

/** An issue: the group of the events that share a fingerprint. */
export interface IssueSummary {
  id: number
  project_id: number
  project: IssueProject | null
  fingerprint: string
  title: string
  level: Level
  status: IssueStatus
  /** The number of events of the group. */
  count: number
  /** The number of distinct users the group affected. */
  users_affected: number
  message: string
  type: string
  first_seen_at: string
  last_seen_at: string
  last_error_report_id: number | null
  created_at: string
  updated_at: string
}

/** The detail of an issue: the group plus its latest events. */
export interface IssueDetail extends IssueSummary {
  /** The latest events of the group, newest first. */
  events: ErrorReportDetail[]
  /** True when the group holds more events than the ones carried here. */
  events_truncated: boolean
}

export interface IssueFilters {
  level?: Level
  status?: IssueStatus
  search?: string
  project_id?: number
  sort?: IssueSort
  cursor?: string
  /** Page size sent as `per_page`, the parameter the API reads. */
  per_page?: number
}

export interface ErrorFilters {
  level?: Level
  status?: Status
  search?: string
  project_id?: number
  cursor?: string
  /** Page size sent as `per_page`, the parameter the API reads. */
  per_page?: number
}

export interface Breadcrumb {
  timestamp: string
  type: string
  category: string
  message: string
  data?: Record<string, unknown>
  level?: Level
}

export interface ScreenshotMeta {
  id: number
  error_report_id: number
  filename: string
  content_type: string
  size_bytes: number
  created_at: string
  url: string
}

export interface Project {
  id: number
  name: string
  slug: string
  created_at: string
  updated_at: string
  api_keys_count?: number
}

export interface ApiKey {
  id: number
  project_id: number
  name: string
  prefix: string
  last_used_at: string | null
  created_at: string
}

export interface CreateProjectRequest {
  name: string
}

export interface CreateApiKeyRequest {
  name: string
}

export interface CreateApiKeyResponse {
  api_key: ApiKey
  plaintext: string
}

/**
 * What the demo data seeding answered.
 *
 * The demo data is seeded in a project of the admin that is logged in,
 * and the answer says which project it was and how much data it holds.
 */
export interface DemoDataResult {
  project: {
    id: number
    name: string
    slug: string
  }
  issues: number
  events: number
}

export interface LoginRequest {
  email: string
  password: string
}

export interface LoginResponse {
  user: User
  /**
   * Bearer token, only for non-browser API clients. A browser session
   * authenticates with the httpOnly session cookie, so the SPA gets
   * `null` here and never has to store a credential.
   */
  token: string | null
}

export interface User {
  id: number
  email: string
  name: string
  created_at: string
  updated_at: string
}

export interface GlitchvyApiError {
  status: number
  code: string
  message: string
}