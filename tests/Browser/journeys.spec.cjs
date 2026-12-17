const {test, expect} = require('@playwright/test');
const origin = name => `https://${name}.test:9443`;

async function login(page, person, site = 'northcoast', factor = true) {
  await page.goto(`${origin(site)}/wp-login.php`);
  await submitLogin(page, person, factor);
}

// Fills the login form already on screen, keeping its redirect target.
async function submitLogin(page, person, factor = true) {
  await page.getByLabel('Username or Email Address').fill(person);
  await page.getByLabel('Password', {exact:true}).fill('browser-test-password');
  if (factor && person !== 'morgan') await page.getByLabel('Second factor').fill('654321');
  await page.getByRole('button', {name:'Log In', exact:true}).click();
}

// Opening a login page is the whole request: the page checks the identity
// session itself and signs in when it can.
async function sso(page, site, path = '/wp-admin/edit.php') {
  await page.goto(`${origin(site)}/wp-login.php?redirect_to=${encodeURIComponent(origin(site)+path)}`);
}

async function expectPlainLoginForm(page, site) {
  await expect(page).toHaveURL(new RegExp(`^${origin(site)}/wp-login\\.php\\?pv_wpms_sso_checked=none`));
  await expect(page.getByLabel('Username or Email Address')).toBeVisible();
  await expect(page.locator('#pv-ms-sso-button')).toHaveCount(0);
  await expect(page.locator('.notice-error')).toHaveCount(0);
}

async function identity(page, site) {
  await page.goto(`${origin(site)}/?pv_browser_identity=1`);
  return JSON.parse(await page.locator('body').innerText());
}

test('SSO-001 completed local login creates separate hub and destination cookies', async ({page, context}) => {
  await login(page, 'alex');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  const before = (await context.cookies()).filter(cookie => cookie.name.startsWith('wordpress_logged_in'));
  expect(before.map(cookie => cookie.domain).sort()).toEqual(['auth.test', 'northcoast.test']);
  expect(before.every(cookie => cookie.secure && cookie.httpOnly)).toBe(true);
  await sso(page, 'southmountain');
  await expect(page).toHaveURL(`${origin('southmountain')}/wp-admin/edit.php`);
  const after = (await context.cookies()).filter(cookie => cookie.name.startsWith('wordpress_logged_in'));
  expect(after.map(cookie => cookie.domain).sort()).toEqual(['auth.test', 'northcoast.test', 'southmountain.test']);
  expect((await identity(page, 'southmountain')).user).toBe('alex');
});

test('SSO-009 site-local user signs in without a hand-off to the identity site', async ({page, context}) => {
  await page.goto(`${origin('northcoast')}/wp-login.php`);
  await expectPlainLoginForm(page, 'northcoast');
  const visited = [];
  page.on('request', request => request.isNavigationRequest() && visited.push(new URL(request.url()).hostname));
  await submitLogin(page, 'casey');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  expect(visited).not.toContain('auth.test');
  const cookies = (await context.cookies()).filter(cookie => cookie.name.startsWith('wordpress_logged_in'));
  expect(cookies.map(cookie => cookie.domain)).toEqual(['northcoast.test']);
});

test('SSO-002 site-local user sees only the local form on another site', async ({page}) => {
  await login(page, 'casey');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  await sso(page, 'southmountain');
  await expectPlainLoginForm(page, 'southmountain');
  expect((await identity(page, 'southmountain')).user).toBe('');
  expect((await identity(page, 'northcoast')).user).toBe('casey');
});

test('SSO-010 after signing out the login page offers one click instead of signing in', async ({page}) => {
  await login(page, 'alex');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  await sso(page, 'southmountain');
  await expect(page).toHaveURL(`${origin('southmountain')}/wp-admin/edit.php`);
  await page.goto(`${origin('southmountain')}/wp-login.php?action=logout`);
  await page.getByRole('link', {name: 'log out'}).click();
  await expect(page).toHaveURL(/loggedout=true/);
  expect((await identity(page, 'southmountain')).user).toBe('');
  await page.goto(`${origin('southmountain')}/wp-login.php?loggedout=true`);
  const button = page.locator('#pv-ms-sso-button');
  await expect(button).toContainText('Continue as alex');
  await button.click();
  await expect(page).toHaveURL(`${origin('southmountain')}/wp-admin/`);
  expect((await identity(page, 'southmountain')).user).toBe('alex');
});

