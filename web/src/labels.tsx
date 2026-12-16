import type { Action, Reason, RowItem } from './api';

export const ACTIONS: { key: Action; label: string; hint: string }[] = [
  { key: 'create', label: 'Create', hint: 'New enrolments added to the database' },
  { key: 'update', label: 'Update', hint: 'Stored enrolments that will change' },
  { key: 'unchanged', label: 'Unchanged', hint: 'Already match the database' },
  { key: 'skip', label: 'Skip', hint: 'Not imported' },
  { key: 'conflict', label: 'Conflict', hint: 'Same person and course with different roles' },
];

export const REASON_LABEL: Record<Reason, string> = {
  ok: 'Valid',
  invalid_email: 'Invalid email',
  missing_field: 'Missing or invalid field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before start',
  role_conflict_in_file: 'Role conflict in file',
  stale_source: 'Older than existing data',
  duplicate_in_file: 'Duplicate in file',
};

const FIELD_LABEL: Record<string, string> = {
  role: 'role',
  first_name: 'first name',
  last_name: 'last name',
  starts_at: 'start date',
  ends_at: 'end date',
  status: 'status',
  source_updated_at: 'source timestamp',
};

export function describeRow(row: RowItem): string {
  if (row.problems.length > 0) return row.problems.map((p) => p.message).join('. ');
  if (row.action === 'update') return `Changes ${row.changes.map((c) => FIELD_LABEL[c] ?? c).join(', ')}`;
  if (row.detail === 'stale_vs_db') return 'The database has newer data for this enrolment, so it is kept as is.';
  if (row.action === 'conflict') return 'This email and course appear in the file with different roles.';
  if (row.reason === 'stale_source') return 'An earlier row for this enrolment in the file is newer; this one is ignored.';
  if (row.reason === 'duplicate_in_file') return 'An earlier row in the file already covers this enrolment.';
  if (row.action === 'unchanged') return 'Matches what is already stored.';
  return '';
}

export function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1048576) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1048576).toFixed(1)} MB`;
}

const ICON_PATHS: Record<Action, JSX.Element> = {
  create: <path d="M8 3v10M3 8h10" />,
  update: <path d="M3 8h10M9 4l4 4-4 4" />,
  unchanged: <path d="M3 6h10M3 10h10" />,
  skip: (
    <>
      <circle cx="8" cy="8" r="5" />
      <path d="M4.5 11.5l7-7" />
    </>
  ),
  conflict: <path d="M8 2.5l6 10.5H2zM8 7v3M8 11.6v.1" />,
};

export function ActionIcon({ action }: { action: Action }) {
  return (
    <svg className="icon" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {ICON_PATHS[action]}
    </svg>
  );
}
