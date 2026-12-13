import { ApiError, type AuthenticationResponse, type LoginLocation, type LoginRequirements } from './api';

type SignInRequest = (identity: string, password: string, location?: LoginLocation) => Promise<AuthenticationResponse>;
type LoginRequirementsRequest = (requirementsToken: string) => Promise<LoginRequirements>;
type LocationRequest = (maxAccuracyMeters?: number) => Promise<LoginLocation>;

export type LocationFailure = 'unsupported' | 'denied' | 'unavailable' | 'timeout' | 'invalid' | 'inaccurate';
// Keep capture patient; the server independently enforces these location rules.
const LOGIN_LOCATION_ACCURACY_TARGET_METERS = 500;
export const LOGIN_LOCATION_CAPTURE_TIMEOUT_MS = 45_000;

export class LocationCaptureError extends Error {
  constructor(public readonly reason: LocationFailure, public readonly accuracyMeters?: number, public readonly maxAccuracyMeters?: number) {
    super('Location could not be captured.');
  }
}

export function formatLocationCaptureError(error: unknown): string {
  if (!(error instanceof LocationCaptureError)) {
    return error instanceof Error ? error.message : 'Location could not be captured.';
  }
  if (error.reason === 'denied') return 'Location permission was denied. Allow browser location access to verify the office geofence.';
  if (error.reason === 'unsupported') return 'Location services are unavailable in this browser.';
  if (error.reason === 'inaccurate') {
    const acc = error.accuracyMeters ? ` (±${Math.round(error.accuracyMeters)} m)` : '';
    const limit = error.maxAccuracyMeters ?? LOGIN_LOCATION_ACCURACY_TARGET_METERS;
    return `Your browser's location estimate${acc} is too uncertain; this sign-in requires ${Math.round(limit)} m or better. This is the estimate's uncertainty, not your distance from the office. Turn on device location, allow it for this site, and retry; the server still checks the assigned office geofence.`;
  }
  if (error.reason === 'timeout') return `No sufficiently accurate location fix arrived within ${Math.ceil(LOGIN_LOCATION_CAPTURE_TIMEOUT_MS / 1000)} seconds. Check Windows and browser location access, keep Wi-Fi on, and retry.`;
  return 'A valid location reading could not be obtained from this browser.';
}

type GeolocationSource = Pick<Geolocation, 'watchPosition' | 'clearWatch'> & Partial<Pick<Geolocation, 'getCurrentPosition'>>;

export async function signInWithLocationFallback(
  identity: string,
  password: string,
  authenticate: SignInRequest,
  locate: LocationRequest,
  onLocationRequired?: () => void,
  checkRequirements?: LoginRequirementsRequest,
): Promise<AuthenticationResponse> {
  for (let attempt = 0; attempt < 3; attempt += 1) {
    try {
      return await authenticate(identity, password);
    } catch (failure) {
      if (!(failure instanceof ApiError) || failure.code !== 'location_required') throw failure;

      const requirementsToken = failure.data?.requirements_token;
      let requirements: LoginRequirements | undefined;
      if (checkRequirements) {
        if (typeof requirementsToken !== 'string' || requirementsToken.length < 40) throw failure;
        requirements = await checkRequirements(requirementsToken);
        if (!requirements.location_required) continue;
      }

      onLocationRequired?.();
      const location = await locate(requirements?.max_accuracy_meters ?? undefined);
      try {
        return await authenticate(identity, password, location);
      } catch (locationFailure) {
        if (locationFailure instanceof ApiError && locationFailure.code === 'location_low_accuracy' && attempt < 2) {
          continue;
        }
        throw locationFailure;
      }
    }
  }

  throw new ApiError(409, 'Sign-in requirements changed repeatedly. Try again.');
}

export function captureLoginLocation(source?: GeolocationSource, maxAccuracyMeters = LOGIN_LOCATION_ACCURACY_TARGET_METERS): Promise<LoginLocation> {
  const geolocation = source ?? (typeof navigator === 'undefined' ? undefined : navigator.geolocation);
  if (!geolocation) return Promise.reject(new LocationCaptureError('unsupported'));

  return new Promise((resolve, reject) => {
    let completed = false;
    let watchId: number | undefined;
    let clearWhenStarted = false;
    let fallbackStarted = false;
    let best: LoginLocation | undefined;
    let lastFailure: LocationFailure | undefined;
    const finish = (result?: LoginLocation, failure?: LocationFailure) => {
      if (completed) return;
      completed = true;
      clearTimeout(timeoutId);
      clearTimeout(fallbackTimerId);
      if (watchId === undefined) clearWhenStarted = true;
      else geolocation.clearWatch(watchId);

      if (result) resolve(result);
      else reject(new LocationCaptureError(failure ?? 'unavailable', best?.accuracy_meters));
    };

    const startFallback = () => {
      if (completed || fallbackStarted || typeof geolocation.getCurrentPosition !== 'function') return;
      fallbackStarted = true;
      try {
        geolocation.getCurrentPosition(onPosition, onError, {
          enableHighAccuracy: false,
          timeout: 20_000,
          maximumAge: 60_000,
        });
      } catch {
        // Ignore fallback failure; the primary watch or timeout handles final error reporting.
      }
    };

    const onPosition = (position: GeolocationPosition) => {
      const { latitude, longitude, accuracy } = position.coords;
      const captured = new Date(position.timestamp);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
        || !Number.isFinite(longitude) || longitude < -180 || longitude > 180
        || !Number.isFinite(accuracy) || accuracy <= 0 || Number.isNaN(captured.getTime())) {
        lastFailure = 'invalid';
        return;
      }

      const candidate = { latitude, longitude, accuracy_meters: accuracy, captured_at: captured.toISOString() };
      if (!best || accuracy < best.accuracy_meters) best = candidate;
      if (accuracy <= maxAccuracyMeters) finish(candidate);
    };

    const onError = (error: GeolocationPositionError) => {
      const reason: LocationFailure = error.code === error.PERMISSION_DENIED ? 'denied'
        : error.code === error.POSITION_UNAVAILABLE ? 'unavailable' : 'timeout';
      lastFailure = reason;
      if (reason === 'denied') finish(undefined, reason);
      else startFallback();
    };

    const timeoutId = setTimeout(() => {
      if (best) {
        completed = true;
        clearTimeout(timeoutId);
        clearTimeout(fallbackTimerId);
        if (watchId === undefined) clearWhenStarted = true;
        else geolocation.clearWatch(watchId);
        reject(new LocationCaptureError('inaccurate', best.accuracy_meters, maxAccuracyMeters));
      }
      else finish(undefined, lastFailure ?? 'timeout');
    }, LOGIN_LOCATION_CAPTURE_TIMEOUT_MS);

    const fallbackTimerId = setTimeout(() => {
      if (!best) startFallback();
    }, 12_000);

    try {
      watchId = geolocation.watchPosition(onPosition, onError, {
        enableHighAccuracy: true,
        timeout: LOGIN_LOCATION_CAPTURE_TIMEOUT_MS,
        maximumAge: 0,
      });
      if (clearWhenStarted) geolocation.clearWatch(watchId);
    } catch {
      finish(undefined, 'unavailable');
    }
  });
}