test('SSO-003 membership permits SSO across actual networks', async ({page}) => {
  await login(page, 'riley');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  const coast = await identity(page, 'northcoast');
  await sso(page, 'ridgeview');
  await expect(page).toHaveURL(`${origin('ridgeview')}/wp-admin/edit.php`);
  const mountain = await identity(page, 'ridgeview');
  expect(mountain.user).toBe('riley');
  expect(mountain.network).not.toBe(coast.network);
});

test('SSO-004 shared identity does not permit an unassigned network', async ({page}) => {
  await login(page, 'alex');
  await expect(page).toHaveURL(`${origin('northcoast')}/wp-admin/`);
  await sso(page, 'ridgeview');
  await expectPlainLoginForm(page, 'ridgeview');
  expect((await identity(page, 'ridgeview')).user).toBe('');
});

test('SSO-005 unfinished second factor issues no authenticated cookies', async ({page, context}) => {
  await login(page, 'alex', 'northcoast', false);
  await expect(page.getByText('Complete the test second factor.')).toBeVisible();
  expect((await context.cookies()).filter(cookie => cookie.name.startsWith('wordpress_logged_in'))).toEqual([]);
});

test('SSO-006 another hub identity remains signed in after conflict', async ({page}) => {
  await login(page, 'morgan', 'auth');
  await expect(page).toHaveURL(`${origin('auth')}/wp-admin/`);
  await login(page, 'alex');
  await expect(page.getByText(/A different account is signed into the identity site/)).toBeVisible();
  expect((await identity(page, 'auth')).user).toBe('morgan');
  expect((await identity(page, 'northcoast')).user).toBe('alex');
});

test('SAML-001 OneLogin response carries an existing member to requested site', async ({page}) => {
  await page.goto(`${origin('ridgeview')}/wp-login.php`);
  await page.locator('#pv-ms-sso-saml-button').click();
  await expect(page).toHaveURL(/onelogin\.test/);
  await page.getByRole('button', {name:'Continue from test OneLogin'}).click();
  await expect(page).toHaveURL(`${origin('ridgeview')}/wp-admin/`);
  expect((await identity(page, 'ridgeview')).user).toBe('riley');
});

test('SAML-004 a super admin adds, saves, and removes groups with roles', async ({page}) => {
  // The root site is plain HTTP and the identity site HTTPS, so sign in without following redirects.
  await page.request.post('http://localhost:8894/wp-login.php', {
    form: {log: 'admin', pwd: 'password', 'wp-submit': 'Log In', testcookie: '1'},
    headers: {Cookie: 'wordpress_test_cookie=WP%20Cookie%20check'},
    maxRedirects: 0,
  });
  await page.goto('http://localhost:8894/wp-admin/network/settings.php?page=pv-ms-sso');
  const rows = page.locator('#pv-ms-sso-role-map tbody tr');
  const checkedRoles = row => row.getByRole('checkbox', {checked: true}).evaluateAll(boxes => boxes.map(box => box.value));
  const save = async () => {
    await page.getByRole('button', {name: 'Save SAML settings'}).click();
    await expect(page.getByText('SAML settings saved.')).toBeVisible();
  };

  await rows.nth(0).getByRole('textbox').fill('Technical Support');
  await rows.nth(0).getByRole('checkbox', {name: 'Author', exact: true}).check();
  await rows.nth(0).getByRole('checkbox', {name: 'Editor', exact: true}).check();
  await page.getByRole('button', {name: 'Add group'}).click();
  await rows.nth(1).getByRole('textbox').fill('Network Operations');
  await rows.nth(1).getByRole('checkbox', {name: 'Administrator', exact: true}).check();
  await save();

  // Two saved groups and the empty row for the next one.
  await expect(rows).toHaveCount(3);
  await expect(rows.nth(0).getByRole('textbox')).toHaveValue('Technical Support');
  expect((await checkedRoles(rows.nth(0))).sort()).toEqual(['author', 'editor']);
  await expect(rows.nth(1).getByRole('textbox')).toHaveValue('Network Operations');
  expect(await checkedRoles(rows.nth(1))).toEqual(['administrator']);

  await rows.nth(0).getByRole('button', {name: 'Remove'}).click();
  await save();
  await expect(rows).toHaveCount(2);
  await expect(rows.nth(0).getByRole('textbox')).toHaveValue('Network Operations');

  await rows.nth(0).getByRole('button', {name: 'Remove'}).click();
  await save();
  await expect(rows).toHaveCount(1);
  await expect(rows.nth(0).getByRole('textbox')).toHaveValue('');
});
