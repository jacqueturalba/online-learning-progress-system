import { expect, test, type Page, type Route } from '@playwright/test';

type MockUser = { id: number; name: string; email: string; role: 'student' };
type MockPortal = { userId?: number; failProgress?: boolean; progressCalls: any[]; progressByUser: Map<number, any>; revisionByUser: Map<number, number>; updateIds: Set<string>; sessionCalls?: number; subtitleTracks?: any[] };

function progressFor(mock: MockPortal, id: number) {
  return mock.progressByUser.get(id) || { last_position_seconds: 0, watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null, sync_revision: 0 };
}

async function installPortalMocks(page: Page, mock: MockPortal, initialUserId = mock.userId || 101) {
  let active: MockUser | null = null;
  let failThisPage = false;
  let holdNext = false;
  let signalHeld: (() => void) | null = null;
  let releaseHeld: (() => void) | null = null;
  const pageCalls: any[] = [];
  const user = (id: number): MockUser => ({ id, name: `Test Student ${id}`, email: `student-${id}@example.test`, role: 'student' });
  await page.addInitScript(() => {
    const positions = new WeakMap<HTMLMediaElement, number>();
    const playing = new WeakMap<HTMLMediaElement, boolean>();
    let clock = Date.now();
    const realNow = Date.now.bind(Date);
    Date.now = () => clock || realNow();
    (window as any).__advanceClock = (milliseconds: number) => { clock += milliseconds; };
    Object.defineProperty(HTMLMediaElement.prototype, 'duration', { configurable: true, get: () => 100 });
    Object.defineProperty(HTMLMediaElement.prototype, 'paused', { configurable: true, get() { return !playing.get(this); } });
    Object.defineProperty(HTMLMediaElement.prototype, 'currentTime', {
      configurable: true, get() { return positions.get(this) || 0; }, set(value: number) { positions.set(this, Number(value)); },
    });
    HTMLMediaElement.prototype.play = function () { playing.set(this, true); this.dispatchEvent(new Event('play')); return Promise.resolve(); };
    HTMLMediaElement.prototype.pause = function () { playing.set(this, false); this.dispatchEvent(new Event('pause')); };
  });

  await page.route('**/*', async (route: Route) => {
    const request = route.request();
    const url = new URL(request.url());
    const path = url.pathname;
    const json = (body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
    if (path === '/api/branding') return json({ branding: { brand_name: 'Test Portal', brand_description: 'Tests', logo_url: null, colors: { primary: '#087E9B', secondary: '#126B52', accent: '#855F18', background: '#F7FAFC', text: '#17212B' } } });
    if (path === '/api/me') return active ? json({ user: active }) : json({ message: 'Unauthenticated.' }, 401);
    if (path === '/login' && request.method() === 'POST') {
      const body = request.postDataJSON() as { email?: string };
      const id = body.email?.includes('202') ? 202 : initialUserId;
      active = user(id);
      return json({ user: active, redirect: '/' });
    }
    if (path === '/logout') { active = null; return json({ ok: true }); }
    if (path === '/api/learning') {
      const p = progressFor(mock, active?.id || initialUserId);
      return json({ categories: [{ id: 1, name: 'Basics', description: '', total_lessons: 1, completed_lessons: p.is_completed ? 1 : 0, progress_percentage: p.progress_percentage, lessons: [{ id: 11, title: 'Lesson One', description: '', thumbnail_url: null, has_video: true, duration_seconds: 100, sort_order: 1, is_unlocked: true, realization_submitted: false, progress: p.is_completed || p.last_position_seconds ? p : null }] }], enrollment: { eligible: false, requirement_enabled: false, category_name: null, lesson_number: 0, status: 'not_started', revision_reason: null }, milestone: null });
    }
    if (path === '/api/lessons/11/playback-session' && request.method() === 'POST') { mock.sessionCalls = (mock.sessionCalls || 0) + 1; return json({ video_url: '/mock-video.mp4', expires_in_seconds: 7200, playback_token: `mock-token-${mock.sessionCalls}` }); }
    if (path === '/api/lessons/11/subtitles') return json({ tracks: mock.subtitleTracks || [] });
    if (path.startsWith('/api/lessons/11/subtitles/')) return route.fulfill({ contentType: 'text/vtt', body: 'WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nSubtitle cue\n' });
    if (path === '/api/lessons/11/progress' && request.method() === 'PUT') {
      const body = request.postDataJSON() as any;
      mock.progressCalls.push(body);
      pageCalls.push(body);
      if (holdNext) {
        holdNext = false;
        signalHeld?.();
        await new Promise<void>(resolve => { releaseHeld = resolve; });
      }
      if (mock.failProgress || failThisPage) return route.abort('failed');
      const studentId = active?.id || initialUserId;
      const current = progressFor(mock, studentId);
      const sync = body.sync;
      let status = 'saved';
      if (sync) {
        if (mock.updateIds.has(sync.update_id)) status = 'duplicate';
        else if (sync.base_revision !== current.sync_revision && sync.playback_session_id !== current.last_sync_session_id) status = 'conflict';
        else if (sync.playback_session_id === current.last_sync_session_id && sync.sequence <= (current.last_sync_sequence || 0)) status = 'stale';
        else {
          mock.updateIds.add(sync.update_id);
          const revision = (mock.revisionByUser.get(studentId) || current.sync_revision || 0) + 1;
          mock.revisionByUser.set(studentId, revision);
          const intervals = [...(current.unverified_watched_intervals || []), ...(sync.watched_intervals || [])].sort((a, b) => a[0] - b[0]);
          const merged: number[][] = [];
          for (const interval of intervals) {
            const last = merged.at(-1);
            if (last && interval[0] <= last[1] + 1) last[1] = Math.max(last[1], interval[1]); else merged.push([...interval]);
          }
          mock.progressByUser.set(studentId, { ...current, last_position_seconds: body.position_seconds, sync_revision: revision, last_sync_session_id: sync.playback_session_id, last_sync_sequence: sync.sequence, unverified_watched_intervals: merged, last_watched_at: new Date().toISOString() });
        }
      } else {
        mock.progressByUser.set(studentId, { ...current, last_position_seconds: body.position_seconds });
      }
      const saved = progressFor(mock, studentId);
      return json({ progress: saved, sync: sync ? { status, acknowledged: true, update_id: sync.update_id, revision: saved.sync_revision, position_accepted: status === 'saved' || status === 'duplicate', watched_intervals_verified: false } : null });
    }
    if (path === '/mock-video.mp4') return route.fulfill({ status: 200, contentType: 'video/mp4', body: 'controlled video fixture' });
    return route.continue();
  });
  return {
    setFail: (value: boolean) => { failThisPage = value; }, calls: pageCalls,
    holdNextProgress: async () => {
      holdNext = true;
      const reached = new Promise<void>(resolve => { signalHeld = resolve; });
      const release = () => releaseHeld?.();
      return { reached, release };
    },
  };
}

async function signIn(page: Page, email = 'student-101@example.test') {
  await page.goto('/login');
  await page.getByLabel('Email or serial number').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('SafeMockPass123!');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByRole('heading', { name: /Good day, Test!/ })).toBeVisible();
}

