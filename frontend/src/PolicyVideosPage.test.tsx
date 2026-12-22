// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  embedUrlWithStart,
  filterPolicyVideos,
  formatVideoDuration,
  PolicyVideosPage,
  policyVideosFromResponse,
  validatePolicyVideoFile,
  validatePolicyVideoUrl,
} from './PolicyVideosPage';

const payload = {
  data: [
    {
      id: 1, slug: 'trailer', episode_code: 'Trailer', title: 'E2V Policy Series Trailer',
      description: 'Introduction', sort_order: 0, video_url: null, source_type: null, video_kind: null, current_version: null,
      embed_url: null, duration_seconds: null, progress: null,
    },
    {
      id: 5, slug: 'leave', episode_code: 'E4', title: 'Leave',
      description: 'Leave types and how to apply', sort_order: 4,
      video_url: 'https://www.youtube.com/watch?v=abcDEF123_-', source_type: 'link', video_kind: 'youtube', current_version: 2,
      embed_url: 'https://www.youtube-nocookie.com/embed/abcDEF123_-?rel=0&enablejsapi=1',
      duration_seconds: 150,
      progress: {
        policy_video_id: 5, watched_seconds: 75, last_position_seconds: 75,
        duration_seconds: 150, percent: 50, completed: false,
      },
    },
    {
      id: 11, slug: 'pay', episode_code: 'E10', title: 'Pay',
      description: 'Salary and pay cycle', sort_order: 10,
      video_url: '/api/v1/policy-videos/11/content', source_type: 'upload', video_kind: 'upload', current_version: 3, original_filename: 'pay.mp4', size_bytes: 2048,
      embed_url: null, duration_seconds: 140,
      progress: {
        policy_video_id: 11, watched_seconds: 140, last_position_seconds: 140,
        duration_seconds: 140, percent: 100, completed: true,
      },
    },
  ],
  meta: { can_manage: false, total: 14, available: 2, completed: 1, max_upload_mb: 500 },
};

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

function renderPage(role: 'Employee' | 'HR' = 'Employee') {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <PolicyVideosPage role={role} />
    </QueryClientProvider>,
  );
}

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('policy video helpers', () => {
  it('parses the list payload and degrades on bad rows', () => {
    const parsed = policyVideosFromResponse(payload);
    expect(parsed.videos).toHaveLength(3);
    expect(parsed.canManage).toBe(false);
    expect(parsed.completed).toBe(1);
    expect(policyVideosFromResponse({ data: [{ id: 'bad' }] }).videos).toEqual([]);
    expect(policyVideosFromResponse(null).videos).toEqual([]);
  });

  it('filters by search text and progress state', () => {
    const { videos } = policyVideosFromResponse(payload);
    expect(filterPolicyVideos(videos, 'leave', 'all').map((v) => v.slug)).toEqual(['leave']);
    expect(filterPolicyVideos(videos, '', 'coming_soon').map((v) => v.slug)).toEqual(['trailer']);
    expect(filterPolicyVideos(videos, '', 'in_progress').map((v) => v.slug)).toEqual(['leave']);
    expect(filterPolicyVideos(videos, '', 'completed').map((v) => v.slug)).toEqual(['pay']);
  });

  it('validates https YouTube / MP4 links only', () => {
    expect(validatePolicyVideoUrl('https://www.youtube.com/watch?v=abcDEF123_-')).toBeNull();
    expect(validatePolicyVideoUrl('https://youtu.be/abcDEF123_-')).toBeNull();
    expect(validatePolicyVideoUrl('https://hrms.e2vllp.com/videos/x.mp4')).toBeNull();
    expect(validatePolicyVideoUrl('')).toBeNull();
    expect(validatePolicyVideoUrl('http://www.youtube.com/watch?v=abcDEF123_-')).not.toBeNull();
    expect(validatePolicyVideoUrl('https://example.com/page')).not.toBeNull();
    expect(validatePolicyVideoUrl('javascript:alert(1)')).not.toBeNull();
  });

  it('validates upload file type and size', () => {
    expect(validatePolicyVideoFile(new File(['x'], 'leave.mp4'), 500)).toBeNull();
    expect(validatePolicyVideoFile(new File(['x'], 'leave.webm'), 500)).toBeNull();
    expect(validatePolicyVideoFile(new File(['x'], 'leave.mov'), 500)).not.toBeNull();
    expect(validatePolicyVideoFile(
      new File([new Uint8Array(2 * 1024 * 1024)], 'leave.mp4'), 1,
    )).toContain('1 MB');
  });

  it('builds resume embed URLs and formats durations', () => {
    expect(embedUrlWithStart('https://www.youtube-nocookie.com/embed/x?rel=0', 75))
      .toBe('https://www.youtube-nocookie.com/embed/x?rel=0&start=75');
    expect(embedUrlWithStart('https://www.youtube-nocookie.com/embed/x?rel=0', 3))
      .toBe('https://www.youtube-nocookie.com/embed/x?rel=0');
    expect(formatVideoDuration(150)).toBe('2:30');
    expect(formatVideoDuration(null)).toBe('Coming soon');
  });
});

