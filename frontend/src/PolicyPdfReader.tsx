import { useEffect, useRef, useState, type ReactNode } from 'react';

type Props = { blob: Blob; title: string; readCompleted: boolean; onReachedEnd: () => Promise<boolean>; footer?: ReactNode };

export function PolicyPdfReader({ blob, title, readCompleted, onReachedEnd, footer }: Props) {
  const pagesRef = useRef<HTMLDivElement>(null);
  const [pageCount, setPageCount] = useState(0);
  const [error, setError] = useState('');
  const [reachedEnd, setReachedEnd] = useState(false);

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
      if (!cancelled) setError('This PDF could not be displayed. Ask HR to reupload the policy, then retry.');
    });

    return () => { cancelled = true; pagesContainer?.replaceChildren(); };
  }, [blob]);

  return <div className="policy-pdf-reader">
    <div className="policy-pdf-toolbar">
      <strong>{title}</strong>
      <span>{pageCount > 0 ? `${pageCount} ${pageCount === 1 ? 'page' : 'pages'}` : 'Loading…'} · {readCompleted ? 'Ready for acceptance' : reachedEnd ? 'Saving progress…' : 'Scroll to last page'}</span>
    </div>
    {pageCount === 0 && !error && <p role="status" className="dashboard-empty">Loading policy PDF…</p>}
    {error && <p className="form-error" role="alert">{error}</p>}
    <div className="policy-pdf-viewport" tabIndex={0} role="region" aria-label={`${title} PDF pages`}
      onScroll={(event) => {
        const view = event.currentTarget;
        if (!pageCount || readCompleted || reachedEnd || view.scrollTop < 20) return;
        const threshold = footer ? 180 : 12;
        if (view.scrollTop + view.clientHeight >= view.scrollHeight - threshold) {
          setReachedEnd(true);
          void onReachedEnd().then((saved) => { if (!saved) setReachedEnd(false); });
        }
      }}>
      <div ref={pagesRef} className="policy-pdf-pages" />
      {pageCount > 0 && <div className="policy-pdf-end">End of document · {pageCount} {pageCount === 1 ? 'page' : 'pages'}</div>}
      {pageCount > 0 && footer && <div className="policy-pdf-footer">{footer}</div>}
    </div>
    <p className="policy-pdf-status" role="status">{readCompleted ? 'Last page reached. Ready for acceptance.'
      : reachedEnd ? 'Saving reading progress…' : 'Scroll inside the PDF to its last page to continue.'}</p>
  </div>;
}
