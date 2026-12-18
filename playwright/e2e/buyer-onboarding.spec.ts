import { test, expect, Page, APIRequestContext } from '@playwright/test'
import {
  sendWebhook,
  buildBuyerStatePayload,
  buildBuyerLimitUpdatedPayload,
  BuyerStateTopic,
} from '../helpers/webhook'

const MAGENTO_URL = (process.env.MAGENTO_URL || '').replace(/\/$/, '')
const WEBHOOK_SECRET = process.env.WEBHOOK_SECRET || ''

const TEST_CUSTOMER = {
  email: `buyer.test.${Date.now()}@example.com`,
  password: 'Test123!@#',
  firstName: 'Test',
  lastName: 'Buyer',
  company: 'Test Company GmbH',
  street: 'Keizersgracht 100',
  city: 'Amsterdam',
  zip: '1015 AA',
  country: 'NL',
  phone: '+493031196513',
}

async function createCustomerAccount(page: Page) {
  await page.goto(`${MAGENTO_URL}/customer/account/create/`)
  await page.locator('#firstname').fill(TEST_CUSTOMER.firstName)
  await page.locator('#lastname').fill(TEST_CUSTOMER.lastName)
  await page.locator('#email_address').fill(TEST_CUSTOMER.email)
  await page.locator('#password').fill(TEST_CUSTOMER.password)
  await page.locator('#password-confirmation').fill(TEST_CUSTOMER.password)
  await page.locator('button.action.submit.primary').click()
  await page.waitForURL('**/customer/account/**', { timeout: 30_000 })
}

async function loginCustomer(page: Page) {
  await page.goto(`${MAGENTO_URL}/customer/account/login/`)
  await page.waitForLoadState('domcontentloaded')
  // Wait for the actual password field to appear in the DOM
  await page.waitForSelector('input[name="login[username]"]', { timeout: 15_000 })
  await page.fill('input[name="login[username]"]', TEST_CUSTOMER.email)
  await page.fill('input[name="login[password]"]', TEST_CUSTOMER.password)
  // #send2 also exists in the hidden authentication popup, so target the login form
  await page.locator('#login-form button.action.login').click()
  await page.waitForURL('**/customer/account/**', { timeout: 30_000 })
}

async function ensureLoggedIn(page: Page) {
  try {
    await loginCustomer(page)
  } catch {
    await createCustomerAccount(page)
  }
}

async function addBillingAddress(page: Page) {
  await page.goto(`${MAGENTO_URL}/customer/address/new/`)
  await page.waitForSelector('#form-validate', { timeout: 15_000 })
  await page.locator('#firstname').fill(TEST_CUSTOMER.firstName)
  await page.locator('#lastname').fill(TEST_CUSTOMER.lastName)

  const companyField = page.locator('#company')
  if (await companyField.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await companyField.fill(TEST_CUSTOMER.company)
  }

  const phoneField = page.locator('#telephone')
  if (await phoneField.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await phoneField.fill(TEST_CUSTOMER.phone)
  }

  await page.locator('#street_1').fill(TEST_CUSTOMER.street)
  await page.locator('#city').fill(TEST_CUSTOMER.city)
  await page.locator('#zip').fill(TEST_CUSTOMER.zip)
  await page.locator('#country').selectOption(TEST_CUSTOMER.country)

  // For NL, region is not required — fill text input if visible
  const regionText = page.locator('#region')
  if (await regionText.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await regionText.fill('Noord-Holland')
  }

  const defaultBilling = page.locator('#primary_billing')
  if (await defaultBilling.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await defaultBilling.check()
  }

  const defaultShipping = page.locator('#primary_shipping')
  if (await defaultShipping.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await defaultShipping.check()
  }

  // Wait for button to become enabled
  await page.locator('button.action.save.primary:not([disabled])').waitFor({ timeout: 10_000 })
  await page.locator('button.action.save.primary').click()
  await page.waitForSelector('.message-success', { timeout: 15_000 })
}