async function openLesson(page: Page) {
  await page.getByRole('button', { name: /Continue learning/ }).click();
  const video = page.locator('.lesson-modal video');
  await expect(video).toBeVisible();
  await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  return video;
}

test('resume at 30 and 90 percent through pause, close, and refresh without inferring completion', async ({ page }) => {
  const mock: MockPortal = { userId: 101, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  await installPortalMocks(page, mock);
  await signIn(page);
  let video = await openLesson(page);
  await video.evaluate(element => { element.currentTime = 30; element.dispatchEvent(new Event('timeupdate')); element.dispatchEvent(new Event('pause')); });
  await expect.poll(() => progressFor(mock, 101).last_position_seconds).toBe(30);
  await page.getByRole('button', { name: 'Close lesson' }).click();
  video = await openLesson(page);
  await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(30);
  await video.evaluate(element => { element.currentTime = 90; element.dispatchEvent(new Event('timeupdate')); });
  await expect.poll(() => progressFor(mock, 101).last_position_seconds).toBe(90);
  await page.reload();
  await expect(page.getByRole('heading', { name: /Good day, Test!/ })).toBeVisible();
  await page.getByRole('button', { name: /Continue learning/ }).click();
  video = page.locator('.lesson-modal video');
  await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(90);
  expect(progressFor(mock, 101).is_completed).toBe(false);
  expect(progressFor(mock, 101).watched_seconds).toBe(0);
});

test('waits for the restored seek and video data before playback across repeated modal reopen', async ({ page }) => {
  test.setTimeout(60000);
  const mock: MockPortal = {
    userId: 101, progressCalls: [], progressByUser: new Map([[101, { last_position_seconds: 5, watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null, sync_revision: 0 }]]),
    revisionByUser: new Map(), updateIds: new Set(), subtitleTracks: [
      { language: 'en', label: 'English', url: '/api/lessons/11/subtitles/en', default: false },
      { language: 'fil', label: 'Filipino', url: '/api/lessons/11/subtitles/fil', default: true },
    ],
  };
  await installPortalMocks(page, mock);
  await page.addInitScript(() => {
    let ready = 1, plays = 0, pauses = 0;
    const playing = new WeakMap<HTMLMediaElement, boolean>();
    (window as any).__setMediaReadyState = (value: number) => { ready = value; };
    (window as any).__mediaPlayCalls = () => plays;
    (window as any).__mediaPauseCalls = () => pauses;
    Object.defineProperty(HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => ready });
    Object.defineProperty(HTMLMediaElement.prototype, 'seeking', { configurable: true, get: () => false });
    Object.defineProperty(HTMLMediaElement.prototype, 'paused', { configurable: true, get() { return !playing.get(this); } });
    HTMLMediaElement.prototype.play = function () { plays++; playing.set(this, true); this.dispatchEvent(new Event('play')); return Promise.resolve(); };
    HTMLMediaElement.prototype.pause = function () { pauses++; playing.set(this, false); this.dispatchEvent(new Event('pause')); };
    document.addEventListener('error', event => { if (event.target instanceof HTMLVideoElement) event.stopImmediatePropagation(); }, true);
  });
  await signIn(page);
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', { offline: false, downloadThroughput: 55_000, uploadThroughput: 6_250, latency: 400, connectionType: 'cellular3g' });
  for (let cycle = 0; cycle < 3; cycle++) {
    await page.evaluate(() => (window as any).__setMediaReadyState(1));
    await page.getByRole('button', { name: /Continue learning/ }).click();
    const video = page.locator('.lesson-modal video');
    await expect(video).toBeVisible();
    await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
    await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(cycle === 0 ? 5 : 9);
    await expect(page.locator('.video-buffering-overlay[role="status"]')).toBeVisible();
    expect(await video.evaluate(element => element.paused)).toBe(true);

    await video.evaluate(element => { element.dispatchEvent(new Event('seeking')); element.dispatchEvent(new Event('seeked')); });
    await page.evaluate(() => (window as any).__setMediaReadyState(2));
    await video.evaluate(element => element.dispatchEvent(new Event('canplay')));
    expect(await video.evaluate(element => element.paused)).toBe(true);

    await page.evaluate(() => (window as any).__setMediaReadyState(3));
    await video.evaluate(element => element.dispatchEvent(new Event('canplay')));
    await expect.poll(() => video.evaluate(element => element.paused)).toBe(false);
    await expect(page.locator('.video-buffering-overlay[role="status"]')).toBeHidden();
    if (cycle === 0) {
      await page.getByLabel('Language').selectOption('/api/lessons/11/subtitles/en');
      await video.evaluate(element => { element.currentTime = 9; element.dispatchEvent(new Event('timeupdate')); });
      await expect.poll(() => progressFor(mock, 101).last_position_seconds).toBe(9);
      await page.getByLabel('Language').selectOption('/api/lessons/11/subtitles/fil');
      await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(9);
    }
    const pauseCount = await page.evaluate(() => (window as any).__mediaPauseCalls());
    await page.getByRole('button', { name: 'Close lesson' }).click();
    await expect(page.locator('.lesson-modal')).toBeHidden();
    expect(await page.evaluate(() => (window as any).__mediaPauseCalls())).toBeGreaterThan(pauseCount);
  }
  expect(mock.sessionCalls).toBe(3);
  expect(progressFor(mock, 101).last_position_seconds).toBe(9);
});

