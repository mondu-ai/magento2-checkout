import { expect, Page, Request, Route } from '@playwright/test'

const PRODUCT_URL = process.env.MAGENTO_PRODUCT_URL || ''

interface CustomerData {
  firstName?: string
  lastName?: string
  email?: string
  company?: string
  street?: string
  zip?: string
  city?: string
  country?: string
  phone?: string
}

export function defaultCustomer(company: string, overrides: Partial<CustomerData> = {}): CustomerData {
  return {
    firstName: process.env.BUYER_FIRST_NAME || 'Jane',
    lastName: process.env.BUYER_LAST_NAME || 'Doe',
    email: process.env.BUYER_EMAIL || `ac.good.${Date.now()}@example.com`,
    company,
    street: process.env.BUYER_STREET || 'Strassmannstr. 45',
    zip: process.env.BUYER_ZIP || '10122',
    city: process.env.BUYER_CITY || 'Berlin',
    country: process.env.BUYER_COUNTRY || 'DE',
    phone: process.env.BUYER_PHONE || '+493031196513',
    ...overrides,
  }
}

async function cartItemCount(page: Page): Promise<number> {
  const base = (process.env.MAGENTO_URL || '').replace(/\/$/, '')
  const body = await page.evaluate(async (url) => {
    const res = await fetch(`${url}/customer/section/load/?sections=cart`, {
      credentials: 'include',
    })
    return res.ok ? await res.json() : null
  }, base)

  return Number(body?.cart?.summary_count ?? 0)
}

export async function addProductToCart(page: Page): Promise<void> {
  // The click can land before Magento has bound the add-to-cart handler, which used to be
  // swallowed and only surfaced later as a confusing "cart is empty" at the checkout step.
  // Confirm against the cart section instead, and give the page a second chance.
  for (let attempt = 1; attempt <= 2; attempt++) {
    await page.goto(PRODUCT_URL)
    await page.waitForLoadState('domcontentloaded')

    const addButton = page.locator('#product-addtocart-button')
    await addButton.waitFor({ state: 'visible', timeout: 20_000 })
    await addButton.click()

    await Promise.race([
      page.waitForSelector('.message-success', { timeout: 20_000 }),
      page.waitForFunction(
        () => {
          const el = document.querySelector('.counter-number, .counter.qty .counter-number')
          return el && el.textContent && el.textContent.trim() !== ''
        },
        undefined,
        { timeout: 20_000 }
      ),
    ]).catch(() => {})

    if (await cartItemCount(page) > 0) {
      return
    }
  }

  throw new Error(`Product was not added to the cart. PRODUCT_URL: ${PRODUCT_URL}`)
}

export async function proceedToCheckout(page: Page): Promise<void> {
  await page.goto(`${process.env.MAGENTO_URL?.replace(/\/$/, '')}/checkout`)
  // If Magento redirects to cart page, the cart is empty — fail fast with a useful message
  await page.waitForURL(/\/(checkout|checkout\/cart)/, { timeout: 15_000 })
  if (page.url().includes('/checkout/cart')) {
    throw new Error(`Cart is empty — Magento redirected to cart page. PRODUCT_URL: ${PRODUCT_URL}`)
  }
}

export async function fillShippingAddress(page: Page, customer: CustomerData): Promise<void> {
  // Wait for checkout shipping form to load (Magento 2 Luma)
  await page.waitForSelector('input[name="firstname"]', { timeout: 30_000 })

  // Email field (guest checkout)
  const emailField = page.locator('#customer-email')
  if (await emailField.isVisible({ timeout: 3_000 }).catch(() => false)) {
    await emailField.fill(customer.email || '')
    // Wait for email validation debounce
    await page.waitForTimeout(800)
  }

  await page.locator('input[name="firstname"]').fill(customer.firstName || '')
  await page.locator('input[name="lastname"]').fill(customer.lastName || '')

  const companyField = page.locator('input[name="company"]')
  if (await companyField.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await companyField.fill(customer.company || '')
  }

  await page.locator('input[name="street[0]"]').fill(customer.street || '')
  await page.locator('input[name="city"]').fill(customer.city || '')

  const countrySelect = page.locator('select[name="country_id"]')
  await countrySelect.selectOption(customer.country || 'DE')

  // Postcode and phone may appear after country is selected
  await page.locator('input[name="postcode"]').fill(customer.zip || '')

  const phoneField = page.locator('input[name="telephone"]')
  if (await phoneField.isVisible({ timeout: 2_000 }).catch(() => false)) {
    await phoneField.fill(customer.phone || '')
  }

  await continueToPayment(page)
}