test.describe.serial('Buyer Onboarding', () => {
  test('create customer and show apply form', async ({ page }) => {
    await createCustomerAccount(page)

    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    const currentUrl = page.url()

    if (currentUrl.includes('/customer/account/login')) {
      console.log('Buyer onboarding is disabled in config — skipping UI assertions')
      return
    }

    const applySection = page.locator('.mondu-buyer-account')
    await expect(applySection).toBeVisible({ timeout: 10_000 })
  })

  test('apply button requires GDPR consent', async ({ page }) => {
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)

    if (page.url().includes('/customer/account/login')) {
      console.log('Buyer onboarding disabled — skipping')
      return
    }

    const applyBtn = page.locator('#mondu-apply-button')
    if (await applyBtn.isVisible({ timeout: 5_000 }).catch(() => false)) {
      // Without consent the page warns (in the store language) and sends nothing.
      const applyRequests: string[] = []
      page.on('request', (r) => { if (r.url().includes('/mondu/buyer/apply')) applyRequests.push(r.url()) })
      const dialogShown = page.waitForEvent('dialog').then(async (dialog) => {
        expect(dialog.message()).toBeTruthy()
        await dialog.accept()
      })

      await applyBtn.click()
      await dialogShown
      await expect(applyBtn).not.toHaveClass(/disabled/)
      expect(applyRequests).toHaveLength(0)
    }
  })

  test('the Mondu account is on the Stored Payment Methods page', async ({ page }) => {
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/customer/account/`)

    // no own navigation link any more
    await expect(page.locator('a[href*="mondu/buyer"]')).toHaveCount(0)

    // the former page sends the customer to the Mondu account
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await page.waitForURL('**/vault/cards/listaction/**')
    await expect(page.locator('#mondu-account')).toBeVisible()
  })
})

// external_reference_id of a buyer record is "{customerId}_{websiteId}".
async function getExternalReferenceId(request: APIRequestContext): Promise<string> {
  const tokenResponse = await request.post(`${MAGENTO_URL}/rest/V1/integration/customer/token`, {
    data: { username: TEST_CUSTOMER.email, password: TEST_CUSTOMER.password },
  })
  expect(tokenResponse.ok()).toBe(true)
  const token = await tokenResponse.json()
  const meResponse = await request.get(`${MAGENTO_URL}/rest/V1/customers/me`, {
    headers: { Authorization: `Bearer ${token}` },
  })
  expect(meResponse.ok()).toBe(true)
  const me = await meResponse.json()
  return `${me.id}_${me.website_id}`
}

// Clicks "Apply Now" and returns the answer of the apply endpoint. The hosted page
// itself is replaced by a stub, so the test stays on the shop.
async function applyFromAccountPage(page: Page) {
  let answer: any = null
  await page.route(/\/mondu\/buyer\/apply/, async (route) => {
    const response = await route.fetch()
    answer = await response.json()
    await route.fulfill({ response })
  })
  await page.route(/mondu\.ai/, (route) =>
    route.request().isNavigationRequest()
      ? route.fulfill({ status: 200, contentType: 'text/html', body: '<p>hosted onboarding stub</p>' })
      : route.continue()
  )
  await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
  // Wait until the page scripts ran, so the click handler is attached.
  await page.waitForLoadState('networkidle')
  await page.locator('#mondu-gdpr-consent').check()
  await page.locator('#mondu-apply-button').click()
  await expect.poll(() => answer, { timeout: 30_000 }).not.toBeNull()
  if (answer.success) {
    await page.waitForURL(/mondu\.ai/)
  }
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  return answer
}

// Posts to the apply endpoint the way the page script does, for states without the button.
async function postApply(page: Page) {
  return page.evaluate(async (url) => {
    const response = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: 'gdpr_consent=1',
    })
    return response.json()
  }, `${MAGENTO_URL}/mondu/buyer/apply`)
}

async function sendBuyerState(request: APIRequestContext, topic: BuyerStateTopic, ref: string, uuid: string) {
  const response = await sendWebhook(request, topic, buildBuyerStatePayload(topic, ref, uuid, 'E2E Onboarding GmbH'), WEBHOOK_SECRET)
  expect(response.status()).toBe(200)
}

test.describe.serial('Buyer onboarding states and webhooks', () => {
  test.skip(!WEBHOOK_SECRET, 'WEBHOOK_SECRET is not set')

  const buyerUuid = `e2e-buyer-${Date.now()}`
  let externalRefId = ''

  test('apply, cancel and apply again', async ({ page, request }) => {
    await ensureLoggedIn(page)
    await addBillingAddress(page)
    externalRefId = await getExternalReferenceId(request)

    const first = await applyFromAccountPage(page)
    expect(first.success, JSON.stringify(first)).toBe(true)
    expect(first.hosted_page_url).toBeTruthy()

    await page.goto(`${MAGENTO_URL}/mondu/buyer/cancel`)
    await expect(page.locator('#mondu-apply-button')).toBeVisible()

    const second = await applyFromAccountPage(page)
    expect(second.success, JSON.stringify(second)).toBe(true)
    expect(second.hosted_page_url).toBeTruthy()
  })

  test('success return shows the review state and blocks a new application', async ({ page }) => {
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/success`)
    await expect(page.locator('.mondu-buyer-pending')).toBeVisible()
    await expect(page.locator('#mondu-apply-button')).toHaveCount(0)

    const answer = await postApply(page)
    expect(answer.success).toBe(false)
    expect(answer.message).toBeTruthy()
  })

  test('buyer/pending keeps the review state', async ({ page, request }) => {
    await sendBuyerState(request, 'buyer/pending', externalRefId, buyerUuid)
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await expect(page.locator('.mondu-buyer-pending')).toBeVisible()
  })

  test('buyer/accepted approves the buyer', async ({ page, request }) => {
    await sendBuyerState(request, 'buyer/accepted', externalRefId, buyerUuid)
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await expect(page.locator('.mondu-buyer-approved')).toBeVisible()
    await expect(page.locator('.mondu-company-name')).toHaveText('E2E Onboarding GmbH')

    const answer = await postApply(page)
    expect(answer.success).toBe(false)
    expect(answer.message).toBeTruthy()
  })

  test('a late buyer/pending does not undo the approval', async ({ page, request }) => {
    // Mondu retries a failed delivery later, so buyer/pending can arrive after buyer/accepted.
    await sendBuyerState(request, 'buyer/pending', externalRefId, buyerUuid)
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await expect(page.locator('.mondu-buyer-approved')).toBeVisible()
  })

  test('returning to the success URL after the webhook keeps the approval', async ({ page }) => {
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/success`)
    await expect(page.locator('.mondu-buyer-approved')).toBeVisible()
  })

  test('buyer/limit_updated stores the limits sent as strings', async ({ page, request }) => {
    const response = await sendWebhook(
      request,
      'buyer/limit_updated',
      buildBuyerLimitUpdatedPayload(externalRefId, buyerUuid, {
        purchasingLimitCents: 1234567,
        balanceCents: 34567,
        maxPurchaseValueCents: 1200000,
      }),
      WEBHOOK_SECRET
    )
    expect(response.status()).toBe(200)

    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    const limits = page.locator('.mondu-limit-grid .value')
    await expect(limits.nth(0)).toContainText(/12[.,]345[.,]67/)
    await expect(limits.nth(1)).toContainText(/(^|\D)345[.,]67/)
    await expect(limits.nth(2)).toContainText(/12[.,]000[.,]00/)
  })

  test('a negative max purchase value is shown as 0 and the eligible terms are stored', async ({ page, request }) => {
    // Once the balance exceeds a lowered limit, Mondu sends a negative max purchase value.
    const response = await sendWebhook(
      request,
      'buyer/limit_updated',
      buildBuyerLimitUpdatedPayload(
        externalRefId,
        buyerUuid,
        { purchasingLimitCents: 100000, balanceCents: 105000, maxPurchaseValueCents: -5000 },
        [{ payment_method: 'invoice', net_terms: [45] }]
      ),
      WEBHOOK_SECRET
    )
    expect(response.status()).toBe(200)

    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    const limits = page.locator('.mondu-limit-grid .value')
    await expect(limits.nth(0)).toContainText(/1[.,]000[.,]00/)
    await expect(limits.nth(2)).toContainText(/(^|\D)0[.,]00/)
    await expect(page.locator('.mondu-eligible-terms')).toContainText('45')
  })

  test('buyer/declined found by uuid is final', async ({ page, request }) => {
    // An unknown external_reference_id makes the module fall back to the buyer uuid.
    await sendBuyerState(request, 'buyer/declined', 'unknown_ref_' + Date.now(), buyerUuid)
    await loginCustomer(page)
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await expect(page.locator('.mondu-buyer-declined .message.warning')).toBeVisible()
    await expect(page.locator('#mondu-apply-button')).toHaveCount(0)

    // Mondu refuses a declined buyer, so the shop does not start a new application either.
    const answer = await postApply(page)
    expect(answer.success).toBe(false)
  })
})

test.describe('Buyer webhook edge cases', () => {
  test.skip(!WEBHOOK_SECRET, 'WEBHOOK_SECRET is not set')

  test('unknown buyer is answered with 200', async ({ request }) => {
    const payload = buildBuyerStatePayload('buyer/accepted', 'nonexistent_ref', 'nonexistent-uuid')
    const response = await sendWebhook(request, 'buyer/accepted', payload, WEBHOOK_SECRET)
    expect(response.status()).toBe(200)
    expect((await response.json()).error).toBe(0)
  })

  test('buyer webhook without references is rejected with 400', async ({ request }) => {
    const payload = { topic: 'buyer/accepted', buyer: { state: 'accepted' } }
    const response = await sendWebhook(request, 'buyer/accepted', payload, WEBHOOK_SECRET)
    expect(response.status()).toBe(400)
  })

  test('buyer webhook with a malformed buyer is rejected with 400', async ({ request }) => {
    const payload = { topic: 'buyer/limit_updated', buyer: 'not-an-object' }
    const response = await sendWebhook(request, 'buyer/limit_updated', payload, WEBHOOK_SECRET)
    expect(response.status()).toBe(400)
  })

  test('buyer webhook with a wrong signature is ignored', async ({ request }) => {
    const payload = buildBuyerStatePayload('buyer/accepted', 'test_ref', 'some-uuid')
    const response = await sendWebhook(request, 'buyer/accepted', payload, 'wrong_secret')
    expect(response.status()).toBe(200)
    expect((await response.json()).error).toBe(0)
  })
})

test.describe('Buyer Controllers', () => {
  test('success redirect works', async ({ page }) => {
    await ensureLoggedIn(page)
    const response = await page.goto(`${MAGENTO_URL}/mondu/buyer/success`)
    // Should either show buyer page or redirect to login
    expect(response?.status()).toBeLessThan(500)
  })

  test('cancel redirect works', async ({ page }) => {
    await ensureLoggedIn(page)
    const response = await page.goto(`${MAGENTO_URL}/mondu/buyer/cancel`)
    expect(response?.status()).toBeLessThan(500)
  })

  test('declined redirect works', async ({ page }) => {
    await ensureLoggedIn(page)
    const response = await page.goto(`${MAGENTO_URL}/mondu/buyer/declined`)
    expect(response?.status()).toBeLessThan(500)
  })

  test('buyer page redirects to login for guest', async ({ page }) => {
    await page.context().clearCookies()
    await page.goto(`${MAGENTO_URL}/mondu/buyer/index`)
    await page.waitForURL('**/customer/account/login**', { timeout: 10_000 })
  })

  test('apply endpoint rejects unauthenticated request', async ({ request }) => {
    const response = await request.post(`${MAGENTO_URL}/mondu/buyer/apply`, {
      data: { gdpr_consent: 1 },
    })
    const body = await response.json()
    expect(body.success).toBe(false)
  })
})
