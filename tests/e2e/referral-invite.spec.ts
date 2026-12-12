import { expect, test, type Page } from '@playwright/test';

const branding = {
  brand_name: 'Bible Study Portal', brand_description: 'Learn together', logo_url: null,
  colors: { primary: '#075c78', secondary: '#27815b', accent: '#8ad2e5', background: '#f4f8fa', text: '#153746' },
};

async function mockSignedInDashboard(page: Page, role: 'admin' | 'member', referralUrl: string, shortUrl: string) {
  await page.route('**/api/branding', route => route.fulfill({ json: { branding } }));
  await page.route('**/api/me', route => route.fulfill({ status: 401, json: { message: 'Unauthenticated.' } }));
  await page.route('**/login', async route => {
    if (route.request().method() !== 'POST') return route.continue();
    await new Promise(resolve => setTimeout(resolve, 350));
    return route.fulfill({ json: { user: { id: 12, name: `Test ${role}`, email: `${role}@example.test`, role, must_change_password: false }, redirect: role === 'admin' ? '/admin/dashboard' : '/member/dashboard' } });
  });

  if (role === 'admin') {
    await page.route('**/api/admin/dashboard**', route => route.fulfill({ json: {
      referral: { serial_no: 'ADM-TEST-12', referral_url: referralUrl, short_url: shortUrl }, total_students: 0, active_students: 0,
      total_lessons: 0, completed_lessons: 0, transfer_eligible_students: 0,
      students_by_category: { data: [], current_page: 1, last_page: 1, total: 0, per_page: 25 }, recent_activity: [],
    } }));
  } else {
    await page.route('**/api/member/dashboard', route => route.fulfill({ json: {
      member: { serial_no: 'MEM-TEST-12', referral_url: referralUrl, short_url: shortUrl },
      summary: { invited_students: 0, active_students_30_days: 0, completed_lessons: 0 }, students: [],
    } }));
  }
}

for (const role of ['admin', 'member'] as const) {
  test(`${role} dashboard copies its short invite link and downloads its local QR code`, async ({ page, context }) => {
    const referralUrl = `http://localhost:8000/register?ref=${role.toUpperCase()}-UNIQUE-REFERRAL`;
    const shortUrl = 'http://localhost:8000/r/abc123xyz789';
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await mockSignedInDashboard(page, role, referralUrl, shortUrl);
    await page.goto('/login');

    await page.getByLabel('Email or serial number').fill(`${role}@example.test`);
    await page.getByLabel('Password', { exact: true }).fill('StrongPass123!');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('button', { name: 'Signing in…' })).toBeDisabled();

    const card = page.getByRole('region', { name: `${role === 'admin' ? 'Admin' : 'Member'} registration invitation` });
    await expect(card).toBeVisible();
    await expect(card.locator('code').first()).toHaveText(shortUrl);
    await card.getByText('Show original registration link').click();
    await expect(card.locator('details code')).toHaveText(referralUrl);
    const qr = card.getByRole('img', { name: 'QR code for your personal student registration link' });
    await expect(qr).toHaveAttribute('src', /^data:image\/svg\+xml;charset=utf-8,/);
    const encodedSvg = (await qr.getAttribute('src'))!.split(',', 2)[1];
    expect(decodeURIComponent(encodedSvg)).toContain('<svg');

    await card.getByRole('button', { name: 'Copy Short Link' }).click();
    await expect(card.getByRole('button', { name: 'Copied' })).toBeVisible();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(shortUrl);

    const downloadWait = page.waitForEvent('download');
    await card.getByRole('button', { name: 'Download QR code' }).click();
    const download = await downloadWait;
    expect(download.suggestedFilename()).toBe(`${role}-registration-qr.svg`);
    const stream = await download.createReadStream();
    let svg = '';
    for await (const chunk of stream!) svg += chunk.toString();
    expect(svg).toContain('<svg');
    await expect(qr).toBeVisible();
  });
}
