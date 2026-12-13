// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { OrientationAcknowledgement } from './OrientationAcknowledgement';

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

describe('OrientationAcknowledgement', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('renders the acknowledged state directly without a button when already acknowledged', () => {
    render(<OrientationAcknowledgement initialAcknowledgedAt="2026-12-13T10:00:00Z" />);
    expect(screen.queryByRole('button', { name: /I have completed the orientation/i })).toBeNull();
    expect(screen.getByText(/HR has been notified/i)).toBeTruthy();
  });

  it('posts the acknowledgement and shows the acknowledged state with HR notified', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.includes('/api/v1/onboarding/orientation/acknowledge')) {
        return jsonResponse({ data: { acknowledged_at_utc: '2026-12-13T10:05:00Z', notified: true } }, 201);
      }
      return jsonResponse({ data: {} });
    });

    render(<OrientationAcknowledgement initialAcknowledgedAt={null} />);
    const button = screen.getByRole('button', { name: /I have completed the orientation/i });
    fireEvent.click(button);

    await waitFor(() => expect(screen.getByText(/HR has been notified/i)).toBeTruthy());
    expect(screen.queryByRole('button', { name: /I have completed the orientation/i })).toBeNull();
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining('/api/v1/onboarding/orientation/acknowledge'),
      expect.objectContaining({ method: 'POST' }),
    );
  });

  it('shows the server message on 422 and keeps the button', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => jsonResponse(
      { message: 'Watch the full orientation video before acknowledging.' },
      422,
    ));
    render(<OrientationAcknowledgement initialAcknowledgedAt={null} />);
    fireEvent.click(screen.getByRole('button', { name: /I have completed the orientation/i }));
    await waitFor(() => expect(screen.getByRole('alert').textContent).toMatch(/Watch the full orientation video/i));
    expect(screen.getByRole('button', { name: /I have completed the orientation/i })).toBeTruthy();
  });
});
