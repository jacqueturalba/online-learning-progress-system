import { expect, test, type Page } from '@playwright/test';

async function serveAuthenticatedMember(page: Page) {
  let appShell = '';
  const member = { id: 8042, name: 'Workspace Member', email: 'workspace-member@example.test', role: 'member', is_learner: false, promotion_access: true };

  await page.route('**/login', async route => {
    const response = await route.fetch();
    appShell = await response.text();
    await route.fulfill({ response, body: appShell });
  });
  await page.route('**/member/learning', async route => {
    if (route.request().isNavigationRequest()) {
      await route.fulfill({ status: 200, contentType: 'text/html', body: appShell });
      return;
    }
    await route.continue();
  });
  await page.route('**/api/me', route => route.fulfill({ json: { user: member } }));
  await page.route('**/api/branding', route => route.fulfill({ json: { branding: {
    brand_name: 'Learning Portal', brand_description: 'Learn at your own pace.', logo_url: null,
    colors: { primary: '#087E9B', secondary: '#126B52', accent: '#855F18', background: '#F7FAFC', text: '#17212B' },
  } } }));
  await page.route('**/api/member/dashboard', route => route.fulfill({ json: {
    member: { referral_url: '/register?ref=MEM-8042', short_url: '/r/abc123xyz789', serial_no: 'MEM-8042' },
    summary: { invited_students: 0, active_students_30_days: 0, completed_lessons: 0 }, students: [],
  } }));
  await page.route('**/api/member/learning', route => route.fulfill({ json: {
    categories: [], enrollment: { eligible: false, requirement_enabled: false, category_name: null, lesson_number: 0, status: 'not_started', revision_reason: null }, milestone: null,
  } }));

  await page.goto('/login');
}

test('ordinary Members can open, refresh, and see the active Student Workspace link on desktop', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await serveAuthenticatedMember(page);

  const memberNavigation = page.getByRole('navigation', { name: 'Member navigation' });
  const workspaceLink = memberNavigation.getByRole('link', { name: 'Student Workspace' });
  await expect(workspaceLink).toBeVisible();
  await expect(workspaceLink).toHaveAttribute('href', '/member/learning');
  await expect(memberNavigation.getByRole('link', { name: 'Promotion campaigns' })).toBeVisible();

  await workspaceLink.click();
  await expect(page).toHaveURL(/\/member\/learning$/);
  await expect(page.getByRole('heading', { name: /Good day, Workspace/ })).toBeVisible();
  await expect(page.locator('.sidebar .nav-item[aria-current="page"]')).toHaveText('Student Workspace');

  await page.reload();
  await expect(page).toHaveURL(/\/member\/learning$/);
  await expect(page.getByRole('heading', { name: /Good day, Workspace/ })).toBeVisible();
  await expect(page.locator('.sidebar .nav-item[aria-current="page"]')).toHaveText('Student Workspace');
});

test('ordinary Members can open the workspace from the mobile sidebar drawer', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await serveAuthenticatedMember(page);

  await page.locator('.mobile-menu').click();
  const memberNavigation = page.getByRole('navigation', { name: 'Member navigation' });
  const workspaceLink = memberNavigation.getByRole('link', { name: 'Student Workspace' });
  await expect(workspaceLink).toBeVisible();
  await workspaceLink.click();
  await expect(page).toHaveURL(/\/member\/learning$/);

  await page.locator('.mobile-menu').click();
  await expect(page.locator('.sidebar .nav-item[aria-current="page"]')).toHaveText('Student Workspace');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});
