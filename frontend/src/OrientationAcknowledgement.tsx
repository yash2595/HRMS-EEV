import { useState } from 'react';
import { ApiError } from './api';
import { formatTimestamp } from './format';
import { acknowledgeOrientation } from './onboarding';

/**
 * Post-completion acknowledgement. Rendered once the orientation video is
 * complete. First click POSTs /acknowledge (201 first time, 200 idempotent);
 * a 422 (video not yet complete) surfaces the server message and keeps the
 * button. When the page loads already acknowledged, the acknowledged state
 * renders directly and no button is shown.
 */
export function OrientationAcknowledgement({ initialAcknowledgedAt }: { initialAcknowledgedAt: string | null }) {
  const [acknowledgedAt, setAcknowledgedAt] = useState<string | null>(initialAcknowledgedAt);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (acknowledgedAt) {
    return (
      <div className="onboarding-stage completed" role="status">
        <p className="success-notice">
          Orientation acknowledged on {formatTimestamp(acknowledgedAt)}. HR has been notified.
        </p>
      </div>
    );
  }

  const acknowledge = async () => {
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      const result = await acknowledgeOrientation();
      setAcknowledgedAt(result.acknowledged_at_utc);
    } catch (failure) {
      setError(failure instanceof ApiError ? failure.message : 'Could not record your acknowledgement. Try again.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="onboarding-stage">
      <div className="onboarding-actions">
      <button type="button" className="primary-button" disabled={busy} onClick={() => void acknowledge()}>
        {busy ? 'Recording acknowledgement…' : 'I have completed the orientation'}
      </button>
      </div>
      {error && <p role="alert" className="form-error">{error}</p>}
    </div>
  );
}
