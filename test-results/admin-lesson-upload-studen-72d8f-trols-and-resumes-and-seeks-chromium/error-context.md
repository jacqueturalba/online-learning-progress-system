# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: admin-lesson-upload.spec.ts >> student playback uses the protected stream, hides download controls, and resumes and seeks
- Location: tests\e2e\admin-lesson-upload.spec.ts:75:1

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
  7   |       configurable: true,
  8   |       get() {
  9   |         if (this.name === '785.188-mb.mp4') return 785_188_000;
  10  |         if (this.name === 'exact-limit.mp4') return 1000 * 1024 * 1024;
  11  |         if (this.name === 'too-large.mp4') return 1000 * 1024 * 1024 + 1;
  12  |         return fileSize?.get?.call(this);
  13  |       },
  14  |     });
  15  |   });
  16  |   await page.route('**/api/me', route => route.fulfill({ json: { user: { id: 1, name: 'Admin', email: 'admin@example.test', role: 'admin' } } }));
  17  |   await page.route('**/api/admin/dashboard', route => route.fulfill({ json: { total_students: 0, active_students: 0, total_lessons: 0, completed_lessons: 0, transfer_eligible_students: 0, students_by_category: [], recent_activity: [] } }));
  18  |   await page.route('**/login', route => route.fulfill({ status: 200, json: { user: { id: 1, role: 'admin' } } }));
  19  |   let createCount = 0;
  20  |   await page.route('**/api/admin/lessons**', async route => {
  21  |     if (route.request().method() !== 'POST') return route.fulfill({ json: {
  22  |       lessons: { data: [], total: 0, current_page: 1, last_page: 1 },
  23  |       categories: [{ id: 1, name: 'Basic', deleted_at: null }],
  24  |     } });
  25  |     createCount++;
  26  |     await new Promise(resolve => setTimeout(resolve, 1200));
  27  |     if (createCount <= 2) return route.fulfill({ status: 201, json: { lesson: { id: createCount } } });
  28  |     if (createCount === 4) return route.fulfill({ status: 413, json: { message: 'Request body too large' } });
  29  |     return route.fulfill({ status: 422, json: { message: 'The given data was invalid.', errors: { video: ['The video field must be a file of type: mp4, mov, webm, m4v, avi.'] } } });
  30  |   });
  31  | 
  32  |   await page.goto('/');
  33  |   await page.evaluate(async () => {
  34  |     const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
  35  |     await fetch('/login', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ email: 'admin@example.test', password: 'ChangeMe123!' }) });
  36  |   });
  37  |   await page.goto('/admin/lessons');
  38  |   await page.locator('.lesson-editor-form select').selectOption('1');
  39  |   await page.getByLabel('Title').fill('First upload');
  40  |   await page.getByLabel('Video Upload').setInputFiles({ name: '785.188-mb.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(1024) });
  41  |   await page.getByRole('button', { name: 'Add lesson' }).click();
  42  | 
  43  |   const progress = page.getByRole('progressbar', { name: 'Video upload progress' });
  44  |   await expect(progress).toBeVisible();
  45  |   await expect(page.getByRole('button', { name: 'Uploading…' })).toBeDisabled();
  46  |   await expect(progress).toHaveAttribute('max', '100');
  47  |   await expect(page.getByRole('status')).toContainText(/Uploading video · \d+%/);
  48  |   await expect(page.getByRole('status')).toContainText('Lesson added.', { timeout: 5000 });
  49  | 
  50  |   await page.locator('.lesson-editor-form select').selectOption('1');
  51  |   await page.getByLabel('Title').fill('Exact limit upload');
  52  |   await page.getByLabel('Video Upload').setInputFiles({ name: 'exact-limit.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(1024) });
  53  |   await page.getByRole('button', { name: 'Add lesson' }).click();
  54  |   await expect(page.getByRole('status')).toContainText('Lesson added.', { timeout: 5000 });
  55  | 
  56  |   await page.locator('.lesson-editor-form select').selectOption('1');
  57  |   await page.getByLabel('Title').fill('Keep these details');
  58  |   await page.getByLabel('Video Upload').setInputFiles({ name: 'too-large.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(1024) });
  59  |   await expect(page.getByRole('alert')).toContainText('The video is too large. Choose a file no larger than 1000 MB.');
  60  |   await expect(page.getByLabel('Title')).toHaveValue('Keep these details');
  61  | 
  62  |   await page.getByLabel('Title').fill('Keep these details');
  63  |   await page.getByLabel('Video Upload').setInputFiles({ name: 'second.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(3 * 1024 * 1024) });
  64  |   await page.getByRole('button', { name: 'Add lesson' }).click();
  65  |   await expect(page.getByRole('alert')).toContainText('Unsupported video type. Choose an MP4, MOV, WebM, M4V, or AVI file.');
  66  |   await expect(page.getByLabel('Title')).toHaveValue('Keep these details');
  67  |   await expect(page.getByLabel('Video Upload')).toHaveValue(/second\.mp4/);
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
> 107 |   await page.getByRole('button', { name: 'Continue learning' }).click();
      |                                                                 ^ Error: locator.click: Test timeout of 30000ms exceeded.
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
  168 |   await page.getByRole('button', { name: 'Continue learning' }).click();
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
```