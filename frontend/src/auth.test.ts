import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, type AuthenticationResponse, type LoginLocation } from './api';
import { captureLoginLocation, formatLocationCaptureError, LocationCaptureError, signInWithLocationFallback } from './auth';

function position(accuracy = 12): GeolocationPosition {
  return {
    coords: { latitude: 12.9, longitude: 77.6, accuracy, altitude: null, altitudeAccuracy: null, heading: null, speed: null, toJSON: () => ({}) },
    timestamp: Date.parse('2026-12-04T10:00:00Z'), toJSON: () => ({}),
  } as GeolocationPosition;
}

function source(onWatch: (success: PositionCallback, error: PositionErrorCallback | null | undefined, options: PositionOptions | undefined) => void): Geolocation {
  const clearWatch = vi.fn();
  return {
    watchPosition(success, error, options) {
      expect(options).toMatchObject({ enableHighAccuracy: true, maximumAge: 0, timeout: 45_000 });
      onWatch(success, error, options);
      return 1;
    },
    getCurrentPosition: vi.fn(),
    clearWatch,
  };
}

describe('browser login location capture', () => {
  afterEach(() => vi.useRealTimers());

  it('returns a valid fresh fix when the browser reaches the server accuracy target', async () => {
    const geo = source((success) => success(position()));
    await expect(captureLoginLocation(geo)).resolves.toEqual({
      latitude: 12.9, longitude: 77.6, accuracy_meters: 12, captured_at: '2026-12-04T10:00:00.000Z',
    });
    expect(geo.clearWatch).toHaveBeenCalledWith(1);
  });

  it('keeps watching after a coarse fix and uses a later accurate fix', async () => {
    let update: PositionCallback | undefined;
    const capture = captureLoginLocation(source((success) => {
      update = success;
      success(position(750));
    }));
    update?.(position(42));
    await expect(capture).resolves.toMatchObject({ accuracy_meters: 42 });
  });

  it('sends the best coarse fix after the bounded wait instead of discarding it', async () => {
    vi.useFakeTimers();
    const capture = captureLoginLocation(source((success) => success(position(650))));
    const result = expect(capture).resolves.toMatchObject({ accuracy_meters: 650 });
    await vi.advanceTimersByTimeAsync(15_000);
    await result;
  });

  it('keeps improving during the bounded wait and sends the best fix seen', async () => {
    vi.useFakeTimers();
    let update: PositionCallback | undefined;
    const capture = captureLoginLocation(source((success) => {
      update = success;
      success(position(900));
    }));
    const result = expect(capture).resolves.toMatchObject({ accuracy_meters: 620 });
    update?.(position(620));
    await vi.advanceTimersByTimeAsync(15_000);
    await result;
  });

  it('shows the exact denied reason, never a generic connection error', async () => {
    const failure = await captureLoginLocation(source((_success, error) => error?.({
      code: 1, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: 'denied',
    } as GeolocationPositionError))).catch((error: unknown) => error);
    expect(failure).toBeInstanceOf(LocationCaptureError);
    expect(formatLocationCaptureError(failure)).toBe('Location permission was denied. Allow browser location access to verify the office geofence.');
  });

  it('reports browser permission denial immediately', async () => {
    await expect(captureLoginLocation(source((_success, error) => error?.({
      code: 1, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: 'denied',
    } as GeolocationPositionError)))).rejects.toMatchObject({ reason: 'denied', constructor: LocationCaptureError });
  });

  it('rejects invalid coordinates and handles browsers without geolocation', async () => {
    vi.useFakeTimers();
    const capture = captureLoginLocation(source((success) => success({
      ...position(), coords: { ...position().coords, latitude: 99 },
    } as GeolocationPosition)));
    const invalid = expect(capture).rejects.toMatchObject({ reason: 'invalid' });
    await vi.advanceTimersByTimeAsync(45_000);
    await invalid;
    await expect(captureLoginLocation(undefined)).rejects.toMatchObject({ reason: 'unsupported' });
  });

  it('falls back to standard-accuracy getCurrentPosition when high-accuracy watch is unavailable', async () => {
    const clearWatch = vi.fn();
    const getCurrentPosition = vi.fn((success: PositionCallback, _err?: PositionErrorCallback | null, options?: PositionOptions) => {
      expect(options).toMatchObject({ enableHighAccuracy: false, maximumAge: 60_000, timeout: 20_000 });
      success(position(120));
    });
    const geo: Geolocation = {
      watchPosition(_success, error) {
        error?.({
          code: 2, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: 'unavailable',
        } as GeolocationPositionError);
        return 1;
      },
      getCurrentPosition,
      clearWatch,
    };

    await expect(captureLoginLocation(geo)).resolves.toMatchObject({ accuracy_meters: 120 });
    expect(getCurrentPosition).toHaveBeenCalledOnce();
    expect(clearWatch).toHaveBeenCalledWith(1);
  });
});

