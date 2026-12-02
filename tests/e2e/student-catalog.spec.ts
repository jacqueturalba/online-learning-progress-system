import { expect, test, type Page } from '@playwright/test';

const learningResponse = {
  categories: [
    { id: 1, name: 'Basic', description: '', thumbnail_url: null, background_color: null, total_lessons: 0, completed_lessons: 0, progress_percentage: 0, lessons: [] },
    { id: 2, name: 'Introductory', description: 'Start here', thumbnail_url: null, background_color: null, total_lessons: 2, completed_lessons: 0, progress_percentage: 0, lessons: [
      { id: 20, title: 'Welcome lesson', description: '', thumbnail_url: null, video_stream_url: null, has_video: true, duration_seconds: 90, sort_order: 1, is_unlocked: true, realization_submitted: false, progress: null },
      { id: 21, title: 'Second lesson', description: '', thumbnail_url: null, video_stream_url: null, has_video: true, duration_seconds: 90, sort_order: 2, is_unlocked: false, realization_submitted: false, progress: null },
    ] },
  ],
  enrollment: { eligible: true, requirement_enabled: false, category_name: null, lesson_number: 0, status: 'not_started', revision_reason: null },
  milestone: null,
};

async function mockStudent(page: Page, learningHandler: Parameters<Page['route']>[1]) {
  await page.route('**/api/branding', route => route.fulfill({ json: { branding: {
    brand_name: 'Bible Study Portal', brand_description: 'Learn together', logo_url: null,
    colors: { primary: '#075c78', secondary: '#27815b', accent: '#8ad2e5', background: '#f4f8fa', text: '#153746' },
  } } }));
  await page.route('**/api/me', route => route.fulfill({ json: { user: {
    id: 41, name: 'Test Student', email: 'student@example.test', role: 'student', must_change_password: false,
  } } }));
  await page.route('**/api/learning', learningHandler);
}

test('renders active categories and their published lessons from the learning API', async ({ page }) => {
  await mockStudent(page, route => route.fulfill({ json: learningResponse }));
  await page.goto('/login');

  await expect(page.getByRole('heading', { name: 'Introductory', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Welcome lesson' })).toBeVisible();
  await expect(page.getByText('Your courses will appear here once they’re published.')).toHaveCount(0);
});

test('shows an API error and retry action when courses fail to load', async ({ page }) => {
  let requests = 0;
  await mockStudent(page, route => {
    requests++;
    return requests === 1
      ? route.fulfill({ status: 503, json: { message: 'Course service is temporarily unavailable.' } })
      : route.fulfill({ json: learningResponse });
  });
  await page.goto('/login');

  await expect(page.getByRole('alert')).toContainText('Course service is temporarily unavailable.');
  await expect(page.getByText('Your courses will appear here once they’re published.')).toHaveCount(0);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(page.getByRole('heading', { name: 'Introductory', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Welcome lesson' })).toBeVisible();
});
