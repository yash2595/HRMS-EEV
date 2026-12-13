function requestFailureReason(error) {
  const status = Number(error?.status);
  if (status === 429) return 'the server is busy';
  if (Number.isInteger(status) && status >= 500) return 'the HRMS is temporarily unavailable';
  if (error?.name === 'TimeoutError' || error?.name === 'AbortError') return 'the HRMS response timed out';
  if (Number.isInteger(status)) return `the request was rejected (HTTP ${status})`;
  return 'the network connection was interrupted';
}

function isRetryableRequestFailure(error) {
  const status = Number(error?.status);
  return !Number.isInteger(status)
    || status === 408
    || status === 425
    || status === 429
    || status >= 500
    || error?.name === 'TimeoutError'
    || error?.name === 'AbortError';
}

module.exports = { isRetryableRequestFailure, requestFailureReason };