describe('location-aware sign-in flow', () => {
  const officeLocation: LoginLocation = {
    latitude: 12.9, longitude: 77.6, accuracy_meters: 12, captured_at: '2026-12-04T10:00:00.000Z',
  };

  it('does not request browser location when the server authenticates the account without it', async () => {
    const authenticate = vi.fn<(...args: [string, string, LoginLocation?]) => Promise<AuthenticationResponse>>()
      .mockResolvedValue({ message: 'Authenticated.' });
    const locate = vi.fn().mockResolvedValue(officeLocation);

    await expect(signInWithLocationFallback('admin@example.test', 'password', authenticate, locate))
      .resolves.toEqual({ message: 'Authenticated.' });
    expect(authenticate).toHaveBeenCalledOnce();
    expect(authenticate).toHaveBeenCalledWith('admin@example.test', 'password');
    expect(locate).not.toHaveBeenCalled();
  });

  it('captures location only after the server requires it, then retries once', async () => {
    const authenticate = vi.fn<(...args: [string, string, LoginLocation?]) => Promise<AuthenticationResponse>>()
      .mockRejectedValueOnce(new ApiError(428, 'Location required.', 'location_required'))
      .mockResolvedValueOnce({ message: 'Authenticated.' });
    const locate = vi.fn().mockResolvedValue(officeLocation);
    const onLocationRequired = vi.fn();

    await expect(signInWithLocationFallback('employee@example.test', 'password', authenticate, locate, onLocationRequired))
      .resolves.toEqual({ message: 'Authenticated.' });
    expect(onLocationRequired).toHaveBeenCalledOnce();
    expect(locate).toHaveBeenCalledOnce();
    expect(authenticate).toHaveBeenNthCalledWith(2, 'employee@example.test', 'password', officeLocation);
  });

  it('rechecks a location challenge before asking for GPS and retries without it if the shift ended', async () => {
    const authenticate = vi.fn<(...args: [string, string, LoginLocation?]) => Promise<AuthenticationResponse>>()
      .mockRejectedValueOnce(new ApiError(428, 'Location required.', 'location_required', undefined, { requirements_token: 'r'.repeat(64) }))
      .mockResolvedValueOnce({ message: 'Authenticated.' });
    const locate = vi.fn().mockResolvedValue(officeLocation);
    const checkRequirements = vi.fn().mockResolvedValue({
      location_required: false, reason_code: 'LOCATION_NOT_REQUIRED_OFF_HOURS', window_state: 'off_hours',
      message: 'Location is not required outside the assigned office shift.', server_now_utc: '2026-12-09T13:00:00Z',
      max_accuracy_meters: null,
    });

    await expect(signInWithLocationFallback('employee@example.test', 'password', authenticate, locate, undefined, checkRequirements))
      .resolves.toEqual({ message: 'Authenticated.' });
    expect(checkRequirements).toHaveBeenCalledWith('r'.repeat(64));
    expect(authenticate).toHaveBeenNthCalledWith(2, 'employee@example.test', 'password');
    expect(locate).not.toHaveBeenCalled();
  });

  it('uses the server accuracy limit and retries after a low-accuracy response', async () => {
    const authenticate = vi.fn<(...args: [string, string, LoginLocation?]) => Promise<AuthenticationResponse>>()
      .mockRejectedValueOnce(new ApiError(428, 'Location required.', 'location_required', undefined, { requirements_token: 'a'.repeat(64) }))
      .mockRejectedValueOnce(new ApiError(422, 'Location accuracy is too low.', 'location_low_accuracy'))
      .mockRejectedValueOnce(new ApiError(428, 'Location required.', 'location_required', undefined, { requirements_token: 'b'.repeat(64) }))
      .mockResolvedValueOnce({ message: 'Authenticated.' });
    const locate = vi.fn().mockResolvedValue(officeLocation);
    const checkRequirements = vi.fn().mockResolvedValue({
      location_required: true, reason_code: 'LOCATION_REQUIRED', window_state: 'inside_shift',
      message: 'Allow precise location.', server_now_utc: '2026-12-09T03:30:00Z', max_accuracy_meters: 100,
    });

    await expect(signInWithLocationFallback('employee@example.test', 'password', authenticate, locate, undefined, checkRequirements))
      .resolves.toEqual({ message: 'Authenticated.' });
    expect(checkRequirements).toHaveBeenNthCalledWith(1, 'a'.repeat(64));
    expect(checkRequirements).toHaveBeenNthCalledWith(2, 'b'.repeat(64));
    expect(locate).toHaveBeenCalledTimes(2);
    expect(locate).toHaveBeenNthCalledWith(1, 100);
    expect(locate).toHaveBeenNthCalledWith(2, 100);
  });

  it('does not request location when credentials fail', async () => {
    const failure = new ApiError(422, 'The credentials are invalid.');
    const authenticate = vi.fn().mockRejectedValue(failure);
    const locate = vi.fn();

    await expect(signInWithLocationFallback('employee@example.test', 'wrong', authenticate, locate)).rejects.toBe(failure);
    expect(authenticate).toHaveBeenCalledOnce();
    expect(locate).not.toHaveBeenCalled();
  });
});
