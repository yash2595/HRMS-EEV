import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';

type Props = { blob: Blob; title: string; readCompleted: boolean; onReachedEnd: () => Promise<boolean>; footer?: ReactNode };

type PdfViewportMetrics = { scrollTop: number; clientHeight: number; scrollHeight: number };

/** True when the whole document already fits the viewport (short PDF):
 * there is nothing to scroll, so it must count as read instead of
 * leaving the employee stuck waiting for a scroll that cannot happen. */
function pdfFitsViewport({ clientHeight, scrollHeight }: PdfViewportMetrics): boolean {
  return scrollHeight > 0 && scrollHeight <= clientHeight + 12;
}

/** True when the reader has reached (or cannot scroll past) the end. */
function pdfReachedEnd(metrics: PdfViewportMetrics, threshold: number): boolean {
  if (metrics.scrollHeight <= 0) return false;
  return pdfFitsViewport(metrics)
    || metrics.scrollTop + metrics.clientHeight >= metrics.scrollHeight - threshold;
}

export function PolicyPdfReader({ blob, title, readCompleted, onReachedEnd, footer }: Props) {
  const pagesRef = useRef<HTMLDivElement>(null);
  const viewportRef = useRef<HTMLDivElement>(null);
  const [pageCount, setPageCount] = useState(0);
  const [error, setError] = useState('');
  const [reachedEnd, setReachedEnd] = useState(false);
  const [saveFailed, setSaveFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  const saveReachedEnd = useCallback(() => {
    setReachedEnd(true);
    setSaveFailed(false);
    void onReachedEnd()
      .then((saved) => {
        if (!saved) { setReachedEnd(false); setSaveFailed(true); }
      })
      .catch(() => { setReachedEnd(false); setSaveFailed(true); });
  }, [onReachedEnd]);

  const checkReachedEnd = useCallback(() => {
    const view = viewportRef.current;
    if (!view || pageCount === 0 || readCompleted || reachedEnd) return;
    const threshold = footer ? 180 : 12;
    if (pdfReachedEnd(view, threshold)) saveReachedEnd();
  }, [footer, pageCount, readCompleted, reachedEnd, saveReachedEnd]);

  // Short PDFs (1–2 pages) may fit the viewport entirely: no scroll
  // event ever fires, so check once rendered and on resize too.
  useEffect(() => {
    if (pageCount === 0) return undefined;
    const frame = window.requestAnimationFrame(checkReachedEnd);
    window.addEventListener('resize', checkReachedEnd);
    return () => { window.cancelAnimationFrame(frame); window.removeEventListener('resize', checkReachedEnd); };
  }, [pageCount, checkReachedEnd]);

  useEffect(() => {
    let cancelled = false;
    const pagesContainer = pagesRef.current;
    pagesContainer?.replaceChildren();

    void (async () => {
      const pdfjs = await import('pdfjs-dist');
      pdfjs.GlobalWorkerOptions.workerSrc = new URL('pdfjs-dist/build/pdf.worker.min.mjs', import.meta.url).toString();
      const task = pdfjs.getDocument({ data: new Uint8Array(await blob.arrayBuffer()) });
      const pdf = await task.promise;
      try {
        for (let number = 1; number <= pdf.numPages; number += 1) {
          if (cancelled) return;
          const page = await pdf.getPage(number);
          const container = pagesContainer;
          if (!container) return;
          const base = page.getViewport({ scale: 1 });
          const availableWidth = Math.max(320, container.clientWidth - 36);
          const scale = Math.min(1.35, Math.max(0.45, availableWidth / base.width));
          const viewport = page.getViewport({ scale: scale * Math.min(window.devicePixelRatio || 1, 2) });
          const canvas = document.createElement('canvas');
          canvas.width = Math.ceil(viewport.width);
          canvas.height = Math.ceil(viewport.height);
          canvas.style.width = `${Math.ceil(base.width * scale)}px`;
          canvas.style.height = `${Math.ceil(base.height * scale)}px`;
          canvas.setAttribute('aria-hidden', 'true');
          const wrapper = document.createElement('section');
          wrapper.className = 'policy-pdf-page';
          wrapper.setAttribute('aria-label', `Page ${number} of ${pdf.numPages}`);
          wrapper.append(canvas);
          container.append(wrapper);
          const context = canvas.getContext('2d');
          if (!context) throw new Error('PDF canvas is unavailable.');
          await page.render({ canvas, canvasContext: context, viewport }).promise;
          const content = await page.getTextContent();
          const accessibleText = document.createElement('div');
          accessibleText.className = 'sr-only';
          accessibleText.textContent = content.items.map((item) => 'str' in item ? item.str : '').join(' ');
          wrapper.append(accessibleText);
        }
        if (!cancelled) setPageCount(pdf.numPages);
      } finally {
        await task.destroy();
      }
    })().catch(() => {
      if (!cancelled) setError('This PDF could not be displayed in the reader. Please use “Retry loading PDF” below; if it still fails, contact HR.');
    });

    return () => { cancelled = true; pagesContainer?.replaceChildren(); };
  }, [blob, attempt]);

  return <div className="policy-pdf-reader">
    <div className="policy-pdf-toolbar">
      <strong>{title}</strong>
      <span>{pageCount > 0 ? `${pageCount} ${pageCount === 1 ? 'page' : 'pages'}` : 'Loading…'} · {readCompleted ? 'Ready for acceptance' : reachedEnd ? 'Saving progress…' : saveFailed ? 'Progress not saved yet' : 'Scroll to last page'}</span>
    </div>
    {pageCount === 0 && !error && <p role="status" className="dashboard-empty">Loading policy PDF…</p>}
    {error && <div className="status-action-row">
      <p className="form-error" role="alert">{error}</p>
      <button type="button" className="secondary-button" onClick={() => {
        setError(''); setPageCount(0); setReachedEnd(false); setSaveFailed(false);
        setAttempt((value) => value + 1);
      }}>
        Retry loading PDF
      </button>
    </div>}
    <div ref={viewportRef} className="policy-pdf-viewport" tabIndex={0} role="region" aria-label={`${title} PDF pages`}
      onScroll={checkReachedEnd}>
      <div ref={pagesRef} className="policy-pdf-pages" />
      {pageCount > 0 && <div className="policy-pdf-end">End of document · {pageCount} {pageCount === 1 ? 'page' : 'pages'}</div>}
      {pageCount > 0 && footer && <div className="policy-pdf-footer">{footer}</div>}
    </div>
    {saveFailed && !readCompleted && <div className="status-action-row">
      <p className="form-error" role="alert">Your reading progress could not be saved. Please retry — acceptance unlocks only after it is saved.</p>
      <button type="button" className="secondary-button" onClick={saveReachedEnd}>
        Retry saving progress
      </button>
    </div>}
    <p className="policy-pdf-status" role="status">{readCompleted ? 'Last page reached. Ready for acceptance.'
      : reachedEnd ? 'Saving reading progress…'
        : saveFailed ? 'Reading progress is not saved yet — use “Retry saving progress” above.'
          : 'Scroll inside the PDF to its last page to continue. Short documents that fit on screen complete automatically.'}</p>
  </div>;
}

type VideoProps = {
  blob: Blob;
  title: string;
  readCompleted: boolean;
  onWatchedToEnd: () => Promise<boolean>;
  footer?: ReactNode;
};

/**
 * MP4 policy reader: same contract as PolicyPdfReader. The policy counts
 * as read only after playback reaches the end (or the final 2 seconds,
 * in case the browser drops the ended event); a load/playback failure
 * shows an explicit retry instead of leaving the employee stuck.
 */
export function PolicyVideoReader({ blob, title, readCompleted, onWatchedToEnd, footer }: VideoProps) {
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [reachedEnd, setReachedEnd] = useState(false);
  const [saveFailed, setSaveFailed] = useState(false);
  const [nearEnd, setNearEnd] = useState(false);
  // attempt is a deliberate dependency: retry recreates the object URL.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const url = useMemo(() => URL.createObjectURL(blob), [blob, attempt]);

  useEffect(() => () => URL.revokeObjectURL(url), [url]);

  const saveWatched = useCallback(() => {
    setReachedEnd(true);
    setSaveFailed(false);
    void onWatchedToEnd()
      .then((saved) => {
        if (!saved) { setReachedEnd(false); setSaveFailed(true); }
      })
      .catch(() => { setReachedEnd(false); setSaveFailed(true); });
  }, [onWatchedToEnd]);

  const done = readCompleted || reachedEnd;
  return <div className="policy-pdf-reader">
    <div className="policy-pdf-toolbar">
      <strong>{title}</strong>
      <span>{readCompleted ? 'Ready for acceptance' : reachedEnd ? 'Saving progress…' : saveFailed ? 'Progress not saved yet' : 'Watch the full video'}</span>
    </div>
    {error
      ? <div className="status-action-row">
          <p className="form-error" role="alert">{error}</p>
          <button type="button" className="secondary-button" onClick={() => {
            setError(''); setNearEnd(false); setAttempt((value) => value + 1);
          }}>Retry loading video</button>
        </div>
      : <video
            key={attempt}
            className="orientation-video"
            src={url}
            controls
            playsInline
            preload="metadata"
            aria-label={`${title} policy video`}
            onError={() => setError('This policy video could not be played. Please use “Retry loading video” below; if it still fails, contact HR.')}
            onTimeUpdate={(event) => {
              const el = event.currentTarget;
              if (Number.isFinite(el.duration) && el.duration > 0 && el.currentTime >= el.duration - 2) {
                setNearEnd(true);
              }
            }}
            onEnded={() => { if (!done) saveWatched(); }}
          />}
    {!done && nearEnd && !error && <div className="status-action-row">
      <p className="status" role="status">You have reached the end of this video.</p>
      <button type="button" className="secondary-button" onClick={saveWatched}>
        I have watched this video fully
      </button>
    </div>}
    {saveFailed && !readCompleted && <div className="status-action-row">
      <p className="form-error" role="alert">Your viewing progress could not be saved. Please retry — acceptance unlocks only after it is saved.</p>
      <button type="button" className="secondary-button" onClick={saveWatched}>
        Retry saving progress
      </button>
    </div>}
    <p className="policy-pdf-status" role="status">{readCompleted ? 'Video watched fully. Ready for acceptance.'
      : reachedEnd ? 'Saving viewing progress…'
        : saveFailed ? 'Viewing progress is not saved yet — use “Retry saving progress” above.'
          : 'Watch this policy video to the end to continue.'}</p>
    {footer && <div className="policy-pdf-footer">{footer}</div>}
  </div>;
}