describe('PolicyVideosPage', () => {
  it('lists chapters with progress, coming-soon state and search/filter', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse(payload));
    renderPage();

    expect(await screen.findByRole('heading', { name: 'Policy videos' })).toBeTruthy();
    expect(await screen.findByText('E4 · Leave')).toBeTruthy();
    expect(screen.getByText(/50% watched/)).toBeTruthy();
    expect(screen.getByText(/Resume at 1:15/)).toBeTruthy();
    expect(screen.getByText(/Coming soon — this chapter video is not published yet/)).toBeTruthy();
    expect(screen.getByText(/1 of 14 chapters completed · 2 available/)).toBeTruthy();
    // Employee cannot edit links or upload/remove videos.
    expect(screen.queryByLabelText(/Video link \(Admin\/HR\)/)).toBeNull();
    expect(screen.queryByLabelText(/video file \(Admin\/HR\)/)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Remove video' })).toBeNull();
    expect(screen.getByText(/Version 3/)).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Search chapters'), { target: { value: 'pay' } });
    await waitFor(() => expect(screen.queryByText('E4 · Leave')).toBeNull());
    expect(screen.getByText('E10 · Pay')).toBeTruthy();

    fireEvent.change(screen.getByLabelText('Search chapters'), { target: { value: '' } });
    fireEvent.change(screen.getByLabelText('Show'), { target: { value: 'completed' } });
    await waitFor(() => expect(screen.queryByText('Trailer · E2V Policy Series Trailer')).toBeNull());
    expect(screen.getByText('E10 · Pay')).toBeTruthy();
  });

  it('plays a YouTube chapter with resume start and saves completion', async () => {
    const calls: Array<{ url: string; method: string; body: string }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: String(init?.body ?? '') });
      if (url.endsWith('/progress')) {
        return jsonResponse({
          data: {
            policy_video_id: 5, watched_seconds: 150, last_position_seconds: 150,
            duration_seconds: 150, percent: 100, completed: true,
          },
        });
      }
      return jsonResponse(payload);
    });
    renderPage();

    fireEvent.click(await screen.findByRole('button', { name: 'Resume video' }));
    const frame = await screen.findByTitle('Policy video: Leave');
    expect(frame.getAttribute('src')).toContain('youtube-nocookie.com/embed/abcDEF123_-');
    expect(frame.getAttribute('src')).toContain('start=75');

    fireEvent.click(screen.getByRole('button', { name: 'Mark as completed' }));
    await waitFor(() => {
      expect(calls.some((call) => call.method === 'PUT'
        && call.url === '/api/v1/policy-videos/5/progress'
        && JSON.parse(call.body).completed === true)).toBe(true);
    });
    expect(await screen.findByText(/marked as completed/)).toBeTruthy();
  });

  it('lets HR save a chapter link and rejects an invalid one client-side', async () => {
    const hrPayload = { ...payload, meta: { ...payload.meta, can_manage: true } };
    const calls: Array<{ url: string; method: string; body: string }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: String(init?.body ?? '') });
      return jsonResponse(init?.method === 'PATCH' ? { data: payload.data[0] } : hrPayload);
    });
    renderPage('HR');

    const inputs = await screen.findAllByLabelText(/Video link \(Admin\/HR\)/);
    expect(inputs).toHaveLength(3);

    fireEvent.change(inputs[0], { target: { value: 'http://example.com/x.mp4' } });
    fireEvent.click(screen.getAllByRole('button', { name: 'Save link' })[0]);
    expect(await screen.findByText(/valid https YouTube URL or https hosted MP4/)).toBeTruthy();
    expect(calls.some((call) => call.method === 'PATCH')).toBe(false);

    fireEvent.change(inputs[0], { target: { value: 'https://youtu.be/abcDEF123_-' } });
    fireEvent.click(screen.getAllByRole('button', { name: 'Save link' })[0]);
    await waitFor(() => {
      expect(calls.some((call) => call.method === 'PATCH'
        && call.url === '/api/v1/policy-videos/1'
        && JSON.parse(call.body).video_url === 'https://youtu.be/abcDEF123_-')).toBe(true);
    });
  });

  it('lets HR upload a replacement file and remove the current video', async () => {
    const hrPayload = { ...payload, meta: { ...payload.meta, can_manage: true } };
    const calls: Array<{ url: string; method: string; body: unknown }> = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      calls.push({ url, method: init?.method ?? 'GET', body: init?.body });
      return jsonResponse(init?.method === 'GET' || !init?.method ? hrPayload : { data: payload.data[1] });
    });
    renderPage('HR');

    const fileInputs = await screen.findAllByLabelText(/video file \(Admin\/HR\)/);
    expect(fileInputs).toHaveLength(3);
    expect(screen.getAllByText(/only the latest video is kept/i).length).toBeGreaterThan(0);

    const file = new File(['fake-video'], 'leave-new.mp4', { type: 'video/mp4' });
    fireEvent.change(fileInputs[1], { target: { files: [file] } });
    fireEvent.click(screen.getAllByRole('button', { name: 'Upload replacement' })[0]);
    await waitFor(() => {
      const upload = calls.find((call) => call.method === 'POST' && call.url === '/api/v1/policy-videos/5/upload');
      expect(upload).toBeTruthy();
      expect(upload?.body).toBeInstanceOf(FormData);
      expect((upload?.body as FormData).get('file')).toBe(file);
    });
    expect(await screen.findByText(/previous file was deleted/)).toBeTruthy();

    // Remove needs an explicit confirm: declining must not call DELETE.
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false);
    fireEvent.click(screen.getAllByRole('button', { name: 'Remove video' })[0]);
    expect(confirmSpy).toHaveBeenCalled();
    expect(calls.some((call) => call.method === 'DELETE')).toBe(false);
    confirmSpy.mockReturnValue(true);
    fireEvent.click(screen.getAllByRole('button', { name: 'Remove video' })[0]);
    await waitFor(() => {
      expect(calls.some((call) => call.method === 'DELETE'
        && call.url === '/api/v1/policy-videos/5/video')).toBe(true);
    });
  });
});