/**
 * Advances the shipping step to the payment step without touching the address form, the way a
 * buyer returning to checkout does. Magento blocks here if the quote address is incomplete.
 */
export async function continueToPayment(page: Page): Promise<void> {
  for (let attempt = 1; attempt <= 3; attempt++) {
    if (await page.locator('.payment-method').first().isVisible({ timeout: 2_000 }).catch(() => false)) {
      return
    }

    // Magento skips this step when there is only one method; when it does show it, the section
    // reloads on its own and a click fired mid-reload is dropped, hence the retries.
    const methodRadio = page.locator('.table-checkout-shipping-method input[type="radio"]').first()
    if (await methodRadio.isVisible({ timeout: 3_000 }).catch(() => false)) {
      if (!(await methodRadio.isChecked().catch(() => false))) {
        // The row can detach while the section re-renders; the next pass picks it up again.
        await methodRadio.check({ force: true }).catch(() => {})
      }
    }

    await page.waitForSelector('[data-role="loader"]', { state: 'hidden', timeout: 15_000 }).catch(() => {})

    const next = page.locator('[data-role="opc-continue"]').first()
    if (await next.isVisible({ timeout: 5_000 }).catch(() => false)) {
      await next.click()
    }

    try {
      await page.waitForSelector('.payment-method', { timeout: 20_000 })
      return
    } catch {
      // fall through and try again
    }
  }

  throw new Error(`Checkout never reached the payment step. Current URL: ${page.url()}`)
}

export async function selectPaymentMethod(page: Page, methodCode: string): Promise<void> {
  await page.waitForSelector('.payment-method', { timeout: 30_000 })
  const radio = page.locator(`input[value="${methodCode}"]`)
  await radio.waitFor({ state: 'visible', timeout: 15_000 })
  await radio.click()

  // Wait for Magento KnockoutJS to add ._active class to the selected payment method
  await page
    .waitForFunction(
      (code) =>
        document.querySelector(`.payment-method._active input[value="${code}"]`) !== null,
      methodCode,
      { timeout: 10_000 }
    )
    .catch(() => {})
}

export async function placeOrder(page: Page): Promise<void> {
  // Click Place Order inside the active payment method (Magento adds ._active class)
  const activeBtn = page.locator('.payment-method._active button.action.primary.checkout')
  if (await activeBtn.isVisible({ timeout: 5_000 }).catch(() => false)) {
    await activeBtn.click()
  } else {
    // Fallback: first enabled Place Order button that isn't the minicart checkout
    await page
      .locator('button[title="Place Order"][type="submit"]:not([disabled])')
      .first()
      .click()
  }
}

export async function handleMonduCheckout(page: Page): Promise<string | null> {
  // After clicking place order, wait for redirect to Mondu hosted checkout (pay.demo.mondu.ai)
  try {
    await page.waitForURL('**mondu.ai/**', { timeout: 30_000 })
  } catch {
    throw new Error(`Hosted checkout did not open. Current URL: ${page.url()}`)
  }

  return await handleHostedCheckout(page)
}

export async function payOnHostedCheckout(page: Page): Promise<void> {
  // Click "Zahlen mit mondu" / "Pay with mondu" confirm button
  const confirmButton = page.getByRole('button', { name: /zahlen mit|pay with|bestätigen|confirm|submit/i }).first()
  await confirmButton.waitFor({ state: 'visible', timeout: 20_000 })

  // Some accounts first ask the buyer to confirm the payment terms in a modal
  // ("Zahlungsbedingungen auswählen" → "Weiter"), and pay stays disabled until
  // then. Whichever comes first decides: the modal, or pay becoming enabled.
  const termsModal = page.getByRole('heading', { name: /zahlungsbedingungen auswählen|payment terms/i })
  const hasTermsStep = await Promise.race([
    termsModal.waitFor({ state: 'visible', timeout: 10_000 }).then(() => true),
    expect(confirmButton).toBeEnabled({ timeout: 10_000 }).then(() => false),
  ]).catch(() => false)
  if (hasTermsStep) {
    await page.getByRole('button', { name: /^(weiter|continue)$/i }).click()
    await expect(confirmButton).toBeEnabled({ timeout: 10_000 })
  }

  await confirmButton.click({ force: true })
}

