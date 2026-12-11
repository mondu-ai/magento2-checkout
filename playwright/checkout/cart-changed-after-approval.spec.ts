import { test, expect, request as playwrightRequest } from '@playwright/test'
import {
  addProductToCart,
  proceedToCheckout,
  fillShippingAddress,
  selectPaymentMethod,
  placeOrder,
  defaultCustomer,
  onSuccessRedirect,
  payOnHostedCheckoutSteps,
} from '../helpers/checkout'
import { getMonduOrder } from '../helpers/api'

const SUCCESS_PATH = '/mondu/payment_checkout/success'

// The cart stays editable while the buyer is on Mondu's checkout. When it grows after Mondu
// approved the order, returning to the success URL must not place a Magento order for the
// larger total, and the Mondu order is canceled instead of confirmed.
test('Cart changed after Mondu approved it: no order is placed and the Mondu order is canceled', async ({ page }) => {
  const api = await playwrightRequest.newContext()
  const email = `ac.good.cartchange.${Date.now()}@example.com`

  await addProductToCart(page)
  await proceedToCheckout(page)
  await fillShippingAddress(page, defaultCustomer(process.env.BUYER_COMPANY_AUTHORIZED || 'Mondu GmbH', { email }))
  await selectPaymentMethod(page, 'mondu')
  await placeOrder(page)
  await page.waitForURL('**mondu.ai/**', { timeout: 30_000 })

  // While the buyer is on Mondu's checkout, more goes into the cart in another tab. Done before
  // paying, so the order/authorized webhook Mondu sends sees the changed cart as well.
  const otherTab = await page.context().newPage()
  await addProductToCart(otherTab)
  await otherTab.close()

  // The buyer pays, but holds back the redirect to the shop.
  let orderUuid: string | null = null
  await onSuccessRedirect(page, async (uuid) => {
    orderUuid = uuid
    return false
  })
  await payOnHostedCheckoutSteps(page)
  await expect.poll(() => orderUuid, { timeout: 90_000 }).toBeTruthy()
  await page.unroute('**/*')

  const approved = await getMonduOrder(api, orderUuid!)
  expect(approved.state).toBe('authorized')
  expect(approved.real_price_cents).toBeGreaterThan(0)

  const base = (process.env.MAGENTO_URL || '').replace(/\/$/, '')
  await page.goto(`${base}${SUCCESS_PATH}?order_uuid=${orderUuid}`)

  await expect(page).toHaveURL(/\/checkout\/cart/)
  // The buyer is told why, in the store's language, instead of a generic error.
  await expect(page.locator('.message-error').first()).toContainText(
    /The cart changed after the payment was approved|Der Warenkorb hat sich nach der Zahlungsfreigabe geändert/
  )
  // The quote was not turned into an order: both products are still in the cart.
  await expect(page.locator('#shopping-cart-table tbody.cart.item, #shopping-cart-table .cart.item').first()).toBeVisible()

  // The Mondu order of the refused cart is canceled, never confirmed, with a note for the merchant.
  await expect.poll(async () => (await getMonduOrder(api, orderUuid!)).state, { timeout: 30_000 }).toBe('canceled')
  const after = await getMonduOrder(api, orderUuid!)
  expect(after.real_price_cents).toBe(approved.real_price_cents)
  expect(after.external_reference_id).toBe(approved.external_reference_id)
  expect(after.cancelation_notes).toContain('The cart changed after the payment was approved')

  await api.dispose()
})
