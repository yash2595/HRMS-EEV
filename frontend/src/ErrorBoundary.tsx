// Recoverable page-error boundary (Dec 2026 audit).
//
// A render error in any lazy chunk used to white-screen the whole
// portal with no way back except a manual reload the user had to think
// of themselves. Routes (and each lazy chunk surface) now render inside
// this boundary: the user gets a plain explanation plus Reload / Try
// again actions, and the rest of the shell (navigation, sign out)
// stays alive.
import { Component, type ErrorInfo, type ReactNode } from 'react';

type ErrorBoundaryProps = {
  children: ReactNode;
  /** Shown in the fallback heading context, e.g. "This page". */
  label?: string;
  /** Injectable for tests; defaults to a full page reload. */
  onReload?: () => void;
};

type ErrorBoundaryState = { error: Error | null };

export class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
  state: ErrorBoundaryState = { error: null };

  static getDerivedStateFromError(error: Error): ErrorBoundaryState {
    return { error };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    // Keep a console trace for support; never surface internals in UI.
    console.error('E2V portal page error', error, info.componentStack);
  }

  private retry = (): void => {
    this.setState({ error: null });
  };

  private reload = (): void => {
    if (this.props.onReload) this.props.onReload();
    else window.location.reload();
  };

  render(): ReactNode {
    if (!this.state.error) return this.props.children;
    return (
      <section className="glass-card" role="alert" aria-label="Page error">
        <h2>{this.props.label ?? 'This page'} could not be displayed</h2>
        <p>
          Something went wrong while loading this part of the portal. Your
          attendance and saved work are not affected. Reload the page to
          recover; if it keeps happening, tell your administrator what you
          were doing when it appeared.
        </p>
        <div className="employee-actions">
          <button type="button" className="primary-button" onClick={this.reload}>
            Reload page
          </button>
          <button type="button" className="secondary-button" onClick={this.retry}>
            Try again
          </button>
        </div>
      </section>
    );
  }
}
