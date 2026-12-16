import { api } from '../api';
import type { ApplyResult, PreviewMeta } from '../api';
import { ACTIONS, ActionIcon } from '../labels';

interface Props {
  meta: PreviewMeta;
  result: ApplyResult;
  onReset: () => void;
}

export function Result({ meta, result, onReset }: Props) {
  const { summary } = result;
  const written = summary.create + summary.update;

  return (
    <section className="panel" aria-labelledby="result-title">
      <h2 id="result-title">Import applied</h2>
      <p className="lede" role="status">
        {written === 0
          ? `${meta.filename} was already in the database. Nothing changed.`
          : `${written.toLocaleString()} enrolments written from ${meta.filename}.`}
      </p>

      <dl className="results">
        {ACTIONS.map((a) => (
          <div key={a.key} className={`result r-${a.key}`}>
            <dt>
              <ActionIcon action={a.key} /> {a.label}
            </dt>
            <dd>{summary[a.key].toLocaleString()}</dd>
          </div>
        ))}
      </dl>

      {result.guard_skipped > 0 && (
        <p className="note">
          {result.guard_skipped.toLocaleString()} rows were kept as they were because newer data arrived while the import was running.
        </p>
      )}

      <div className="actions">
        {meta.rejects_count > 0 && (
          <a className="button secondary" href={api.rejectsUrl(meta.id)} download="rejects.csv">
            Download rejects.csv ({meta.rejects_count.toLocaleString()} to fix)
          </a>
        )}
        <button type="button" className="button primary" onClick={onReset}>
          Import another file
        </button>
      </div>
    </section>
  );
}
