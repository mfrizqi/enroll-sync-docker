import { useRef, useState } from 'react';
import type { DragEvent, FormEvent } from 'react';
import { api, messageOf } from '../api';
import type { PreviewMeta } from '../api';
import { formatBytes } from '../labels';

interface Props {
  onPreview: (meta: PreviewMeta) => void;
  onError: (message: string | null) => void;
}

export function Upload({ onPreview, onError }: Props) {
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [dragging, setDragging] = useState(false);
  const input = useRef<HTMLInputElement>(null);

  const choose = (f: File | undefined) => {
    onError(null);
    setFile(f ?? null);
  };

  const onDrop = (e: DragEvent<HTMLDivElement>) => {
    e.preventDefault();
    setDragging(false);
    choose(e.dataTransfer.files[0]);
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (file === null) {
      onError('Choose a CSV file first.');
      return;
    }
    setBusy(true);
    onError(null);
    try {
      onPreview(await api.uploadPreview(file));
    } catch (err) {
      onError(messageOf(err));
      setBusy(false);
    }
  };

  return (
    <section className="panel" aria-labelledby="upload-title">
      <h2 id="upload-title">Upload an enrolment export</h2>
      <p className="lede">
        We check every row and show you what would change. Nothing is written to the database until you apply.
      </p>

      <form onSubmit={submit} aria-busy={busy}>
        <div
          className={dragging ? 'drop active' : 'drop'}
          onDragOver={(e) => {
            e.preventDefault();
            setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={onDrop}
        >
          <input
            ref={input}
            id="csv"
            className="visually-hidden"
            type="file"
            accept=".csv,text/csv"
            onChange={(e) => choose(e.target.files?.[0])}
          />
          <label htmlFor="csv" className="button secondary">
            Choose CSV file
          </label>
          <p className="drop-text">
            {file === null ? 'or drop a file here' : (
              <>
                <strong>{file.name}</strong> ({formatBytes(file.size)})
              </>
            )}
          </p>
        </div>

        <p className="hint">
          Columns: email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at. Times are
          local to Pacific/Auckland.
        </p>

        <button type="submit" className="button primary" disabled={busy || file === null}>
          {busy ? 'Checking rows…' : 'Check file'}
        </button>
        <span className="visually-hidden" role="status">
          {busy ? 'Uploading and checking the file' : ''}
        </span>
      </form>
    </section>
  );
}
