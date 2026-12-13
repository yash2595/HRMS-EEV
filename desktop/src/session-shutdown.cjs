function shouldContinueForNewSession(shutdownGeneration, currentGeneration, hasBoundSession) {
  return Number.isInteger(shutdownGeneration)
    && Number.isInteger(currentGeneration)
    && currentGeneration !== shutdownGeneration
    && hasBoundSession === true;
}

module.exports = { shouldContinueForNewSession };
