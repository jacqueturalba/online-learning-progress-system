import { expect, test, type Page } from '@playwright/test';
import qrcode from 'qrcode-generator';

const branding = {
  brand_name: 'Bible Study Portal', brand_description: 'Learn together', logo_url: null,
  colors: { primary: '#075c78', secondary: '#27815b', accent: '#8ad2e5', background: '#f4f8fa', text: '#153746' },
};

async function openStudentReferral(page: Page, registrations: unknown[]) {
  await page.route('**/api/branding', route => route.fulfill({ json: { branding } }));
  await page.route('**/api/me', route => route.fulfill({ status: 401, json: { message: 'Unauthenticated.' } }));
  await page.route('**/login', route => route.request().method() === 'POST'
    ? route.fulfill({ json: { user: { id: 120, name: 'Referral Student', email: 'referral-student@example.test', role: 'student', is_learner: true }, redirect: '/' } })
    : route.continue());
  await page.route('**/api/referrals/mine', route => route.fulfill({ json: {
    referral_url: 'https://biblestudy.zcmc.org.ph/register?ref=STUDENT-REFERRAL-CODE',
    short_url: 'https://biblestudy.zcmc.org.ph/r/abc123xyz789',
    registrations,
  } }));

  await page.goto('/login');
  await page.getByLabel('Email or serial number').fill('referral-student@example.test');
  await page.getByLabel('Password', { exact: true }).fill('StrongPass123!');
  await page.getByRole('button', { name: 'Sign in' }).click();
  if ((page.viewportSize()?.width || 1024) <= 650) await page.locator('.mobile-menu').click();
  await page.getByRole('link', { name: 'Referral' }).click();
}

test('Student Referral tab presents Pay It Forward and keeps sharing actions and registered people', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  await openStudentReferral(page, [{ name: 'Invited Learner', registered_at: '2026-04-12T10:00:00Z', status: 'Active' }]);

  await expect(page.getByRole('heading', { name: 'Pay It Forward' })).toBeVisible();
  await expect(page.getByText('Share the opportunity to know God more deeply.')).toBeVisible();
  await expect(page.getByRole('region', { name: 'Share the opportunity' }).locator('code').first())
    .toHaveText('https://biblestudy.zcmc.org.ph/r/abc123xyz789');
  await expect(page.getByText('Your personal QR code')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Open short link' }))
    .toHaveAttribute('href', 'https://biblestudy.zcmc.org.ph/r/abc123xyz789');
  const qr = page.getByRole('img', { name: 'QR code for your personal student registration link' });
  const qrSvg = decodeURIComponent((await qr.getAttribute('src'))!.split(',', 2)[1]);
  const expectedQr = qrcode(0, 'M');
  expectedQr.addData('https://biblestudy.zcmc.org.ph/r/abc123xyz789', 'Byte');
  expectedQr.make();
  expect(qrSvg).toBe(expectedQr.createSvgTag({ cellSize: 6, margin: 4, scalable: true }));

  await page.getByRole('button', { name: 'Copy Link' }).click();
  await expect.poll(() => page.evaluate(() => navigator.clipboard.readText()))
    .toBe('https://biblestudy.zcmc.org.ph/r/abc123xyz789');
  await page.getByText('Show original registration link').click();
  await expect(page.locator('.invite-original code'))
    .toHaveText('https://biblestudy.zcmc.org.ph/register?ref=STUDENT-REFERRAL-CODE');
  await page.getByRole('button', { name: 'Copy original link' }).click();
  await expect.poll(() => page.evaluate(() => navigator.clipboard.readText()))
    .toBe('https://biblestudy.zcmc.org.ph/register?ref=STUDENT-REFERRAL-CODE');

  await expect(page.getByRole('heading', { name: "The opportunity you've shared" })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'Invited Learner' })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'Active' })).toBeVisible();
  await expect(page.getByText("By sharing what you've discovered, you can help someone else take their first step toward understanding God's Word.")).toBeVisible();
});

test('Student Referral tab shows the gentle empty state when there are no registrations', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openStudentReferral(page, []);
  await expect(page.getByText('Your sharing journey starts here.')).toBeVisible();
  await expect(page.getByText("Your personal link is ready whenever you'd like to share the opportunity with someone.")).toBeVisible();
  await expect(page.getByRole('button', { name: 'Copy Link' })).toBeVisible();
  await expect(page.getByText('Your personal QR code')).toBeVisible();
  await expect(page.getByText(/target|quota|progress/i)).toHaveCount(0);
});
