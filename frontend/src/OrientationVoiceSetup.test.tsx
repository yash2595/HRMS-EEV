// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { OrientationVoiceSetup } from './OrientationVoiceSetup';

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

type FetchCall = { url: string; init?: RequestInit };

const employees = [
  { id: 7, name: 'Asha Verma' },
  { id: 8, name: 'Rahul Jain' },
];

describe('OrientationVoiceSetup', () => {
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it('shows the one-time setup state when no voice is configured', () => {
    render(<OrientationVoiceSetup voice={null} employees={employees} />);
    expect(screen.getByText(/Configure the AI voice once/i)).toBeTruthy();
    expect(screen.getByText(/generated automatically in the video's voice/i)).toBeTruthy();
    expect(screen.getByLabelText(/Voice ID/i)).toBeTruthy();
    expect(screen.queryByText(/Current voice/i)).toBeNull();
  });

  it('shows the current config when configured and never displays the key', () => {
    render(<OrientationVoiceSetup
      voice={{ configured: true, provider: 'elevenlabs', voice_id: 'voice-123', model: 'eleven_v3' }}
      employees={employees}
    />);
    const current = screen.getByText(/Current voice/i);
    expect(current.textContent).toContain('elevenlabs');
    expect(current.textContent).toContain('voice-123');
    expect(current.textContent).toContain('eleven_v3');
    expect(document.body.textContent).not.toContain('sk-secret');
    expect((screen.getByLabelText(/API key/i) as HTMLInputElement).type).toBe('password');
  });

  it('saves the voice config and never renders the key as text', async () => {
    const calls: FetchCall[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      calls.push({ url: typeof input === 'string' ? input : input.toString(), init });
      return jsonResponse({ data: { configured: true, provider: 'elevenlabs', voice_id: 'voice-123', model: 'eleven_v3' } });
    });

    render(<OrientationVoiceSetup voice={null} employees={employees} />);
    fireEvent.change(screen.getByLabelText(/Voice ID/i), { target: { value: 'voice-123' } });
    fireEvent.change(screen.getByLabelText(/Model \(optional\)/i), { target: { value: 'eleven_v3' } });
    fireEvent.change(screen.getByLabelText(/API key/i), { target: { value: 'sk-secret-key' } });
    fireEvent.click(screen.getByRole('button', { name: /Save AI voice/i }));

    await waitFor(() => expect(screen.getByText(/AI voice saved/i)).toBeTruthy());
    const saveCall = calls.find((call) => call.url.includes('/api/v1/onboarding/orientation/voice-config'));
    expect(saveCall).toBeTruthy();
    expect(saveCall?.init?.method).toBe('POST');
    const body = JSON.parse(String(saveCall?.init?.body));
    expect(body).toEqual({ provider: 'elevenlabs', voice_id: 'voice-123', model: 'eleven_v3', api_key: 'sk-secret-key' });
    expect(document.body.textContent).not.toContain('sk-secret-key');
    expect((screen.getByLabelText(/API key/i) as HTMLInputElement).value).toBe('');
  });

  it('uploads a manual override clip for the selected employee', async () => {
    const calls: FetchCall[] = [];
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
      calls.push({ url: typeof input === 'string' ? input : input.toString(), init });
      return jsonResponse({ data: { employee_id: 7, audio_url: '/audio/override.mp3', uploaded_at_utc: '2026-12-13T10:05:00Z' } }, 201);
    });

    render(<OrientationVoiceSetup
      voice={{ configured: true, provider: 'elevenlabs', voice_id: 'voice-123', model: null }}
      employees={employees}
    />);
    fireEvent.change(screen.getByLabelText(/Employee/i), { target: { value: '7' } });
    const file = new File(['audio-bytes'], 'asha.mp3', { type: 'audio/mpeg' });
    fireEvent.change(screen.getByLabelText(/Greeting audio/i), { target: { files: [file] } });
    // Submit the form directly: jsdom blocks implicit submission on click
    // when a required file input's files were set via fireEvent (its
    // internal file list stays empty); a real browser selection has no
    // such gap.
    fireEvent.submit(screen.getByRole('button', { name: /Upload greeting audio/i }).closest('form')!);

    await waitFor(() => expect(screen.getByText(/Greeting audio uploaded/i)).toBeTruthy());
    const uploadCall = calls.find((call) => call.url.includes('/greeting-audio'));
    expect(uploadCall?.url).toContain('/api/v1/onboarding/orientation/employees/7/greeting-audio');
    expect(uploadCall?.init?.method).toBe('POST');
    expect(uploadCall?.init?.body).toBeInstanceOf(FormData);
    expect((uploadCall?.init?.body as FormData).get('audio')).toBe(file);
  });

  it('shows the server error when the override upload fails', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () => jsonResponse(
      { message: 'Only MP3 or WAV audio is accepted.' },
      422,
    ));
    render(<OrientationVoiceSetup voice={null} employees={employees} />);
    fireEvent.change(screen.getByLabelText(/Employee/i), { target: { value: '7' } });
    const file = new File(['audio-bytes'], 'asha.txt', { type: 'text/plain' });
    fireEvent.change(screen.getByLabelText(/Greeting audio/i), { target: { files: [file] } });
    fireEvent.submit(screen.getByRole('button', { name: /Upload greeting audio/i }).closest('form')!);
    await waitFor(() => expect(screen.getByRole('alert').textContent).toMatch(/Only MP3 or WAV audio is accepted/i));
  });
});