async function handleHostedCheckout(page: Page): Promise<string | null> {
  const magentoHost = new URL(process.env.MAGENTO_URL || 'https://example.com').hostname

  // Capture order_uuid from the intermediate success URL before server-side redirect
  let capturedOrderUuid: string | null = null
  const requestHandler = (request: Request) => {
    const url = request.url()
    if (url.includes('/mondu/payment_checkout/success')) {
      const match = url.match(/[?&]order_uuid=([^&]+)/)
      if (match) capturedOrderUuid = match[1]
    }
  }
  page.on('request', requestHandler)

  await payOnHostedCheckout(page)

  // After clicking, Mondu may redirect through multiple steps.
  // Wait for navigation back to the Magento domain (any path).
  await page.waitForURL(`**${magentoHost}**`, { timeout: 90_000 })
  page.off('request', requestHandler)

  const finalUrl = page.url()
  if (!finalUrl.includes('/checkout/onepage/success')) {
    console.warn(`Landed on unexpected URL after Mondu checkout: ${finalUrl}`)
  }

  return capturedOrderUuid
}

function extractOrderUuidFromUrl(url: string): string | null {
  const match = url.match(/[?&]order_uuid=([^&]+)/)
  return match ? match[1] : null
}

export async function placeMonduOrder(
  page: Page,
  methodCode: string,
  company: string = process.env.BUYER_COMPANY_AUTHORIZED || 'Mondu GmbH',
  overrides: Partial<CustomerData> = {}
): Promise<string | null> {
  await addProductToCart(page)
  await proceedToCheckout(page)
  await fillShippingAddress(page, defaultCustomer(company, overrides))
  await selectPaymentMethod(page, methodCode)
  await placeOrder(page)
  return handleMonduCheckout(page)
}

/**
 * Reads the Magento order number from the storefront success page.
 *
 * Admin specs need it to open exactly the order they just placed instead of trusting
 * whatever happens to sit on top of the order grid.
 */
export async function getOrderIncrementId(page: Page): Promise<string> {
  const text = await page.locator('.checkout-success, .order-number, main').first().innerText()
  const match = text.match(/\b\d{8,}\b/)
  if (!match) {
    throw new Error(`Could not read the order number from the success page: ${text.slice(0, 200)}`)
  }
  return match[0]
}

const SUCCESS_PATH = '/mondu/payment_checkout/success'

// Calls the handler with the Mondu order uuid when the buyer's browser is about to return to the
// shop's success URL. Mondu reaches it through a 302, which page.route() does not see on its own,
// so navigations are fetched without following redirects. Returning false drops the navigation.
export async function onSuccessRedirect(page: Page, handler: (orderUuid: string) => Promise<boolean>) {
  await page.route('**/*', async (route: Route) => {
    const request = route.request()
    if (!request.isNavigationRequest() || request.frame() !== page.mainFrame()) {
      return route.continue()
    }

    let target = request.url()
    let response = null
    if (!target.includes(SUCCESS_PATH)) {
      response = await route.fetch({ maxRedirects: 0 })
      target = response.headers()['location'] ?? ''
    }

    if (target.includes(SUCCESS_PATH)) {
      const orderUuid = new URL(target, request.url()).searchParams.get('order_uuid')
      if (orderUuid && !(await handler(orderUuid))) {
        return route.abort()
      }
    }

    return response ? route.fulfill({ response }) : route.continue()
  })
}

// Clicks through the hosted checkout until it pays: depending on the merchant it shows a payment
// terms step ("Weiter") before the pay button is enabled.
export async function payOnHostedCheckoutSteps(page: Page): Promise<void> {
  await payOnHostedCheckout(page)
  const next = page.getByRole('button', { name: /^(weiter|continue|next)$/i }).first()
  const pay = page.getByRole('button', { name: /zahlen mit|pay with/i }).first()
  for (let step = 0; step < 10 && !page.isClosed() && page.url().includes('mondu.ai'); step++) {
    if (await next.waitFor({ state: 'visible', timeout: 2_000 }).then(() => true, () => false)) {
      await next.click()
    } else if (await pay.isEnabled().catch(() => false)) {
      await pay.click()
      return
    }
  }
}
