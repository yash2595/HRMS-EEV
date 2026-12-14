// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ErrorBoundary } from './ErrorBoundary';
import { MfaEnrolNag, sessionExpiredMessage } from './App';

function Exploding(): never {
  throw new Error('chunk failed to load');
}

describe('ErrorBoundary', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders a recoverable page-error UI with a reload button instead of white-screening', () => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const onReload = vi.fn();
    render(
      <ErrorBoundary label="This page" onReload={onReload}>
        <Exploding />
      </ErrorBoundary>,
    );
    expect(screen.getByRole('alert')).toBeTruthy();
    expect(screen.getByText(/could not be displayed/i)).toBeTruthy();
    expect(screen.getByText(/attendance and saved work are not affected/i)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Reload page' }));
    expect(onReload).toHaveBeenCalledOnce();
  });

  it('renders children untouched when nothing throws', () => {
    render(
      <ErrorBoundary>
        <p>Healthy page</p>
      </ErrorBoundary>,
    );
    expect(screen.getByText('Healthy page')).toBeTruthy();
  });
});

describe('session expiry messaging', () => {
  it('maps session_replaced to the one-login explanation', () => {
    expect(sessionExpiredMessage({ code: 'session_replaced' }))
      .toBe('This account was signed in on another device. Sign in again to use this browser.');
  });

  it('keeps the generic message for other expiries', () => {
    expect(sessionExpiredMessage({ code: 'unauthenticated' })).toMatch(/session expired/i);
    expect(sessionExpiredMessage()).toMatch(/session expired/i);
    expect(sessionExpiredMessage(null)).toMatch(/session expired/i);
  });
});

describe('MFA grace nag', () => {
  afterEach(cleanup);

  it('renders a visible enrol prompt linking the enrol flow without blocking', () => {
    render(
      <MemoryRouter>
        <MfaEnrolNag enrolUrl="/security" />
      </MemoryRouter>,
    );
    expect(screen.getByText(/Set up multi-factor authentication/i)).toBeTruthy();
    const link = screen.getByRole('link', { name: 'Enrol MFA now' }) as HTMLAnchorElement;
    expect(link.getAttribute('href')).toBe('/security');
  });

  it('falls back to /security for a missing or unsafe enrol URL', () => {
    render(
      <MemoryRouter>
        <MfaEnrolNag enrolUrl="https://evil.example/phish" />
      </MemoryRouter>,
    );
    const link = screen.getByRole('link', { name: 'Enrol MFA now' }) as HTMLAnchorElement;
    expect(link.getAttribute('href')).toBe('/security');
  });
});
