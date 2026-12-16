import { useEffect, useMemo, useState } from 'react';
import { api, messageOf } from '../api';
import type { Action, ApplyResult, PreviewMeta, Reason, RowsPage } from '../api';
import { ACTIONS, ActionIcon, REASON_LABEL, describeRow } from '../labels';

const PER_PAGE = 50;

interface Props {
  meta: PreviewMeta;
  onApplied: (result: ApplyResult) => void;
  onReset: () => void;
  onError: (message: string | null) => void;
}

export function Review({ meta, onApplied, onReset, onError }: Props) {
  const [action, setAction] = useState<Action | ''>('');
  const [reason, setReason] = useState<Reason | ''>('');
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<RowsPage | null>(null);
  const [loading, setLoading] = useState(true);
  const [version, setVersion] = useState(0);
  const [confirming, setConfirming] = useState(false);
  const [applying, setApplying] = useState(false);

  const { summary } = meta;
  const writable = summary.create + summary.update;

  const reasonOptions = useMemo(() => {
    const byReason = new Map<Reason, number>();
    for (const [key, n] of Object.entries(meta.reasons)) {
      const r = key.split(':')[1] as Reason;
      byReason.set(r, (byReason.get(r) ?? 0) + n);
    }
    return [...byReason.entries()];
  }, [meta.reasons]);

  useEffect(() => {
    const t = window.setTimeout(() => {
      setQ(search);
      setPage(1);
    }, 300);
    return () => window.clearTimeout(t);
  }, [search]);

  useEffect(() => {
    const ctrl = new AbortController();
    setLoading(true);
    api
      .rows(meta.id, { action, reason, q, page, perPage: PER_PAGE }, ctrl.signal)
      .then((d) => {
        setData(d);
        setVersion((v) => v + 1);
        setLoading(false);
        onError(null);
      })
      .catch((e: unknown) => {
        if (ctrl.signal.aborted) return;
        setLoading(false);
        onError(messageOf(e));
      });
    return () => ctrl.abort();
  }, [meta.id, action, reason, q, page, onError]);

  const pickAction = (a: Action | '') => {
    setAction(a === action ? '' : a);
    setPage(1);
  };

  const apply = async () => {
    setApplying(true);
    try {
      onApplied(await api.apply(meta.id));
    } catch (e) {
      onError(messageOf(e));
      setApplying(false);
      setConfirming(false);
    }
  };

  const total = data?.total ?? 0;
  const from = total === 0 ? 0 : (page - 1) * PER_PAGE + 1;
  const to = Math.min(page * PER_PAGE, total);
  const lastPage = Math.max(1, Math.ceil(total / PER_PAGE));
  const filtered = action !== '' || reason !== '' || q !== '';

  return (
    <section className="panel" aria-labelledby="review-title">
      <div className="panel-head">
        <div>
          <h2 id="review-title">Review {meta.filename}</h2>
          <p className="lede">
            {summary.total.toLocaleString()} rows checked. This is a preview: the database has not been changed.
          </p>
        </div>
        {meta.rejects_count > 0 && (
          <a className="button secondary" href={api.rejectsUrl(meta.id)} download="rejects.csv">
            Download rejects.csv ({meta.rejects_count.toLocaleString()} to fix)
          </a>
        )}
      </div>

      <div className="proportion" role="group" aria-label="Share of rows by action" data-filtered={action !== ''}>
        {ACTIONS.filter((a) => summary[a.key] > 0).map((a) => (
          <button
            key={a.key}
            type="button"
            className={`seg seg-${a.key}`}
            style={{ flexGrow: summary[a.key] }}
            aria-pressed={action === a.key}
            aria-label={`${a.label}: ${summary[a.key]} rows. Filter by this action`}
            title={`${a.label}: ${summary[a.key].toLocaleString()}`}
            onClick={() => pickAction(a.key)}
          />
        ))}
      </div>

      <div className="filters" role="group" aria-label="Filter by action">
        <button type="button" className="filter" aria-pressed={action === ''} onClick={() => pickAction('')}>
          All rows <span className="count">{summary.total.toLocaleString()}</span>
        </button>
        {ACTIONS.map((a) => (
          <button
            key={a.key}
            type="button"
            className={`filter f-${a.key}`}
            aria-pressed={action === a.key}
            title={a.hint}
            onClick={() => pickAction(a.key)}
          >
            <ActionIcon action={a.key} /> {a.label} <span className="count">{summary[a.key].toLocaleString()}</span>
          </button>
        ))}
      </div>

      <div className="controls">
        <label>
          Reason
          <select
            value={reason}
            onChange={(e) => {
              setReason(e.target.value as Reason | '');
              setPage(1);
            }}
          >
            <option value="">Any reason</option>
            {reasonOptions.map(([r, n]) => (
              <option key={r} value={r}>
                {REASON_LABEL[r]} ({n.toLocaleString()})
              </option>
            ))}
          </select>
        </label>
        <label>
          Search by email
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="name@example.com" />
        </label>
        {filtered && (
          <button
            type="button"
            className="button quiet"
            onClick={() => {
              setAction('');
              setReason('');
              setSearch('');
              setQ('');
              setPage(1);
            }}
          >
            Clear filters
          </button>
        )}
      </div>

      <div className="tablewrap" role="region" aria-label="Preview rows" tabIndex={0} aria-busy={loading}>
        <table className="data">
          <caption className="visually-hidden">Every row of the file with what the import would do</caption>
          <thead>
            <tr>
              <th scope="col" className="num">Line</th>
              <th scope="col">Action</th>
              <th scope="col">Reason</th>
              <th scope="col">Person and course</th>
              <th scope="col">What happens</th>
            </tr>
          </thead>
          <tbody key={version} className="rows-in">
            {data?.rows.map((r) => (
              <tr key={r.line} className={`row row-${r.action}`}>
                <td className="num">{r.line}</td>
                <td>
                  <span className={`chip c-${r.action}`}>
                    <ActionIcon action={r.action} /> {ACTIONS.find((a) => a.key === r.action)?.label}
                  </span>
                </td>
                <td>
                  {REASON_LABEL[r.reason]}
                  <br />
                  <code className="code">{r.reason}</code>
                </td>
                <td>
                  <span className="who">{r.email || 'No email'}</span>
                  <br />
                  <span className="muted">
                    {[r.course_code, r.role, r.status].filter((x) => x !== '').join(', ')}
                  </span>
                </td>
                {/* <td>{describeRow(r)}</td> */}
                <td dangerouslySetInnerHTML={{ __html: describeRow(r) }}></td>
              </tr>
            ))}
            {data !== null && data.rows.length === 0 && (
              <tr>
                <td colSpan={5} className="empty">
                  <div style={{padding: "1rem 0"}}>
                  No rows match these filters. Clear a filter to see more.
                  </div>
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>

      <nav className="pager" aria-label="Pages">
        <span role="status">
          {total === 0 ? 'No rows' : `Showing ${from.toLocaleString()} to ${to.toLocaleString()} of ${total.toLocaleString()}`}
        </span>
        <span className="pager-buttons">
          <button type="button" className="button secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>
            Previous
          </button>
          <button type="button" className="button secondary" disabled={page >= lastPage} onClick={() => setPage(page + 1)}>
            Next
          </button>
        </span>
      </nav>

      <div className="applybar">
        {!confirming ? (
          <>
            <p>
              {writable === 0
                ? 'Nothing to write: no rows would be created or updated.'
                : `Applying creates ${summary.create.toLocaleString()} and updates ${summary.update.toLocaleString()} enrolments. Skipped, conflicting and unchanged rows are not written.`}
            </p>
            <div className="actions">
              <button type="button" className="button quiet" onClick={onReset}>
                Upload a different file
              </button>
              <button type="button" className="button primary" disabled={writable === 0} onClick={() => setConfirming(true)}>
                Apply import
              </button>
            </div>
          </>
        ) : (
          <>
            <p role="alert">
              <strong>Apply this import?</strong> {writable.toLocaleString()} enrolments will be written. This cannot be undone from here.
            </p>
            <div className="actions">
              <button type="button" className="button quiet" disabled={applying} onClick={() => setConfirming(false)}>
                Keep reviewing
              </button>
              <button type="button" className="button primary" disabled={applying} onClick={apply}>
                {applying ? 'Applying…' : 'Apply import now'}
              </button>
            </div>
          </>
        )}
      </div>
    </section>
  );
}
