# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: admin-lesson-upload.spec.ts >> student stays on a completed lesson until its realization unlocks Next Lesson
- Location: tests\e2e\admin-lesson-upload.spec.ts:128:1

# Error details

```
Test timeout of 30000ms exceeded.
```

```
Error: locator.click: Test timeout of 30000ms exceeded.
Call log:
  - waiting for getByRole('button', { name: 'Continue learning' })

```

# Page snapshot

```yaml
- main [ref=e3]:
  - generic [ref=e5]: Getting your learning space ready…
```

# Test source

```ts
  68  | 
  69  |   await page.getByLabel('Video Upload').setInputFiles({ name: 'server-rejected.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(1024) });
  70  |   await page.getByRole('button', { name: 'Add lesson' }).click();
  71  |   await expect(page.getByRole('alert')).toContainText('request-body limit is below the upload size');
  72  |   expect(createCount).toBe(4);
  73  | });
  74  | 
  75  | test('student playback uses the protected stream, hides download controls, and resumes and seeks', async ({ page }) => {
  76  |   await page.addInitScript(() => {
  77  |     const positions = new WeakMap<HTMLMediaElement, number>();
  78  |     Object.defineProperty(HTMLMediaElement.prototype, 'currentTime', {
  79  |       configurable: true,
  80  |       get() { return positions.get(this) ?? 0; },
  81  |       set(value: number) { positions.set(this, Number(value)); },
  82  |     });
  83  |     HTMLMediaElement.prototype.play = function () { this.dispatchEvent(new Event('play')); return Promise.resolve(); };
  84  |   });
  85  |   await page.route('**/api/me', route => route.fulfill({ json: { user: { id: 8, name: 'Student', email: 'student@example.test', role: 'student' } } }));
  86  |   await page.route('**/api/learning', route => route.fulfill({ json: { categories: [{
  87  |     id: 1, name: 'Basic', description: null, total_lessons: 1, completed_lessons: 0, progress_percentage: 0,
  88  |     lessons: [{ id: 9, title: 'Resume lesson', description: null, video_stream_url: null, has_video: true, duration_seconds: 100, sort_order: 1, is_unlocked: true, realization_submitted: false, progress: {
  89  |       last_position_seconds: 24, watched_seconds: 30, progress_percentage: 30, is_completed: false, last_watched_at: '2026-11-01T00:00:00Z',
  90  |     } }],
  91  |   }] } }));
  92  |   let lastPosition = -1;
  93  |   await page.route('**/api/lessons/9/playback-session', route => route.fulfill({ json: { video_url: '/api/lessons/9/video?playback=testtoken', playback_token: 'testtoken', expires_in_seconds: 7200 } }));
  94  |   await page.route('**/api/lessons/9/playback-session/renew', route => route.fulfill({ json: { video_url: '/api/lessons/9/video?playback=testtoken', playback_token: 'testtoken', expires_in_seconds: 7200 } }));
  95  |   await page.route('**/api/lessons/9/progress', async route => {
  96  |     const body = route.request().postDataJSON();
  97  |     lastPosition = body.position_seconds;
  98  |     return route.fulfill({ json: { progress: { last_position_seconds: lastPosition, watched_seconds: 30, progress_percentage: 30, is_completed: false, last_watched_at: '2026-11-02T00:00:00Z' } } });
  99  |   });
  100 |   let streamRequested = false;
  101 |   await page.route('**/api/lessons/9/video**', route => {
  102 |     streamRequested = true;
  103 |     return route.fulfill({ status: 200, contentType: 'video/mp4', body: Buffer.alloc(1024) });
  104 |   });
  105 | 
  106 |   await page.goto('/');
  107 |   await page.getByRole('button', { name: 'Continue learning' }).click();
  108 |   const video = page.locator('.lesson-modal video');
  109 |   await expect(video).toBeVisible();
  110 |   await expect(video).toHaveAttribute('controlslist', /nodownload/);
  111 |   await expect(video).toHaveAttribute('src', '/api/lessons/9/video?playback=testtoken');
  112 |   await expect(page.locator('.lesson-modal a[download]')).toHaveCount(0);
  113 |   const contextMenuPrevented = await video.evaluate(element => {
  114 |     const contextMenu = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
  115 |     element.dispatchEvent(contextMenu);
  116 |     const surfaceContextMenu = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
  117 |     element.closest('.video-player-surface')?.dispatchEvent(surfaceContextMenu);
  118 |     return contextMenu.defaultPrevented && surfaceContextMenu.defaultPrevented;
  119 |   });
  120 |   expect(contextMenuPrevented).toBe(true);
  121 |   await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  122 |   await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(24);
  123 |   await expect.poll(() => streamRequested).toBe(true);
  124 |   await video.evaluate(element => { element.currentTime = 45; element.dispatchEvent(new Event('timeupdate')); });
  125 |   await expect.poll(() => lastPosition).toBe(45);
  126 | });
  127 | 
  128 | test('student stays on a completed lesson until its realization unlocks Next Lesson', async ({ page }) => {
  129 |   await page.addInitScript(() => {
  130 |     const positions = new WeakMap<HTMLMediaElement, number>();
  131 |     Object.defineProperty(HTMLMediaElement.prototype, 'currentTime', {
  132 |       configurable: true,
  133 |       get() { return positions.get(this) ?? 0; },
  134 |       set(value: number) { positions.set(this, Number(value)); },
  135 |     });
  136 |     let playCalls = 0;
  137 |     (window as any).__playCalls = () => playCalls;
  138 |     HTMLMediaElement.prototype.play = function () { playCalls++; this.dispatchEvent(new Event('play')); return Promise.resolve(); };
  139 |   });
  140 |   let isCompleted = false;
  141 |   let hasRealization = false;
  142 |   await page.route('**/api/me', route => route.fulfill({ json: { user: { id: 9, name: 'Student', email: 'student@example.test', role: 'student' } } }));
  143 |   await page.route('**/api/learning', route => route.fulfill({ json: { categories: [{
  144 |     id: 1, name: 'Basic', description: null, total_lessons: 2, completed_lessons: isCompleted ? 1 : 0, progress_percentage: isCompleted ? 50 : 0,
  145 |     lessons: [
  146 |       { id: 11, title: 'Basic lesson 1', description: null, video_stream_url: null, has_video: true, duration_seconds: 100, sort_order: 1, is_unlocked: true, realization_submitted: hasRealization, progress: { last_position_seconds: 0, watched_seconds: isCompleted ? 90 : 0, progress_percentage: isCompleted ? 90 : 0, is_completed: isCompleted, last_watched_at: null } },
  147 |       { id: 12, title: 'Basic lesson 2', description: null, video_stream_url: null, has_video: true, duration_seconds: 100, sort_order: 2, is_unlocked: isCompleted && hasRealization, realization_submitted: false, progress: null },
  148 |     ],
  149 |   }] } }));
  150 |   await page.route('**/api/lessons/11/progress', route => route.fulfill({ json: { progress: { last_position_seconds: isCompleted ? 95 : 50, watched_seconds: isCompleted ? 90 : 50, progress_percentage: isCompleted ? 90 : 50, is_completed: isCompleted, last_watched_at: '2026-11-02T00:00:00Z' } } }));
  151 |   let realizationRequests = 0;
  152 |   await page.route('**/api/lessons/11/realizations', async route => {
  153 |     realizationRequests++;
  154 |     if (realizationRequests === 1) {
  155 |       return route.fulfill({ status: 422, json: { message: 'The given data was invalid.', errors: { realization: ['Please revise this response.'] } } });
  156 |     }
  157 |     hasRealization = true;
  158 |     return route.fulfill({ status: 201, json: { realization: { id: 5, lesson_id: 11, realization: 'I learned this lesson.', submitted_at: '2026-11-02T00:00:00Z' } } });
  159 |   });
  160 |   await page.route('**/api/lessons/*/playback-session', route => {
  161 |     const lessonId = route.request().url().match(/lessons\/(\d+)\/playback-session/)?.[1];
  162 |     return route.fulfill({ json: { video_url: `/api/lessons/${lessonId}/video?playback=testtoken`, playback_token: 'testtoken', expires_in_seconds: 7200 } });
  163 |   });
  164 |   await page.route('**/api/lessons/*/playback-session/renew', route => route.fulfill({ json: { playback_token: 'testtoken', expires_in_seconds: 7200 } }));
  165 |   await page.route('**/api/lessons/*/video**', route => route.fulfill({ status: 200, contentType: 'video/mp4', body: Buffer.alloc(1024) }));
  166 | 
  167 |   await page.goto('/');
> 168 |   await page.getByRole('button', { name: 'Continue learning' }).click();
      |                                                                 ^ Error: locator.click: Test timeout of 30000ms exceeded.
  169 |   let video = page.locator('.lesson-modal video');
  170 |   await expect(video).toBeVisible();
  171 |   await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  172 |   await video.evaluate(element => { element.currentTime = 50; element.dispatchEvent(new Event('ended')); });
  173 |   await expect(page.getByRole('heading', { name: 'Basic lesson 1' })).toBeVisible();
  174 |   await expect(page.getByRole('button', { name: 'Next Lesson' })).toBeDisabled();
  175 |   await expect(page.locator('.lesson-navigation-notice')).toContainText('Watch at least 90% of this lesson to unlock the next lesson.');
  176 | 
  177 |   isCompleted = true;
  178 |   await video.evaluate(element => { element.currentTime = 95; element.dispatchEvent(new Event('ended')); });
  179 |   await expect(page.getByRole('heading', { name: 'Basic lesson 1' })).toBeVisible();
  180 |   await expect(page.locator('.lesson-navigation-notice')).toContainText('Lesson complete. Submit your realization above to unlock the next lesson.');
  181 |   await expect(page.getByRole('button', { name: 'Next Lesson' })).toBeDisabled();
  182 | 
  183 |   await page.getByLabel('What is your take away from this lesson?').fill('I learned this lesson.');
  184 |   await page.getByRole('button', { name: 'Save realization' }).click();
  185 |   await expect(page.getByRole('alert')).toContainText('The given data was invalid.');
  186 |   await expect(page.getByLabel('What is your take away from this lesson?')).toHaveValue('I learned this lesson.');
  187 |   await page.getByRole('button', { name: 'Save realization' }).evaluate(button => { (button as HTMLButtonElement).click(); (button as HTMLButtonElement).click(); });
  188 |   await expect(page.getByRole('button', { name: 'Next Lesson' })).toBeEnabled();
  189 |   await expect(page.getByText('Realization saved. The next lesson is ready when you are.')).toBeVisible();
  190 |   expect(realizationRequests).toBe(2);
  191 |   const playCallsBeforeNext = await page.evaluate(() => (window as any).__playCalls());
  192 |   await page.getByRole('button', { name: 'Next Lesson' }).click();
  193 |   await expect(page.getByRole('heading', { name: 'Basic lesson 2' })).toBeVisible();
  194 |   await expect(page.getByRole('button', { name: 'Previous Lesson' })).toBeEnabled();
  195 |   video = page.locator('.lesson-modal video');
  196 |   await video.evaluate(element => element.dispatchEvent(new Event('loadedmetadata')));
  197 |   expect(await page.evaluate(() => (window as any).__playCalls())).toBe(playCallsBeforeNext);
  198 |   await page.getByRole('button', { name: 'Previous Lesson' }).click();
  199 |   await expect(page.getByRole('heading', { name: 'Basic lesson 1' })).toBeVisible();
  200 | });
  201 | 
  202 | test('renews a playback session during an hour-long paused and resumed lesson without changing the video URL or position', async ({ page }) => {
  203 |   const baseTime = Date.UTC(2026, 10, 13, 0, 0, 0);
  204 |   await page.clock.install({ time: new Date(baseTime) });
  205 |   await page.addInitScript(() => {
  206 |     const positions = new WeakMap<HTMLMediaElement, number>();
  207 |     Object.defineProperty(HTMLMediaElement.prototype, 'currentTime', {
  208 |       configurable: true,
  209 |       get() { return positions.get(this) ?? 0; },
  210 |       set(value) { positions.set(this, Number(value)); },
  211 |     });
  212 |     HTMLMediaElement.prototype.play = function () { this.dispatchEvent(new Event('play')); return Promise.resolve(); };
  213 |     HTMLMediaElement.prototype.pause = function () { this.dispatchEvent(new Event('pause')); };
  214 |   });
  215 |   await page.route('**/api/me', route => route.fulfill({ json: { user: { id: 10, name: 'Student', email: 'student@example.test', role: 'student' } } }));
  216 |   await page.route('**/api/learning', route => route.fulfill({ json: { categories: [{ id: 1, name: 'Basic', total_lessons: 1, completed_lessons: 0, progress_percentage: 0, lessons: [{
  217 |     id: 21, title: 'One hour lesson', has_video: true, video_stream_url: null, duration_seconds: 3600, sort_order: 1,
  218 |     is_unlocked: true, realization_submitted: false, progress: { last_position_seconds: 0, watched_seconds: 0, progress_percentage: 0, is_completed: false, last_watched_at: null },
  219 |   }] }] } }));
  220 |   let renewals = 0;
  221 |   await page.route('**/api/lessons/21/playback-session', route => route.fulfill({ json: {
  222 |     video_url: '/api/lessons/21/video?playback=stable-token', playback_token: 'stable-token', expires_in_seconds: 60 * 60,
  223 |   } }));
  224 |   await page.route('**/api/lessons/21/playback-session/renew', route => {
  225 |     renewals++;
  226 |     return route.fulfill({ json: { playback_token: 'stable-token', expires_in_seconds: 3 * 60 * 60 } });
  227 |   });
  228 |   const ranges: string[] = [];
  229 |   await page.route('**/api/lessons/21/video**', route => {
  230 |     ranges.push(route.request().headers().range || '');
  231 |     return route.fulfill({ status: route.request().headers().range ? 206 : 200, contentType: 'video/mp4', body: Buffer.alloc(1024), headers: route.request().headers().range ? { 'Content-Range': 'bytes 0-3/1024', 'Accept-Ranges': 'bytes' } : {} });
  232 |   });
  233 |   await page.route('**/api/lessons/21/progress', route => route.fulfill({ json: { progress: { last_position_seconds: 1800, watched_seconds: 1800, progress_percentage: 50, is_completed: true, last_watched_at: '2026-11-13T00:00:00Z' } } }));
  234 | 
  235 |   await page.goto('/');
  236 |   await page.getByRole('button', { name: 'One hour lesson' }).click();
  237 |   const video = page.locator('.lesson-modal video');
  238 |   await expect(video).toBeVisible();
  239 |   const originalUrl = await video.getAttribute('src');
  240 |   await video.evaluate(element => { element.play(); element.currentTime = 3300; element.dispatchEvent(new Event('timeupdate')); });
  241 |   await page.clock.fastForward(55 * 60 * 1000);
  242 |   await expect.poll(() => renewals).toBe(1);
  243 |   await expect(video).toHaveAttribute('src', originalUrl!);
  244 |   await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(3300);
  245 |   await video.evaluate(element => { element.pause(); element.currentTime = 3590; element.dispatchEvent(new Event('seeking')); });
  246 |   await page.evaluate(async url => {
  247 |     await fetch(url, { headers: { Range: 'bytes=0-3' } });
  248 |   }, originalUrl);
  249 |   expect(ranges).toContain('bytes=0-3');
  250 |   await video.evaluate(element => { element.play(); element.currentTime = 3591; element.dispatchEvent(new Event('timeupdate')); });
  251 |   await expect.poll(() => video.evaluate(element => element.currentTime)).toBe(3591);
  252 | });
  253 | 
```