test('starts the video session without waiting for local progress storage', async ({ page }) => {
  const mock: MockPortal = { userId: 101, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  await installPortalMocks(page, mock);
  await signIn(page);
  await page.evaluate(async () => {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
      const request = indexedDB.open('student-lesson-progress-v1');
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    const transaction = db.transaction('progress', 'readwrite');
    const store = transaction.objectStore('progress');
    const keepBusy = () => {
      const request = store.get([101, 11]);
      request.onsuccess = keepBusy;
    };
    keepBusy();
    (window as any).__blockedProgressTransaction = transaction;
    (window as any).__blockedProgressDatabase = db;
  });

  await page.getByRole('button', { name: /Continue learning/ }).click();
  await expect(page.locator('.lesson-modal video')).toBeVisible();
  await expect.poll(() => mock.sessionCalls || 0).toBe(1);
  await page.evaluate(() => {
    (window as any).__blockedProgressTransaction.abort();
    (window as any).__blockedProgressDatabase.close();
  });
});

test('shows a retry when video loading fails without moving the player', async ({ page }) => {
  const mock: MockPortal = { userId: 101, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  await installPortalMocks(page, mock);
  await signIn(page);
  const video = await openLesson(page);
  const before = await video.boundingBox();
  await video.evaluate(element => element.dispatchEvent(new Event('error')));
  await expect(page.getByText(/We couldn’t load the video/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
  expect(await video.boundingBox()).toEqual(before);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect.poll(() => mock.sessionCalls || 0).toBe(2);
  await expect(page.locator('.lesson-modal video')).toBeVisible();
});

test('retains a failed/offline snapshot in IndexedDB and synchronizes it after reconnect', async ({ page, context }) => {
  const mock: MockPortal = { userId: 101, failProgress: false, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  const control = await installPortalMocks(page, mock);
  await signIn(page);
  const video = await openLesson(page);
  control.setFail(true);
  await context.setOffline(true);
  await video.evaluate(element => Object.defineProperty(element, 'readyState', { configurable: true, value: HTMLMediaElement.HAVE_FUTURE_DATA }));
  const beforePlaybackRequest = mock.progressCalls.length;
  await video.evaluate(element => element.play());
  await expect.poll(() => mock.progressCalls.length).toBeGreaterThan(beforePlaybackRequest);
  await video.evaluate(element => (window as any).__advanceClock(2000));
  await video.evaluate(element => { element.currentTime = 4; element.dispatchEvent(new Event('timeupdate')); });
  await page.waitForTimeout(150);
  await video.evaluate(element => { element.currentTime = 42; element.dispatchEvent(new Event('timeupdate')); });
  await expect.poll(async () => page.evaluate(async () => {
    if (indexedDB.databases && !(await indexedDB.databases()).some(db => db.name === 'student-lesson-progress-v1')) return null;
    const db = await new Promise<IDBDatabase>((resolve, reject) => { const r = indexedDB.open('student-lesson-progress-v1'); r.onsuccess = () => resolve(r.result); r.onerror = () => reject(r.error); });
    return await new Promise<any>(resolve => { const r = db.transaction('progress').objectStore('progress').get([101, 11]); r.onsuccess = () => { db.close(); resolve(r.result); }; });
  })).toMatchObject({ positionSeconds: 42, pending: true, studentId: 101, lessonId: 11, watchedIntervals: [[0, 4]], offlineWatchedIntervals: [[0, 4]] });
  await expect(page.getByText(/Saved on this device · Awaiting verification/)).toBeVisible();
  await expect(page.getByText(/Offline parts saved: 4%/)).toBeVisible();
  control.setFail(false);
  await context.setOffline(false);
  await expect.poll(() => progressFor(mock, 101).last_position_seconds, { timeout: 15000 }).toBe(42);
  await expect(page.getByText(/Your saved position is up to date/)).toBeVisible();
  await expect(page.getByText(/watch the parts you viewed offline again while online/)).toBeVisible();
  expect(progressFor(mock, 101).watched_seconds || 0).toBe(0);
  expect(mock.progressCalls.some(call => call.sync?.update_id && call.sync?.playback_session_id)).toBe(true);
});

test('keeps pending IndexedDB progress scoped to its student during account switching', async ({ page, context }) => {
  const mock: MockPortal = { userId: 101, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  const first = await installPortalMocks(page, mock);
  await signIn(page, 'student-101@example.test');
  const videoA = await openLesson(page);
  first.setFail(true);
  await videoA.evaluate(element => { element.currentTime = 40; element.dispatchEvent(new Event('timeupdate')); });
  await expect.poll(async () => page.evaluate(async () => {
    const db = await new Promise<IDBDatabase>(resolve => { const r = indexedDB.open('student-lesson-progress-v1'); r.onsuccess = () => resolve(r.result); });
    return await new Promise<any>(resolve => { const r = db.transaction('progress').objectStore('progress').get([101, 11]); r.onsuccess = () => { db.close(); resolve(r.result); }; });
  })).toMatchObject({ studentId: 101, positionSeconds: 40, pending: true });

  const secondPage = await context.newPage();
  const second = await installPortalMocks(secondPage, mock, 202);
  await signIn(secondPage, 'student-202@example.test');
  await openLesson(secondPage);
  await expect.poll(async () => secondPage.evaluate(async () => {
    const db = await new Promise<IDBDatabase>(resolve => { const r = indexedDB.open('student-lesson-progress-v1'); r.onsuccess = () => resolve(r.result); });
    return await new Promise<any[]>(resolve => { const r = db.transaction('progress').objectStore('progress').getAll(); r.onsuccess = () => { db.close(); resolve(r.result); }; });
  })).toEqual(expect.arrayContaining([expect.objectContaining({ studentId: 101, pending: true }), expect.objectContaining({ studentId: 202 })]));
  expect(second.calls.some(call => call.position_seconds === 40)).toBe(false);
  expect(mock.progressByUser.get(202)?.last_position_seconds).not.toBe(40);
});

test('keeps the later server revision when two tabs submit delayed progress out of order', async ({ page, context }) => {
  const mock: MockPortal = { userId: 101, progressCalls: [], progressByUser: new Map(), revisionByUser: new Map(), updateIds: new Set() };
  const first = await installPortalMocks(page, mock);
  await signIn(page);
  const hold = await first.holdNextProgress();
  const videoA = await openLesson(page);
  await hold.reached;

  const secondPage = await context.newPage();
  const second = await installPortalMocks(secondPage, mock, 101);
  await signIn(secondPage);
  const videoB = await openLesson(secondPage);
  await expect.poll(() => progressFor(mock, 101).sync_revision).toBeGreaterThan(0);
  await videoB.evaluate(element => { element.currentTime = 30; element.dispatchEvent(new Event('timeupdate')); });
  await expect.poll(() => progressFor(mock, 101).last_position_seconds).toBe(30);

  await videoA.evaluate(element => { element.currentTime = 80; element.dispatchEvent(new Event('timeupdate')); });
  hold.release();
  await expect(page.getByText(/Your saved progress is safe\. A newer saved position is being kept\./i)).toBeVisible();
  expect(progressFor(mock, 101).last_position_seconds).toBe(30);
  const sessionA = first.calls.find(call => call.sync)?.sync.playback_session_id;
  const sessionB = second.calls.map(call => call.sync?.playback_session_id).find(id => id && id !== sessionA);
  expect(sessionA).toBeTruthy();
  expect(sessionB).toBeTruthy();
  expect(sessionA).not.toBe(sessionB);
});

