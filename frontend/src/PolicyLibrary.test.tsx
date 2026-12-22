// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmployeePolicyLibrary, PolicyManagement } from './PolicyLibrary';

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function renderWithClient(node: React.ReactNode) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={queryClient}>{node}</QueryClientProvider>);
}

const mp4Policy = {
  id: 7, policy_type: 'company_policy', version: '2026.2', title: 'New company policy',
  media_type: 'mp4', original_filename: 'policy.mp4', size_bytes: 2048,
  mandatory: true, accepted: false, read_completed: false,
  content_url: '/api/v1/onboarding/policies/7/content',
};

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('EmployeePolicyLibrary read + accept', () => {
  it('lets an active employee watch a new mandatory MP4 policy and accept it', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:policy-video');
    URL.revokeObjectURL = vi.fn();
    const calls: Array<{ url: string; method: string; body: string }> = [];
    let accepted = false;
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: String(init?.body ?? '') });
      if (url.endsWith('/content')) {
        return new Response(new Blob(['fake-mp4'], { type: 'video/mp4' }), {
          status: 200, headers: { 'Content-Type': 'video/mp4' },
        });
      }
      if (url.endsWith('/read')) return jsonResponse({ data: { policy_id: 7, read_completed: true } });
      if (url.endsWith('/accept')) {
        accepted = true;
        return jsonResponse({ data: { policy_id: 7, accepted: true } });
      }
      return jsonResponse({ data: { policies: [{ ...mp4Policy, accepted }] } });
    });
    renderWithClient(<EmployeePolicyLibrary />);

    expect(await screen.findByText(/1 required policy needs your review and acceptance/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Watch and accept' }));

    const video = await screen.findByLabelText('New company policy policy video');
    const acceptButton = screen.getByRole('button', { name: 'Accept this policy' });
    expect((acceptButton as HTMLButtonElement).disabled).toBe(true);

    fireEvent.ended(video);
    await waitFor(() => {
      const read = calls.find((call) => call.url.endsWith('/read'));
      expect(read).toBeTruthy();
      expect(JSON.parse(read!.body)).toEqual({ video_completed: true });
    });

    const checkbox = await screen.findByLabelText(/I have watched and accept this policy/);
    await waitFor(() => expect((checkbox as HTMLInputElement).disabled).toBe(false));
    fireEvent.click(checkbox);
    await waitFor(() => expect((acceptButton as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(acceptButton);

    await waitFor(() => {
      expect(calls.some((call) => call.method === 'POST' && call.url.endsWith('/accept'))).toBe(true);
    });
    expect(await screen.findByText(/accepted\. Thank you/)).toBeTruthy();
  });

  it('shows an error with retry instead of a false-empty list', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(
      jsonResponse({ message: 'Service unavailable.' }, 503),
    );
    renderWithClient(<EmployeePolicyLibrary />);
    expect(await screen.findByText(/Company policies could not be loaded/)).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Retry' })).toBeTruthy();
    expect(screen.queryByText('No published policies are available.')).toBeNull();
  });
});

describe('PolicyManagement copy', () => {
  it('does not claim uploads are scanned before saving', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ data: { policies: [] } }));
    renderWithClient(<PolicyManagement />);
    expect(await screen.findByText(/checked for file type, size and content before saving/)).toBeTruthy();
    expect(screen.queryByText(/scanned before saving/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Upload private draft' })).toBeTruthy();
  });
});
