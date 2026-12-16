// Sampler timer ownership (D5, 2026-12-16).
//
// requestQuit used to clearInterval() but keep the truthy handle, so
// when a new portal session aborted the quit, resetSampler() saw a
// "running" timer and never restarted sampling — silent tracking stop
// until app restart. The controller nulls its handle on stop, so
// ensure() after an aborted quit always restarts the sampler.
class SamplerController {
  constructor({ sample, setIntervalImpl = setInterval, clearIntervalImpl = clearInterval } = {}) {
    this.sample = sample;
    this.setIntervalImpl = setIntervalImpl;
    this.clearIntervalImpl = clearIntervalImpl;
    this.timer = null;
    this.intervalSeconds = null;
  }

  get running() {
    return this.timer !== null;
  }

  /** Start (or rebuild on interval change); no-op when already correct. */
  ensure(intervalSeconds) {
    if (this.timer !== null && this.intervalSeconds === intervalSeconds) return false;
    this.stop();
    this.intervalSeconds = intervalSeconds;
    this.timer = this.setIntervalImpl(this.sample, intervalSeconds * 1000);
    this.sample();
    return true;
  }

  stop() {
    if (this.timer !== null) this.clearIntervalImpl(this.timer);
    this.timer = null;
    this.intervalSeconds = null;
  }
}

module.exports = { SamplerController };
