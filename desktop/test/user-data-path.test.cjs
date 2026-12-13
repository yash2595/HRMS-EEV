const assert = require('node:assert/strict');
const test = require('node:test');
const path = require('node:path');
const { configureUserDataPath } = require('../src/user-data-path.cjs');

function fakeApp(isPackaged = true) {
  const paths = { appData: path.join('C:', 'Users', 'employee', 'AppData', 'Roaming') };
  return {
    isPackaged,
    paths,
    getPath(name) { return paths[name]; },
    setPath(name, value) { paths[name] = value; },
  };
}

function fakeFileSystem() {
  return {
    createdDirectories: [],
    mkdirSync(directory, options) { this.createdDirectories.push({ directory, options }); },
  };
}

test('production, local review, and cloud review builds use separate profiles', () => {
  const production = fakeApp();
  const review = fakeApp();
  const cloudReview = fakeApp();
  const productionFs = fakeFileSystem();
  const reviewFs = fakeFileSystem();
  const cloudReviewFs = fakeFileSystem();
  const productionPath = configureUserDataPath(production, 'production', { fsImpl: productionFs });
  const reviewPath = configureUserDataPath(review, 'review', { fsImpl: reviewFs });
  const cloudReviewPath = configureUserDataPath(cloudReview, 'cloud-review', { fsImpl: cloudReviewFs });

  assert.equal(productionPath, path.join(production.paths.appData, 'EEV Workforce'));
  assert.equal(reviewPath, path.join(review.paths.appData, 'EEV Workforce Local Review'));
  assert.equal(cloudReviewPath, path.join(cloudReview.paths.appData, 'EEV Workforce Cloud Review'));
  assert.notEqual(productionPath, reviewPath);
  assert.notEqual(productionPath, cloudReviewPath);
  assert.notEqual(reviewPath, cloudReviewPath);
  assert.equal(production.paths.userData, productionPath);
  assert.equal(review.paths.userData, reviewPath);
  assert.equal(cloudReview.paths.userData, cloudReviewPath);
  assert.deepEqual(productionFs.createdDirectories, [{ directory: productionPath, options: { recursive: true } }]);
  assert.deepEqual(reviewFs.createdDirectories, [{ directory: reviewPath, options: { recursive: true } }]);
  assert.deepEqual(cloudReviewFs.createdDirectories, [{ directory: cloudReviewPath, options: { recursive: true } }]);
});

test('development builds keep Electron’s normal data path', () => {
  const app = fakeApp(false);
  assert.equal(configureUserDataPath(app, 'production'), null);
  assert.equal(app.paths.userData, undefined);
});

test('packaged builds reject unknown profiles instead of sharing credentials', () => {
  assert.throws(() => configureUserDataPath(fakeApp(), 'unknown'), /missing or invalid/);
});
