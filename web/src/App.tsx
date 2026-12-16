import { useState } from 'react';
import type { ApplyResult, PreviewMeta } from './api';
import { Result } from './components/Result';
import { Review } from './components/Review';
import { Upload } from './components/Upload';

type Stage = 'upload' | 'review' | 'done';

const STEPS: { stage: Stage; label: string }[] = [
  { stage: 'upload', label: 'Upload' },
  { stage: 'review', label: 'Review and apply' },
  { stage: 'done', label: 'Result' },
];

export function App() {
  const [stage, setStage] = useState<Stage>('upload');
  const [meta, setMeta] = useState<PreviewMeta | null>(null);
  const [result, setResult] = useState<ApplyResult | null>(null);
  const [error, setError] = useState<string | null>(null);

  const reset = () => {
    setStage('upload');
    setMeta(null);
    setResult(null);
    setError(null);
  };
  const current = STEPS.findIndex((s) => s.stage === stage);

  return (
    <div className="app">
      <header className="topbar">
        <h1>Enrolment Sync</h1>
        <ol className="steps" aria-label="Progress">
          {STEPS.map((s, i) => (
            <li key={s.stage} aria-current={i === current ? 'step' : undefined} className={i < current ? 'done' : undefined}>
              <span className="step-index">{i + 1}</span>
              {s.label}
            </li>
          ))}
        </ol>
      </header>

      <main>
        {error !== null && (
          <div className="alert" role="alert">
            <strong>Something needs attention.</strong> {error}
          </div>
        )}

        {stage === 'upload' && (
          <Upload
            onPreview={(m) => {
              setError(null);
              setMeta(m);
              setStage('review');
            }}
            onError={setError}
          />
        )}
        {stage === 'review' && meta !== null && (
          <Review
            meta={meta}
            onApplied={(r) => {
              setError(null);
              setResult(r);
              setStage('done');
            }}
            onReset={reset}
            onError={setError}
          />
        )}
        {stage === 'done' && meta !== null && result !== null && <Result meta={meta} result={result} onReset={reset} />}
      </main>
    </div>
  );
}
